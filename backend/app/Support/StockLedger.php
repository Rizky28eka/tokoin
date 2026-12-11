<?php

namespace App\Support;

use App\Models\Item;
use App\Models\StockMovement;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * SATU-SATUNYA jalan mengubah stok. Setiap perubahan adalah satu baris mutasi bertanda; saldo barang adalah jumlahnya.
 * Stok BOLEH negatif: penjualan offline yang tiba terlambat sudah mengeluarkan barang dari toko, jadi tidak ditolak
 * (penandaan dan rekonsiliasinya di tugas 3.6). Memposting mutasi yang (jenis, rujukan)-nya sudah ada tidak melakukan apa-apa,
 * sehingga operasi sinkron yang diulang tidak pernah mengurangi stok dua kali.
 */
class StockLedger
{
    /** @return bool true bila mutasi baru ditulis, false bila sudah pernah diposting */
    public static function post(
        int $itemId,
        int $quantity,
        string $type,
        string $ref,
        CarbonInterface $occurredAt,
        ?int $userId = null,
        ?int $deviceId = null,
        ?string $reason = null,
    ): bool {
        if ($quantity === 0) {
            return false;
        }

        return DB::transaction(function () use ($itemId, $quantity, $type, $ref, $occurredAt, $userId, $deviceId, $reason) {
            // Kunci baris barang LEBIH DULU. Tanpa ini, INSERT mutasi mengambil kunci bersama lewat foreign key ke `items`, lalu UPDATE saldo
            // meminta kunci eksklusif: dua penjualan serentak untuk barang yang sama saling menunggu (deadlock MySQL 1213, terbukti di
            // tests/Concurrency/concurrency.php).
            Item::whereKey($itemId)->lockForUpdate()->value('id');

            try {
                // savepoint: pelanggaran unik tidak boleh membatalkan transaksi pemanggil
                DB::transaction(fn () => StockMovement::create([
                    'item_id' => $itemId, 'quantity' => $quantity, 'type' => $type, 'ref' => $ref, 'reason' => $reason,
                    'occurred_at' => $occurredAt, 'user_id' => $userId, 'device_id' => $deviceId,
                ]));
            } catch (UniqueConstraintViolationException) {
                return false;
            }

            // updated_at ikut naik agar perangkat yang menarik barang sejak kursor melihat stok barunya
            Item::whereKey($itemId)->update(['stock_qty' => DB::raw('stock_qty + ('.$quantity.')'), 'updated_at' => now()]);
            StockFlags::afterPost($itemId, (int) Item::whereKey($itemId)->value('stock_qty'), $type, $ref, $occurredAt, $userId);

            return true;
        });
    }

    /** Saldo menurut jumlah mutasi (sumber kebenaran). */
    public static function balance(int $itemId): int
    {
        return (int) StockMovement::where('item_id', $itemId)->sum('quantity');
    }

    /** Barang yang salinan cepatnya menyimpang dari jumlah mutasi. @return array<int, array{stored: int, ledger: int}> */
    public static function drift(): array
    {
        $ledger = StockMovement::query()->groupBy('item_id')->selectRaw('item_id, SUM(quantity) as q')->pluck('q', 'item_id');
        $out = [];
        foreach (Item::query()->get(['id', 'stock_qty']) as $item) {
            $l = (int) ($ledger[$item->id] ?? 0);
            if ($l !== (int) $item->stock_qty) {
                $out[$item->id] = ['stored' => (int) $item->stock_qty, 'ledger' => $l];
            }
        }

        return $out;
    }
}
