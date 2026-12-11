<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Item;
use App\Models\Order;
use App\Models\Promo;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Menerima satu penjualan dari perangkat. Server tidak percaya angka dari klien: semua jumlah
 * dihitung ulang dan harus cocok, dan identitas (kasir, perangkat) harus sama dengan yang masuk.
 */
class SaleIngestor
{
    /** @return array{status: string, receipt_no?: string, errors?: list<string>, flags?: list<string>} */
    public function ingest(string $clientId, array $payload, User $user, Device $device): array
    {
        if ($existing = Sale::where('client_id', $clientId)->first()) {
            return ['status' => 'duplicate', 'receipt_no' => $existing->receipt_no];
        }

        // Klien lama tidak mengirim promo: anggap nol, sehingga bentuk penjualan lama tetap sah.
        $payload['promo_discount'] ??= 0;
        $payload['delivery_fee'] ??= 0;
        $payload['promos'] ??= [];
        if (is_array($payload['lines'] ?? null)) {
            foreach ($payload['lines'] as $i => $line) {
                if (is_array($line)) {
                    $payload['lines'][$i]['promoDiscount'] ??= 0;
                }
            }
        }

        $validator = Validator::make($payload, [
            'shift_id' => ['required', 'string', 'max:64'],
            'receipt_no' => ['required', 'string', 'regex:/^TKN-[A-Z0-9]{1,8}-\d{8}-\d{4,}$/'],
            'created_at' => ['required', 'date'],
            'cashier_id' => ['required', 'integer'],
            'device_code' => ['required', 'string'],
            'customer_group_id' => ['nullable', 'integer', 'exists:customer_groups,id'],
            'customer_id' => ['nullable', 'integer'],
            'credit_approval_token' => ['nullable', 'string', 'max:64'],
            'subtotal' => ['required', 'integer', 'min:0'],
            'line_discounts' => ['required', 'integer', 'min:0'],
            'cart_discount' => ['required', 'integer', 'min:0'],
            'promo_discount' => ['required', 'integer', 'min:0'],
            'delivery_fee' => ['required', 'integer', 'min:0'],
            'order_id' => ['nullable', 'integer'],
            'promos' => ['present', 'array', 'max:50'],
            'promos.*.promoId' => ['required', 'integer'],
            'promos.*.name' => ['required', 'string', 'max:100'],
            'promos.*.amount' => ['required', 'integer', 'min:1'],
            // Pembulatan ke Rp 500 paling jauh ±250. Batas ini sengaja tidak mengikuti pengaturan saat ini,
            // karena kebijakan bisa berubah antara saat penjualan offline dan saat sinkron.
            'rounding' => ['required', 'integer', 'between:-250,250'],
            'total' => ['required', 'integer', 'min:0'],
            'payments' => ['present', 'array', 'max:10'],
            'payments.*.method' => ['required', 'in:cash,qris,kasbon'],
            'payments.*.amount' => ['required', 'integer', 'min:1'],
            'payments.*.tendered' => ['nullable', 'integer', 'min:1'],
            'payments.*.change' => ['nullable', 'integer', 'min:0'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.itemId' => ['required', 'integer', 'exists:items,id'],
            'lines.*.name' => ['present', 'string', 'max:255'],
            'lines.*.unitId' => ['required', 'integer', 'exists:units,id'],
            'lines.*.qty' => ['required', 'integer', 'min:1'],
            'lines.*.baseQty' => ['required', 'integer', 'min:1'],
            'lines.*.unitPrice' => ['required', 'integer', 'min:0'],
            'lines.*.listPrice' => ['required', 'integer', 'min:0'],
            'lines.*.subtotal' => ['required', 'integer', 'min:0'],
            'lines.*.discount' => ['required', 'integer', 'min:0'],
            'lines.*.promoDiscount' => ['required', 'integer', 'min:0'],
            'lines.*.total' => ['required', 'integer', 'min:0'],
        ]);

        if ($validator->fails()) {
            return $this->reject($validator->errors()->all());
        }

        $shift = Shift::where('client_id', $payload['shift_id'])->first();
        if (! $shift) {
            // Shift-nya belum tiba (operasi offline tidak selalu berurutan): coba lagi, jangan tolak.
            return ['status' => 'retry', 'errors' => ['Shift belum diterima server; akan dicoba lagi.']];
        }

        $errors = array_merge($this->consistencyErrors($payload, $user, $device), $this->shiftErrors($payload, $shift));
        if ($errors) {
            return $this->reject($errors);
        }

        $flags = $this->flags($payload, $user);

        try {
            $sale = DB::transaction(function () use ($clientId, $payload, $user, $device, &$flags, $shift) {
                // Semua barang penjualan ini dikunci sekaligus dalam urutan id, sebelum apa pun ditulis: dua penjualan yang memuat barang yang sama
                // dalam urutan berbeda tidak bisa saling menunggu (deadlock). Urutan kunci: barang (menurut id) lalu pelanggan.
                Item::whereIn('id', array_unique(array_column($payload['lines'], 'itemId')))->orderBy('id')->lockForUpdate()->pluck('id');

                $soldAt = Time::utc($payload['created_at']);
                $kasbon = (int) collect($payload['payments'])->where('method', 'kasbon')->sum('amount');
                $customer = null;
                $approval = null;
                if ($kasbon > 0) {
                    // kunci baris pelanggan agar dua penjualan serentak tidak sama-sama lolos batas
                    $customer = Customer::whereKey($payload['customer_id'])->lockForUpdate()->first();
                    $credit = CreditPolicy::evaluate($customer, $kasbon, $soldAt, $payload['credit_approval_token'] ?? null, $device);
                    $flags = array_values(array_unique(array_merge($flags, $credit['flags'])));
                    $approval = $credit['approval'];
                }

                $sale = Sale::create([
                    'client_id' => $clientId,
                    'receipt_no' => $payload['receipt_no'],
                    'device_id' => $device->id,
                    'shift_id' => $shift->id,
                    'user_id' => $user->id,
                    'customer_group_id' => $payload['customer_group_id'] ?? null,
                    'customer_id' => $payload['customer_id'] ?? null,
                    'sold_at' => Time::utc($payload['created_at']),
                    'received_at' => now(),
                    'subtotal' => $payload['subtotal'],
                    'line_discounts' => $payload['line_discounts'],
                    'cart_discount' => $payload['cart_discount'],
                    'promo_discount' => $payload['promo_discount'],
                    'delivery_fee' => $payload['delivery_fee'],
                    'order_id' => $payload['order_id'] ?? null,
                    'rounding' => $payload['rounding'],
                    'total' => $payload['total'],
                    'flags' => $flags ?: null,
                ]);

                $sale->payments()->createMany(array_map(fn (array $pay) => [
                    'method' => $pay['method'], 'amount' => $pay['amount'],
                    'tendered' => $pay['tendered'] ?? null, 'change' => $pay['change'] ?? null,
                ], $payload['payments']));

                // harga pokok per baris dicatat sekarang: biaya rata-rata barang berubah seiring penerimaan, laporan margin butuh nilai saat penjualan
                $costs = Item::whereIn('id', array_column($payload['lines'], 'itemId'))->pluck('cost', 'id');
                $sale->lines()->createMany(array_map(fn (array $l) => [
                    'item_id' => $l['itemId'], 'name' => $l['name'], 'unit_id' => $l['unitId'],
                    'qty' => $l['qty'], 'base_qty' => $l['baseQty'], 'unit_price' => $l['unitPrice'],
                    'list_price' => $l['listPrice'], 'subtotal' => $l['subtotal'],
                    'discount' => $l['discount'], 'promo_discount' => $l['promoDiscount'], 'cost_total' => $costs[$l['itemId']] * $l['baseQty'], 'total' => $l['total'],
                ], $payload['lines']));

                $knownPromos = Promo::whereIn('id', array_column($payload['promos'], 'promoId'))->pluck('id')->all();
                $sale->promos()->createMany(array_map(fn (array $pr) => [
                    'promo_id' => in_array($pr['promoId'], $knownPromos, true) ? $pr['promoId'] : null,
                    'name' => $pr['name'], 'amount' => $pr['amount'],
                ], $payload['promos']));

                if ($customer) {
                    $approval?->forceFill(['used_at' => now()])->save();
                    Ledger::charge($customer->id, $kasbon, "sale:{$sale->id}", $sale->sold_at, $user->id, $sale->receipt_no, CreditPolicy::dueDate($customer, $sale->sold_at));
                }

                // barang keluar dari stok pada saat penjualan terjadi (stok boleh negatif; lihat StockLedger)
                foreach ($sale->lines()->get() as $line) {
                    StockLedger::post($line->item_id, -$line->base_qty, 'sale', "sale_line:{$line->id}", $sale->sold_at, $user->id, $device->id);
                    if (BatchLedger::tracks($line->item_id)) {
                        $alloc = BatchLedger::allocateSale($line->item_id, $line->base_qty, "sale_line:{$line->id}", $sale->sold_at);
                        // barang sudah keluar dari toko, jadi tidak ditolak; tetapi bila batch layak habis sementara yang kedaluwarsa masih ada,
                        // bisa jadi yang terjual adalah barang kedaluwarsa: tandai untuk ditinjau Owner
                        if ($alloc['shortfall'] > 0 && $alloc['expired_left'] > 0) {
                            Audit::record('sale.sold_from_expired', null, $sale, $sale->receipt_no, [
                                'item_id' => $line->item_id, 'qty' => min($alloc['shortfall'], $alloc['expired_left']),
                            ], $user->id);
                        }
                    }
                }

                // Penjualan yang membawa order_id menutup pesanan itu (status `done`): reservasi stok dihitung dari status, jadi otomatis lepas dan
                // stok kini berkurang oleh penjualan ini. Bila pesanan sudah batal/kedaluwarsa/ditutup penjualan lain, penjualan tetap diterima
                // (barang sudah diserahkan) tetapi ditandai untuk ditinjau Owner.
                if (($payload['order_id'] ?? null) !== null) {
                    $order = Order::whereKey($payload['order_id'])->lockForUpdate()->first();
                    if ($order && in_array($order->status, ['confirmed', 'ready'], true) && $order->sale_id === null) {
                        $order->forceFill(['status' => 'done', 'sale_id' => $sale->id])->save();
                        Audit::record('order.completed', null, $order, $sale->receipt_no, ['sale_id' => $sale->id, 'code' => $order->code], $user->id);
                    } else {
                        $flags = array_values(array_unique(array_merge($flags, ['order_not_open'])));
                        $sale->forceFill(['flags' => $flags])->save();
                    }
                }

                return $sale;
            }, 3); // bila MySQL tetap memilih korban deadlock, ulangi: operasi ini idempoten dan tidak punya efek di luar transaksi
        } catch (UniqueConstraintViolationException) {
            // Dua unggahan serentak dengan kunci sama, atau nomor struk dipakai penjualan lain.
            $winner = Sale::where('client_id', $clientId)->first();

            return $winner
                ? ['status' => 'duplicate', 'receipt_no' => $winner->receipt_no]
                : $this->reject(['Nomor struk sudah dipakai penjualan lain.']);
        }

        // stok yang kini negatif karena barang ini: penjualan tetap diterima, perangkat diberi tahu, Owner melihat tandanya
        $negative = Item::whereIn('id', $sale->lines()->pluck('item_id'))->where('stock_qty', '<', 0)->orderBy('id')->get(['id', 'name', 'stock_qty'])
            ->map(fn (Item $i) => ['item_id' => $i->id, 'name' => $i->name, 'stock_qty' => (int) $i->stock_qty])->all();

        return ['status' => 'acknowledged', 'receipt_no' => $sale->receipt_no]
            + ($flags ? ['flags' => $flags] : [])
            + ($negative ? ['negative_stock' => $negative] : []);
    }

    /** Penjualan harus terjadi di dalam shift milik kasir dan perangkat yang sama. @return list<string> */
    private function shiftErrors(array $p, Shift $shift): array
    {
        $errors = [];
        $at = Carbon::parse($p['created_at']);

        if ($shift->user_id !== (int) $p['cashier_id']) {
            $errors[] = 'Shift bukan milik kasir penjualan ini.';
        }
        if ($at->lt($shift->opened_at)) {
            $errors[] = 'Penjualan bertanggal sebelum shift dibuka.';
        }
        if ($shift->isClosed() && $at->gt($shift->closed_at)) {
            $errors[] = 'Shift sudah ditutup pada waktu penjualan ini.';
        }

        return $errors;
    }

    /** @return list<string> */
    private function consistencyErrors(array $p, User $user, Device $device): array
    {
        $errors = [];

        if ((int) $p['cashier_id'] !== $user->id) {
            $errors[] = 'Kasir pada penjualan tidak sama dengan pengguna yang masuk.';
        }
        if ($p['device_code'] !== $device->code || ! str_starts_with($p['receipt_no'], "TKN-{$device->code}-")) {
            $errors[] = 'Nomor struk atau kode perangkat bukan milik perangkat ini.';
        }

        $items = Item::with('conversions')->whereIn('id', array_column($p['lines'], 'itemId'))->get()->keyBy('id');
        $sumSubtotal = 0;
        $sumDiscount = 0;
        $sumPromo = 0;

        foreach ($p['lines'] as $i => $l) {
            $n = $i + 1;
            $item = $items[$l['itemId']];
            $factor = $l['unitId'] === $item->base_unit_id ? 1 : $item->conversions->firstWhere('unit_id', $l['unitId'])?->factor;

            if ($factor === null) {
                $errors[] = "Baris {$n}: satuan tidak dikenal untuk barang ini.";
            } elseif ($l['baseQty'] !== $l['qty'] * $factor) {
                $errors[] = "Baris {$n}: jumlah satuan dasar tidak sesuai konversi.";
            }
            if ($l['subtotal'] !== $l['unitPrice'] * $l['qty']) {
                $errors[] = "Baris {$n}: subtotal tidak sama dengan harga × jumlah.";
            }
            if ($l['subtotal'] < $l['discount'] + $l['promoDiscount'] || $l['total'] !== $l['subtotal'] - $l['discount'] - $l['promoDiscount']) {
                $errors[] = "Baris {$n}: total baris tidak sesuai diskon.";
            }
            $sumSubtotal += $l['subtotal'];
            $sumDiscount += $l['discount'];
            $sumPromo += $l['promoDiscount'];
        }

        if ($p['subtotal'] !== $sumSubtotal) {
            $errors[] = 'Subtotal tidak sama dengan jumlah baris.';
        }
        if ($p['line_discounts'] !== $sumDiscount) {
            $errors[] = 'Diskon baris tidak sama dengan jumlah diskon per baris.';
        }
        if ($p['promo_discount'] < $sumPromo || $p['promo_discount'] > $sumSubtotal - $sumDiscount) {
            $errors[] = 'Potongan promo tidak sesuai jumlah potongan promo per baris.';
        }
        if ($p['promo_discount'] !== (int) array_sum(array_column($p['promos'], 'amount'))) {
            $errors[] = 'Potongan promo tidak sama dengan jumlah rincian promo.';
        }
        if ($p['cart_discount'] > $sumSubtotal - $sumDiscount - $p['promo_discount']) {
            $errors[] = 'Diskon keranjang melebihi sisa harga.';
        }
        if ($p['total'] !== $sumSubtotal - $sumDiscount - $p['promo_discount'] - $p['cart_discount'] + $p['delivery_fee'] + $p['rounding']) {
            $errors[] = 'Total tidak sama dengan subtotal dikurangi diskon ditambah ongkos antar dan pembulatan.';
        }

        return array_merge($errors, $this->paymentErrors($p));
    }

    /** Penjualan harus lunas persis; tunai punya diterima dan kembalian yang cocok, QRIS tidak. @return list<string> */
    private function paymentErrors(array $p): array
    {
        $errors = [];
        $sum = 0;
        $kasbonLines = 0;

        if (count($p['payments']) === 0 && $p['total'] > 0) {
            $errors[] = 'Penjualan belum dibayar.';
        }

        foreach ($p['payments'] as $i => $pay) {
            $n = $i + 1;
            $tendered = $pay['tendered'] ?? null;
            $change = $pay['change'] ?? null;

            if ($pay['method'] === 'qris' || $pay['method'] === 'kasbon') {
                if ($tendered !== null || $change !== null) {
                    $errors[] = "Pembayaran {$n}: ".($pay['method'] === 'qris' ? 'QRIS' : 'kasbon').' tidak punya uang diterima atau kembalian.';
                }
                $kasbonLines += $pay['method'] === 'kasbon' ? 1 : 0;
            } elseif ($tendered === null || $change === null || $tendered < $pay['amount'] || $change !== $tendered - $pay['amount']) {
                $errors[] = "Pembayaran {$n}: uang diterima dan kembalian tunai tidak cocok.";
            }
            $sum += $pay['amount'];
        }

        if ($sum !== $p['total']) {
            $errors[] = 'Jumlah pembayaran tidak sama dengan total.';
        }
        if ($kasbonLines > 1) {
            $errors[] = 'Kasbon hanya boleh satu baris pembayaran.';
        }
        if ($kasbonLines === 1) {
            $customer = isset($p['customer_id']) ? Customer::find($p['customer_id']) : null;
            if (! $customer || ! $customer->is_active) {
                $errors[] = 'Kasbon wajib memilih pelanggan yang dikenal dan aktif.';
            }
        }

        return $errors;
    }

    /** Penjualan tetap diterima, tetapi ditandai untuk ditinjau Owner. @return list<string> */
    private function flags(array $p, User $user): array
    {
        $flags = [];
        $limit = match ($user->role) {
            Role::Cashier => Setting::current()['discount_limit_percent']['cashier'] ?? 0,
            Role::Manager => Setting::current()['discount_limit_percent']['manager'] ?? 0,
            default => null, // Owner tanpa batas; Stock clerk tidak bisa menjual sama sekali
        };

        if ($limit !== null && $p['subtotal'] > 0) {
            $percent = ($p['line_discounts'] + $p['cart_discount']) / $p['subtotal'] * 100;
            if ($percent > $limit) {
                $flags[] = 'discount_over_limit';
            }
        }
        if ($this->promoMismatch($p)) {
            $flags[] = 'promo_mismatch';
        }

        return $flags;
    }

    /**
     * Hitung ulang promo yang DIKLAIM penjualan ini dengan definisi promo sekarang dan jam toko pada saat penjualan.
     * Penjualan tetap diterima bila berbeda (promo bisa saja diubah Owner setelah penjualan offline terjadi), tetapi ditandai.
     * Promo yang tidak diklaim tidak diperiksa: yang dirugikan hanya pelanggan, bukan toko.
     */
    private function promoMismatch(array $p): bool
    {
        if ($p['promos'] === []) {
            return false;
        }
        $ids = array_column($p['promos'], 'promoId');
        $promos = Promo::whereIn('id', $ids)->get();
        if ($promos->count() !== count(array_unique($ids))) {
            return true;
        }

        $items = Item::whereIn('id', array_column($p['lines'], 'itemId'))->get()->keyBy('id');
        $lines = array_map(fn (array $l) => [
            'itemId' => $l['itemId'], 'unitId' => $l['unitId'], 'baseUnitId' => $items[$l['itemId']]->base_unit_id,
            'unitPrice' => $l['unitPrice'], 'qty' => $l['qty'], 'subtotal' => $l['subtotal'], 'discount' => $l['discount'],
        ], $p['lines']);
        $at = Promos::localTime(Time::utc($p['created_at']), Setting::current()['timezone']);
        $got = Promos::evaluate($lines, $promos->map->toEngine()->all(), $at);

        $claimed = array_map(fn (array $l) => $l['promoDiscount'], $p['lines']);
        $claimedApplied = collect($p['promos'])->sortBy('promoId')->map(fn ($x) => ['promoId' => $x['promoId'], 'amount' => $x['amount']])->values()->all();
        $gotApplied = array_map(fn ($x) => ['promoId' => $x['promoId'], 'amount' => $x['amount']], $got['applied']);

        return $got['lineAmounts'] !== $claimed
            || $got['cartAmount'] !== $p['promo_discount'] - array_sum($claimed)
            || $gotApplied !== $claimedApplied;
    }

    /** @param list<string> $errors */
    private function reject(array $errors): array
    {
        return ['status' => 'rejected', 'errors' => $errors];
    }
}
