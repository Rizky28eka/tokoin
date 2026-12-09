<?php

namespace App\Support;

use App\Models\Item;
use App\Models\StockFlag;
use Carbon\CarbonInterface;

/**
 * Menandai stok negatif. Dipanggil StockLedger setelah setiap mutasi baru, di dalam transaksi yang sama.
 * Stok negatif tidak ditolak (penjualan offline yang terlambat sudah mengeluarkan barang), tetapi tidak pernah diam-diam:
 * satu tanda terbuka per barang selama stoknya di bawah 0, dan tertutup hanya ketika stok kembali >= 0 lewat mutasi.
 */
class StockFlags
{
    public static function afterPost(int $itemId, int $newQty, string $type, string $ref, CarbonInterface $occurredAt, ?int $userId): void
    {
        $open = StockFlag::where('open_item_id', $itemId)->first();

        if ($newQty < 0) {
            if ($open) {
                if ($newQty < $open->lowest_qty) {
                    $open->forceFill(['lowest_qty' => $newQty])->save();
                }

                return;
            }
            $flag = StockFlag::create([
                'item_id' => $itemId, 'status' => 'open', 'open_item_id' => $itemId, 'lowest_qty' => $newQty,
                'cause_type' => $type, 'cause_ref' => $ref, 'cause_occurred_at' => $occurredAt, 'opened_at' => now(),
            ]);
            Audit::record('stock.negative_opened', null, Item::find($itemId), $type, [
                'item_id' => $itemId, 'qty' => $newQty, 'cause' => "$type:$ref", 'flag_id' => $flag->id,
            ], $userId);

            return;
        }

        if ($open) {
            $open->forceFill(['status' => 'resolved', 'open_item_id' => null, 'resolved_at' => now(), 'resolved_type' => $type, 'resolved_ref' => $ref])->save();
            Audit::record('stock.negative_resolved', null, Item::find($itemId), $type, [
                'item_id' => $itemId, 'qty' => $newQty, 'by' => "$type:$ref", 'flag_id' => $open->id,
            ], $userId);
        }
    }
}
