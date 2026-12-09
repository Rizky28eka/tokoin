<?php

namespace App\Support;

use App\Models\Item;
use App\Models\PurchaseInvoice;
use App\Models\Setting;
use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Menerima barang terhadap faktur pemasok: menambah stok lewat StockLedger dan memperbarui biaya rata-rata bergerak.
 * Semua dalam satu transaksi: satu baris yang salah menolak seluruh faktur. Semua hitungan memakai bilangan bulat rupiah.
 */
class PurchaseReceiver
{
    /** Pembulatan harga jual yang disarankan. */
    private const PRICE_STEP = 100;

    /**
     * @param  array<string, mixed>  $data  sudah lolos validasi bentuk
     * @return array{0: PurchaseInvoice, 1: bool} faktur dan penanda duplikat
     */
    public static function receive(array $data, int $userId, ?int $deviceId): array
    {
        if ($existing = PurchaseInvoice::where('client_id', $data['client_id'])->first()) {
            return [$existing, true];
        }

        $sum = array_sum(array_column($data['lines'], 'line_total'));
        if ($sum !== (int) $data['invoice_total']) {
            throw ValidationException::withMessages(['invoice_total' => 'Total faktur '.$data['invoice_total'].' tidak sama dengan jumlah baris '.$sum.' (selisih '.abs($sum - (int) $data['invoice_total']).'). Diskon dan pajak dimasukkan ke harga baris.']);
        }

        try {
            return [DB::transaction(fn () => self::post($data, $sum, $userId, $deviceId)), false];
        } catch (UniqueConstraintViolationException) {
            // kirim ganda bersamaan: pemenangnya sudah tersimpan
            if ($existing = PurchaseInvoice::where('client_id', $data['client_id'])->first()) {
                return [$existing, true];
            }
            throw ValidationException::withMessages(['invoice_no' => 'Faktur pemasok ini sudah pernah diterima.']);
        }
    }

    /** @param array<string, mixed> $data */
    private static function post(array $data, int $total, int $userId, ?int $deviceId): PurchaseInvoice
    {
        if (PurchaseInvoice::where('supplier_id', $data['supplier_id'])->where('invoice_no', $data['invoice_no'])->exists()) {
            throw ValidationException::withMessages(['invoice_no' => 'Faktur pemasok ini sudah pernah diterima.']);
        }

        $threshold = (int) (Setting::current()['cost_alert_percent'] ?? 10);
        $receivedAt = now();

        $invoice = PurchaseInvoice::create([
            'client_id' => $data['client_id'], 'supplier_id' => $data['supplier_id'], 'invoice_no' => $data['invoice_no'],
            'invoice_date' => $data['invoice_date'], 'total' => $total, 'received_at' => $receivedAt, 'user_id' => $userId, 'device_id' => $deviceId,
        ]);

        // faktur menimbulkan utang ke pemasok, jatuh tempo = tanggal faktur + tempo pemasok (atau bawaan pengaturan)
        if ($total > 0) {
            $supplier = Supplier::findOrFail($data['supplier_id']);
            $terms = $supplier->terms_days ?? (int) (Setting::current()['supplier_default_terms_days'] ?? 14);
            Payables::invoice(
                $supplier->id, $total, "purchase:{$invoice->id}", $receivedAt,
                CarbonImmutable::parse($data['invoice_date'])->addDays($terms)->toDateString(), $userId, $data['invoice_no'],
            );
        }

        foreach ($data['lines'] as $i => $l) {
            $item = Item::with('conversions')->lockForUpdate()->find($l['item_id']);
            if (! $item || ! $item->is_active) {
                throw ValidationException::withMessages(["lines.$i.item_id" => 'Barang tidak ada atau sudah nonaktif.']);
            }
            $factor = (int) $l['unit_id'] === $item->base_unit_id ? 1 : $item->conversions->firstWhere('unit_id', (int) $l['unit_id'])?->factor;
            if (! $factor) {
                throw ValidationException::withMessages(["lines.$i.unit_id" => "Satuan ini bukan satuan {$item->name}."]);
            }

            $baseQty = (int) $l['qty'] * $factor;
            $lineTotal = (int) $l['line_total'];
            $onHand = max(0, (int) $item->stock_qty); // stok negatif tidak menarik rata-rata
            $old = (int) $item->cost;

            // biaya lama 0 = belum diketahui: rata-rata dengan nol akan menurunkan biaya secara keliru
            $new = $old === 0 ? self::roundDiv($lineTotal, $baseQty) : self::roundDiv($onHand * $old + $lineTotal, $onHand + $baseQty);

            $alerts = [];
            if ($old > 0 && $lineTotal * 100 > $old * $baseQty * (100 + $threshold)) {
                $alerts[] = 'cost_increase';
            }
            $price = (int) $item->price;
            if ($price > 0 && $new >= $price) {
                $alerts[] = 'below_cost';
            }
            $suggested = null;
            if ($alerts && $old > 0 && $old < $price) {
                $keepMarkup = intdiv($new * $price + $old - 1, $old); // harga baru dengan rasio harga/biaya yang sama
                $suggested = intdiv($keepMarkup + self::PRICE_STEP - 1, self::PRICE_STEP) * self::PRICE_STEP;
                $suggested = $suggested > $price ? $suggested : null;
            }

            $batchId = null;
            $expiry = $l['expiry_date'] ?? null;
            if ($item->tracks_expiry) {
                if (! $expiry) {
                    throw ValidationException::withMessages(["lines.$i.expiry_date" => "{$item->name} memakai kedaluwarsa: tanggalnya wajib diisi."]);
                }
                if ($expiry < $receivedAt->copy()->timezone(config('app.timezone'))->toDateString()) {
                    throw ValidationException::withMessages(["lines.$i.expiry_date" => "{$item->name} sudah kedaluwarsa; tidak diterima."]);
                }
                $batchId = BatchLedger::receive($item->id, (string) ($l['batch_no'] ?? ''), $expiry, $baseQty, "purchase:{$invoice->id}:$i", $receivedAt)->id;
            } elseif ($expiry) {
                throw ValidationException::withMessages(["lines.$i.expiry_date" => "{$item->name} tidak memakai kedaluwarsa."]);
            }

            $line = $invoice->lines()->create([
                'item_id' => $item->id, 'unit_id' => $l['unit_id'], 'qty' => $l['qty'], 'base_qty' => $baseQty, 'line_total' => $lineTotal,
                'cost_before' => $old, 'cost_after' => $new, 'alerts' => $alerts, 'suggested_price' => $suggested, 'batch_id' => $batchId,
            ]);

            Item::whereKey($item->id)->update(['cost' => $new]);
            StockLedger::post($item->id, $baseQty, 'purchase', "purchase_line:{$line->id}", $receivedAt, $userId, $deviceId, "faktur {$data['invoice_no']}");
        }

        return $invoice;
    }

    /** Pembagian bilangan bulat dibulatkan ke atas pada setengah. */
    private static function roundDiv(int $n, int $d): int
    {
        return intdiv(2 * $n + $d, 2 * $d);
    }
}
