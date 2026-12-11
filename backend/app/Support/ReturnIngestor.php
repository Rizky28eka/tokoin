<?php

namespace App\Support;

use App\Models\Device;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Retur terhadap struk asli. Server menghitung sendiri nilai refund dan membatasi jumlah, metode, dan waktu;
 * angka dari perangkat hanya diperiksa, tidak dipercaya.
 */
class ReturnIngestor
{
    public function __construct(private ShiftIngestor $shifts) {}

    /** @return array{status: string, return_no?: string, errors?: list<string>} */
    public function ingest(string $id, array $p, User $user, Device $device): array
    {
        if ($existing = SaleReturn::where('client_id', $id)->first()) {
            return ['status' => 'duplicate', 'return_no' => $existing->return_no];
        }

        $v = Validator::make($p, [
            'shift_id' => ['required', 'string', 'max:64'],
            'sale_id' => ['required', 'string', 'max:64'],
            'return_no' => ['required', 'string', 'regex:/^RTN-[A-Z0-9]{1,8}-\d{8}-\d{4,}$/'],
            'created_at' => ['required', 'date'],
            'cashier_id' => ['required', 'integer'],
            'device_code' => ['required', 'string'],
            'total' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.line_index' => ['required', 'integer', 'min:0'],
            'lines.*.qty' => ['required', 'integer', 'min:1'],
            'lines.*.amount' => ['required', 'integer', 'min:0'],
            'lines.*.condition' => ['required', 'in:resellable,damaged'],
            'refunds' => ['present', 'array', 'max:4'],
            'refunds.*.method' => ['required', 'in:cash,qris,kasbon'],
            'refunds.*.amount' => ['required', 'integer', 'min:1'],
        ]);
        if ($v->fails()) {
            return $this->reject($v->errors()->all());
        }

        $shift = Shift::where('client_id', $p['shift_id'])->first();
        $sale = Sale::where('client_id', $p['sale_id'])->first();
        if (! $shift || ! $sale) {
            return ['status' => 'retry', 'errors' => ['Shift atau struk asli belum diterima server; akan dicoba lagi.']];
        }

        $errors = $this->shifts->ownership($shift, $p['cashier_id'], $user, $device, $p['created_at']);
        if ($p['device_code'] !== $device->code || ! str_starts_with($p['return_no'], "RTN-{$device->code}-")) {
            $errors[] = 'Nomor retur atau kode perangkat bukan milik perangkat ini.';
        }
        if ($sale->status === 'void') {
            $errors[] = 'Struk ini sudah di-void; tidak bisa diretur.';
        }
        $errors = array_merge($errors, $this->windowErrors($sale, Time::utc($p['created_at'])));
        if ($errors) {
            return $this->reject($errors);
        }

        try {
            return DB::transaction(function () use ($id, $p, $user, $device, $shift, $sale) {
                // kunci struk asli agar dua retur serentak tidak sama-sama lolos batas jumlah
                $sale = Sale::whereKey($sale->id)->lockForUpdate()->first();
                $errors = $this->amountErrors($sale, $p);
                if ($errors) {
                    return $this->reject($errors);
                }

                $lines = $sale->lines()->orderBy('id')->get()->values();
                $return = SaleReturn::create([
                    'client_id' => $id, 'return_no' => $p['return_no'], 'sale_id' => $sale->id, 'shift_id' => $shift->id,
                    'user_id' => $user->id, 'device_id' => $device->id, 'returned_at' => Time::utc($p['created_at']), 'total' => $p['total'],
                ]);
                $return->lines()->createMany(array_map(fn (array $l) => [
                    'sale_line_id' => $lines[$l['line_index']]->id, 'qty' => $l['qty'], 'amount' => $l['amount'], 'condition' => $l['condition'],
                ], $p['lines']));
                $this->postStock($return, $lines->all(), $user, $device);
                $return->refunds()->createMany(array_map(fn (array $r) => ['method' => $r['method'], 'amount' => $r['amount']], $p['refunds']));
                // pengembalian lewat kasbon = utang pelanggan berkurang (tanpa uang keluar dari laci)
                $kasbon = (int) collect($p['refunds'])->where('method', 'kasbon')->sum('amount');
                if ($kasbon > 0 && $sale->customer_id) {
                    Ledger::returnCredit($sale->customer_id, $kasbon, "return:{$return->id}", $return->returned_at, $user->id, $return->return_no);
                }

                return ['status' => 'acknowledged', 'return_no' => $return->return_no];
            });
        } catch (UniqueConstraintViolationException) {
            $winner = SaleReturn::where('client_id', $id)->first();

            return $winner
                ? ['status' => 'duplicate', 'return_no' => $winner->return_no]
                : $this->reject(['Nomor retur sudah dipakai retur lain.']);
        }
    }

