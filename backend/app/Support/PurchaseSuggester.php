<?php

namespace App\Support;

use App\Models\Item;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Unit;

/**
 * Daftar belanja saran per pemasok. Hanya saran: tidak membuat pesanan dan tidak mengubah apa pun.
 *
 * Permintaan = penjualan BERSIH `WINDOW_DAYS` hari terakhir, dibaca dari buku besar stok:
 * penjualan, dikurangi void dan retur layak jual (retur rusak masuk lalu keluar, jadi tidak mengurangi permintaan).
 * Titik pesan ulang = stok minimum + permintaan selama lead time pemasok.
 * Sasaran = stok minimum + permintaan selama (lead time + hari cadangan). Saran = sasaran - stok sekarang, bila stok <= titik pesan ulang.
 * Seluruh hitungan memakai bilangan bulat (pembulatan ke atas), tidak ada pecahan.
 */
class PurchaseSuggester
{
    public const WINDOW_DAYS = 28;

    private const DEMAND_TYPES = ['sale', 'sale_void', 'return_in', 'damaged_out'];

    /** @return array<string, mixed> */
    public static function build(bool $withCosts): array
    {
        $cover = (int) (Setting::current()['purchase_cover_days'] ?? 7);
        $since = now()->subDays(self::WINDOW_DAYS);

        $demand = StockMovement::query()
            ->whereIn('type', self::DEMAND_TYPES)->where('occurred_at', '>=', $since)
            ->groupBy('item_id')->selectRaw('item_id, -SUM(quantity) AS sold')->pluck('sold', 'item_id');

        $suppliers = Supplier::all()->keyBy('id');
        $units = Unit::pluck('name', 'id');
        $groups = [];

        foreach (Item::with('conversions')->where('is_active', true)->orderBy('name')->get() as $item) {
            $supplier = $item->supplier_id ? $suppliers->get($item->supplier_id) : null;
            $lead = (int) ($supplier?->lead_time_days ?? 0);
            $sold = max(0, (int) ($demand[$item->id] ?? 0));
            $min = (int) $item->min_stock;
            $stock = (int) $item->stock_qty;

            $reorderPoint = $min + self::ceilDiv($sold * $lead, self::WINDOW_DAYS);
            $target = $min + self::ceilDiv($sold * ($lead + $cover), self::WINDOW_DAYS);
            $qty = $target - $stock;
            if ($stock > $reorderPoint || $qty <= 0) {
                continue;
            }

            $pack = $item->conversions->sortByDesc('factor')->first();
            $line = [
                'item_id' => $item->id, 'name' => $item->name, 'stock_qty' => $stock, 'min_stock' => $min, 'sold_28d' => $sold,
                'reorder_point' => $reorderPoint, 'target' => $target, 'qty' => $qty, 'below_min' => $min > 0 && $stock < $min,
                'pack' => $pack ? [
                    'unit_id' => $pack->unit_id, 'name' => $units[$pack->unit_id] ?? '',
                    'factor' => (int) $pack->factor, 'packs' => self::ceilDiv($qty, (int) $pack->factor),
                ] : null,
            ];
            if ($withCosts) {
                $line['est_cost'] = $qty * (int) $item->cost;
            }

            $key = $supplier?->id ?? 0;
            $groups[$key] ??= [
                'supplier_id' => $supplier?->id, 'name' => $supplier?->name, 'phone' => $supplier?->phone,
                'lead_time_days' => $supplier?->lead_time_days, 'items' => [],
            ];
            $groups[$key]['items'][] = $line;
        }

        // urut nama pemasok; barang tanpa pemasok di akhir
        uasort($groups, fn ($a, $b) => ($a['name'] === null) <=> ($b['name'] === null) ?: strcmp((string) $a['name'], (string) $b['name']));
        $out = [];
        foreach ($groups as $g) {
            if ($withCosts) {
                $g['total_cost'] = array_sum(array_column($g['items'], 'est_cost'));
            }
            $out[] = $g;
        }

        return ['window_days' => self::WINDOW_DAYS, 'cover_days' => $cover, 'generated_at' => now()->toIso8601String(), 'suppliers' => $out];
    }

    private static function ceilDiv(int $n, int $d): int
    {
        return intdiv($n + $d - 1, $d);
    }
}
