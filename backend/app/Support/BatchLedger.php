<?php

namespace App\Support;

use App\Models\Batch;
use App\Models\BatchAllocation;
use App\Models\Item;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Pembukuan batch dan kedaluwarsa untuk barang yang `tracks_expiry`. Penjualan mengambil dari batch yang paling dulu
 * kedaluwarsa (FEFO) dan tidak pernah dari batch yang sudah lewat tanggalnya. Stok barang tetap milik StockLedger;
 * di sini hanya dicatat batch mana yang mengeluarkan atau menerima barangnya. Barang yang keluar tanpa batch (stok awal,
 * penjualan offline yang melebihi batch) sah dan tidak pernah membuat sisa batch negatif.
 */
class BatchLedger
{
    /** Batch (dibuat bila belum ada) lalu tambah jumlahnya. */
    public static function receive(int $itemId, string $batchNo, string $expiry, int $qty, string $ref, CarbonInterface $at): Batch
    {
        $batch = Batch::firstOrCreate(['item_id' => $itemId, 'batch_no' => $batchNo, 'expiry_date' => $expiry]);
        self::post($batch->id, $qty, 'purchase', $ref, $at);

        return $batch;
    }

    /** @return bool true bila alokasi baru ditulis; (jenis, rujukan, batch) yang sama tidak ditulis dua kali */
    public static function post(int $batchId, int $qty, string $type, string $ref, CarbonInterface $at, ?string $originRef = null): bool
    {
        if ($qty === 0) {
            return false;
        }
        try {
            DB::transaction(fn () => BatchAllocation::create([
                'batch_id' => $batchId, 'quantity' => $qty, 'type' => $type, 'ref' => $ref, 'origin_ref' => $originRef, 'occurred_at' => $at,
            ]));
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public static function tracks(int $itemId): bool
    {
        return (bool) Item::whereKey($itemId)->value('tracks_expiry');
    }

    /**
     * Batch yang masih punya sisa, per barang, untuk dibawa ke perangkat kasir (yang menilai kedaluwarsa dengan jamnya sendiri).
     *
     * @param  list<int>  $itemIds
     * @return array<int, list<array{expiry_date: string, qty: int}>>
     */
    public static function summary(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $out = [];
        $rows = Batch::query()->whereIn('item_id', $itemIds)
            ->selectRaw('item_id, expiry_date, SUM((SELECT COALESCE(SUM(quantity), 0) FROM batch_allocations WHERE batch_allocations.batch_id = batches.id)) AS qty')
            ->groupBy('item_id', 'expiry_date')->orderBy('expiry_date')->get();
        foreach ($rows as $r) {
            if ((int) $r->qty > 0) {
                $out[(int) $r->item_id][] = ['expiry_date' => (string) substr((string) $r->getRawOriginal('expiry_date'), 0, 10), 'qty' => (int) $r->qty];
            }
        }

        return $out;
    }

    public static function remaining(int $batchId): int
    {
        return (int) BatchAllocation::where('batch_id', $batchId)->sum('quantity');
    }

    /**
     * Ambil `$qty` satuan dasar dari batch yang masih layak jual pada tanggal penjualan, yang paling dulu kedaluwarsa lebih dulu.
     * Mengembalikan jumlah yang tidak tertutup batch layak dan sisa batch kedaluwarsa pada saat itu.
     *
     * @return array{shortfall: int, expired_left: int}
     */
    public static function allocateSale(int $itemId, int $qty, string $ref, CarbonInterface $soldAt): array
    {
        $day = $soldAt->copy()->timezone(config('app.timezone'))->toDateString();
        $need = $qty;

        foreach (self::open($itemId)->where('expiry_date', '>=', $day)->get() as $row) {
            if ($need <= 0) {
                break;
            }
            $take = min($need, (int) $row->qty_left);
            if (self::post((int) $row->id, -$take, 'sale', $ref, $soldAt)) {
                $need -= $take;
            }
        }

        $expiredLeft = (int) self::open($itemId)->where('expiry_date', '<', $day)->get()->sum('qty_left');

        return ['shortfall' => $need, 'expired_left' => $expiredLeft];
    }

    /**
     * Kembalikan sampai `$qty` ke batch tempat penjualan `$originRef` mengambilnya (tidak melebihi yang diambil dan belum dikembalikan).
     * Mengembalikan jumlah yang benar-benar masuk kembali ke batch.
     */
    public static function restore(string $originRef, int $qty, string $type, string $ref, CarbonInterface $at): int
    {
        $took = BatchAllocation::where('ref', $originRef)->where('type', 'sale')->orderBy('id')->get();
        $back = 0;
        foreach ($took as $a) {
            if ($qty <= 0) {
                break;
            }
            $already = (int) BatchAllocation::where('batch_id', $a->batch_id)->where('origin_ref', $originRef)->sum('quantity');
            $room = -$a->quantity - $already;
            $put = min($qty, $room);
            if ($put > 0 && self::post($a->batch_id, $put, $type, $ref, $at, $originRef)) {
                $qty -= $put;
                $back += $put;
            }
        }

        return $back;
    }

    /** Baris batch dengan sisa > 0 untuk satu barang, berurutan menurut kedaluwarsa. */
    private static function open(int $itemId): Builder
    {
        return Batch::query()
            ->select('batches.*')
            ->selectRaw('(SELECT COALESCE(SUM(quantity), 0) FROM batch_allocations WHERE batch_allocations.batch_id = batches.id) AS qty_left')
            ->where('item_id', $itemId)
            ->whereRaw('(SELECT COALESCE(SUM(quantity), 0) FROM batch_allocations WHERE batch_allocations.batch_id = batches.id) > 0')
            ->orderBy('expiry_date')->orderBy('id');
    }
}