    /**
     * Barang kembali ke toko: selalu masuk sebagai `return_in`. Yang rusak langsung keluar lagi sebagai `damaged_out`,
     * sehingga stok bersih tidak bertambah tetapi jejak barang rusak tetap ada dan bisa dilaporkan.
     *
     * @param  list<SaleLine>  $saleLines
     */
    private function postStock(SaleReturn $return, array $saleLines, User $user, Device $device): void
    {
        foreach ($return->lines()->get() as $rl) {
            $saleLine = collect($saleLines)->firstWhere('id', $rl->sale_line_id);
            $base = intdiv($saleLine->base_qty, $saleLine->qty) * $rl->qty; // satuan dasar per satuan jual × jumlah
            StockLedger::post($saleLine->item_id, $base, 'return_in', "return_line:{$rl->id}", $return->returned_at, $user->id, $device->id);
            if ($rl->condition === 'resellable') {
                BatchLedger::restore("sale_line:{$saleLine->id}", $base, 'return_in', "return_line:{$rl->id}", $return->returned_at);
            }
            if ($rl->condition === 'damaged') {
                StockLedger::post($saleLine->item_id, -$base, 'damaged_out', "return_line:{$rl->id}", $return->returned_at, $user->id, $device->id, 'retur barang rusak');
            }
        }
    }

    /** @return list<string> */
    private function windowErrors(Sale $sale, Carbon $at): array
    {
        $days = (int) (Setting::current()['return_window_days'] ?? 7);
        if ($at->lt($sale->sold_at)) {
            return ['Retur bertanggal sebelum penjualan aslinya.'];
        }
        if ($at->gt($sale->sold_at->copy()->addDays($days))) {
            return ["Melewati batas retur {$days} hari sejak penjualan."];
        }

        return [];
    }

    /** @return list<string> */
    private function amountErrors(Sale $sale, array $p): array
    {
        $errors = [];
        $lines = $sale->lines()->orderBy('id')->get()->values();
        $alloc = Refund::allocate($lines->map(fn ($l) => (int) $l->total)->all(), (int) $sale->total - (int) $sale->delivery_fee); // ongkos antar bukan barang: tidak ikut dikembalikan
        $returnedByLine = DB::table('return_lines')->whereIn('sale_line_id', $lines->pluck('id'))
            ->groupBy('sale_line_id')->selectRaw('sale_line_id, SUM(qty) as q')->pluck('q', 'sale_line_id');

        $seen = [];
        $sum = 0;
        foreach ($p['lines'] as $n => $l) {
            $no = $n + 1;
            $i = $l['line_index'];
            if (! isset($lines[$i])) {
                $errors[] = "Baris retur {$no}: baris struk tidak ada.";

                continue;
            }
            if (isset($seen[$i])) {
                $errors[] = "Baris retur {$no}: baris struk yang sama dipakai dua kali.";

                continue;
            }
            $seen[$i] = true;

            $line = $lines[$i];
            $before = (int) ($returnedByLine[$line->id] ?? 0);
            if ($l['qty'] > $line->qty - $before) {
                $errors[] = "Baris retur {$no}: melebihi jumlah yang bisa diretur (sisa ".($line->qty - $before).').';

                continue;
            }
            $expected = Refund::amount($alloc[$i], $line->qty, $before, $l['qty']);
            if ($l['amount'] !== $expected) {
                $errors[] = "Baris retur {$no}: nilai refund tidak sesuai perhitungan server.";
            }
            $sum += $expected;
        }

        if ($errors) {
            return $errors;
        }
        if ($p['total'] !== $sum) {
            $errors[] = 'Total retur tidak sama dengan jumlah nilai baris.';
        }
        if (array_sum(array_column($p['refunds'], 'amount')) !== $p['total']) {
            $errors[] = 'Jumlah pengembalian dana tidak sama dengan total retur.';
        }

        // pengembalian lewat metode asli: tidak boleh melebihi yang dibayarkan lewat metode itu
        $paid = SalePayment::where('sale_id', $sale->id)->groupBy('method')->selectRaw('method, SUM(amount) as a')->pluck('a', 'method');
        $refunded = DB::table('return_refunds')->join('returns', 'returns.id', '=', 'return_refunds.return_id')
            ->where('returns.sale_id', $sale->id)->groupBy('return_refunds.method')
            ->selectRaw('return_refunds.method as m, SUM(return_refunds.amount) as a')->pluck('a', 'm');
        $now = [];
        foreach ($p['refunds'] as $r) {
            $now[$r['method']] = ($now[$r['method']] ?? 0) + $r['amount'];
        }
        foreach ($now as $method => $amount) {
            $room = (int) ($paid[$method] ?? 0) - (int) ($refunded[$method] ?? 0);
            if ($amount > $room) {
                $errors[] = 'Pengembalian lewat '.['cash' => 'tunai', 'qris' => 'QRIS', 'kasbon' => 'kasbon'][$method].' melebihi yang dibayarkan lewat metode itu (sisa Rp '.max(0, $room).').';
            }
        }

        return $errors;
    }

    /** @param list<string> $errors */
    private function reject(array $errors): array
    {
        return ['status' => 'rejected', 'errors' => $errors];
    }
}
