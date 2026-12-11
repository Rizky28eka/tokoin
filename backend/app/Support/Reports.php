<?php

namespace App\Support;

use App\Models\Item;
use App\Models\Setting;
use App\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Laporan. Rentang tanggal dipahami dalam jam toko (pengaturan `timezone`) lalu diubah ke UTC; pengelompokan harian/bulanan juga menurut jam toko.
 * Agregasi per hari dikerjakan di PHP (bukan fungsi tanggal SQL) agar hasilnya sama di SQLite dan MySQL; cukup untuk volume satu toko, rentang dibatasi.
 * Penjualan berstatus void tidak dihitung sebagai omzet. Biaya dan margin hanya untuk Owner (`$withCost`).
 */
class Reports
{
    public const MAX_DAYS = 366;

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string} awal (UTC), akhir eksklusif (UTC), zona waktu */
    public static function range(string $from, string $to): array
    {
        $tz = Setting::current()['timezone'];
        $start = CarbonImmutable::parse($from, $tz)->startOfDay();
        $end = CarbonImmutable::parse($to, $tz)->addDay()->startOfDay();
        if ($end <= $start) {
            throw new \InvalidArgumentException('Tanggal akhir tidak boleh sebelum tanggal awal.');
        }
        if ($start->diffInDays($end) > self::MAX_DAYS) {
            throw new \InvalidArgumentException('Rentang laporan paling lama '.self::MAX_DAYS.' hari.');
        }

        return [$start->utc(), $end->utc(), $tz];
    }

    private static function key(string $at, string $tz, string $group): string
    {
        $local = CarbonImmutable::parse($at, 'UTC')->setTimezone($tz);

        return $group === 'month' ? $local->format('Y-m') : $local->format('Y-m-d');
    }

    /** @return array{rows: list<array<string, mixed>>, totals: array<string, int>, payments: array<string, int>} */
    public static function sales(string $from, string $to, string $group): array
    {
        [$start, $end, $tz] = self::range($from, $to);
        $rows = [];
        // semua periode dalam rentang muncul (hari tanpa penjualan = nol) supaya grafik tidak melompat
        $zero = ['sales_count' => 0, 'gross' => 0, 'discounts' => 0, 'promo' => 0, 'rounding' => 0, 'net' => 0, 'returns_count' => 0, 'returns' => 0, 'voids_count' => 0, 'voids' => 0];
        for ($d = $start->setTimezone($tz); $d < $end; $d = $d->addDay()) {
            $rows[$group === 'month' ? $d->format('Y-m') : $d->format('Y-m-d')] ??= ['period' => $group === 'month' ? $d->format('Y-m') : $d->format('Y-m-d')] + $zero;
        }

        DB::table('sales')->where('sold_at', '>=', $start)->where('sold_at', '<', $end)
            ->select('sold_at', 'status', 'subtotal', 'line_discounts', 'cart_discount', 'promo_discount', 'rounding', 'total')
            ->orderBy('id')->chunk(2000, function ($chunk) use (&$rows, $tz, $group) {
                foreach ($chunk as $s) {
                    $r = &$rows[self::key($s->sold_at, $tz, $group)];
                    if ($s->status === 'void') {
                        $r['voids_count']++;
                        $r['voids'] += $s->total;
                    } else {
                        $r['sales_count']++;
                        $r['gross'] += $s->subtotal;
                        $r['discounts'] += $s->line_discounts + $s->cart_discount;
                        $r['promo'] += $s->promo_discount;
                        $r['rounding'] += $s->rounding;
                        $r['net'] += $s->total;
                    }
                    unset($r);
                }
            });

        DB::table('returns')->where('returned_at', '>=', $start)->where('returned_at', '<', $end)->select('returned_at', 'total')->orderBy('id')
            ->chunk(2000, function ($chunk) use (&$rows, $tz, $group) {
                foreach ($chunk as $r) {
                    $k = self::key($r->returned_at, $tz, $group);
                    $rows[$k]['returns_count']++;
                    $rows[$k]['returns'] += $r->total;
                }
            });

        $rows = array_values(array_map(fn ($r) => $r + ['net_after_returns' => $r['net'] - $r['returns']], $rows));
        $totals = [];
        foreach (array_keys($rows[0] ?? []) as $col) {
            if ($col !== 'period') {
                $totals[$col] = array_sum(array_column($rows, $col));
            }
        }

        $payments = DB::table('sale_payments')->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.status', '!=', 'void')->where('sales.sold_at', '>=', $start)->where('sales.sold_at', '<', $end)
            ->groupBy('sale_payments.method')->selectRaw('sale_payments.method as method, SUM(sale_payments.amount) as amount')->pluck('amount', 'method')
            ->map(fn ($v) => (int) $v)->all();

        return ['rows' => $rows, 'totals' => $totals, 'payments' => $payments];
    }

    /** @return array{rows: list<array<string, mixed>>, by_category: list<array<string, mixed>>, totals: array<string, mixed>} */
    public static function items(string $from, string $to, bool $withCost): array
    {
        [$start, $end] = self::range($from, $to);

        $sold = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
            ->where('sales.status', '!=', 'void')->where('sales.sold_at', '>=', $start)->where('sales.sold_at', '<', $end)
            ->groupBy('sale_lines.item_id')
            ->selectRaw('sale_lines.item_id as item_id, SUM(sale_lines.base_qty) as qty, SUM(sale_lines.total) as revenue, SUM(COALESCE(sale_lines.cost_total, 0)) as cost, SUM(CASE WHEN sale_lines.cost_total IS NULL THEN 1 ELSE 0 END) as no_cost_lines')
            ->get()->keyBy('item_id');

        // retur dalam rentang: mengurangi omzet; biaya hanya kembali bila barangnya bisa dijual lagi
        $returned = [];
        DB::table('return_lines')->join('returns', 'returns.id', '=', 'return_lines.return_id')->join('sale_lines', 'sale_lines.id', '=', 'return_lines.sale_line_id')
            ->where('returns.returned_at', '>=', $start)->where('returns.returned_at', '<', $end)
            ->select('sale_lines.item_id', 'return_lines.qty as r_qty', 'return_lines.amount', 'return_lines.condition', 'sale_lines.qty as s_qty', 'sale_lines.base_qty', 'sale_lines.cost_total')
            ->orderBy('return_lines.id')->each(function ($l) use (&$returned) {
                $r = &$returned[$l->item_id];
                $r ??= ['qty' => 0, 'amount' => 0, 'cost' => 0];
                $r['qty'] += intdiv($l->r_qty * $l->base_qty, max(1, $l->s_qty));
                $r['amount'] += $l->amount;
                $r['cost'] += $l->condition === 'resellable' && $l->cost_total !== null ? intdiv($l->cost_total * $l->r_qty, max(1, $l->s_qty)) : 0;
                unset($r);
            });

        $cats = DB::table('categories')->pluck('name', 'id');
        $rows = [];
        foreach (Item::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'category_id', 'stock_qty']) as $i) {
            $s = $sold[$i->id] ?? null;
            $ret = $returned[$i->id] ?? ['qty' => 0, 'amount' => 0, 'cost' => 0];
            $qty = (int) ($s->qty ?? 0) - $ret['qty'];
            $revenue = (int) ($s->revenue ?? 0) - $ret['amount'];
            $row = ['item_id' => $i->id, 'code' => $i->code, 'name' => $i->name, 'category' => $cats[$i->category_id] ?? 'Tanpa kategori', 'qty_sold' => $qty, 'revenue' => $revenue, 'stock_qty' => (int) $i->stock_qty];
            if ($withCost) {
                $cost = (int) ($s->cost ?? 0) - $ret['cost'];
                $row += ['cost' => $cost, 'margin' => $revenue - $cost, 'cost_incomplete' => (int) ($s->no_cost_lines ?? 0) > 0];
            }
            $rows[] = $row;
        }

        $by = [];
        foreach ($rows as $r) {
            $c = &$by[$r['category']];
            $c ??= ['category' => $r['category'], 'qty_sold' => 0, 'revenue' => 0] + ($withCost ? ['cost' => 0, 'margin' => 0] : []);
            foreach (['qty_sold', 'revenue'] + ($withCost ? [2 => 'cost', 3 => 'margin'] : []) as $col) {
                $c[$col] += $r[$col];
            }
            unset($c);
        }
        usort($by, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);

        $totals = ['qty_sold' => array_sum(array_column($rows, 'qty_sold')), 'revenue' => array_sum(array_column($rows, 'revenue'))];
        if ($withCost) {
            $totals += ['cost' => array_sum(array_column($rows, 'cost')), 'margin' => array_sum(array_column($rows, 'margin')), 'cost_incomplete' => in_array(true, array_column($rows, 'cost_incomplete'), true)];
        }

        return ['rows' => $rows, 'by_category' => array_values($by), 'totals' => $totals];
    }

    /** Barang bertumpuk stok yang tidak laku dalam $days hari (barang yang baru dibuat dalam rentang itu tidak dihitung "mati"). */
    public static function deadStock(int $days, bool $withCost): array
    {
        $since = now()->subDays($days);
        $rows = Item::where('is_active', true)->where('stock_qty', '>', 0)->where('created_at', '<', $since)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
                ->whereColumn('sale_lines.item_id', 'items.id')->where('sales.status', '!=', 'void')->where('sales.sold_at', '>=', $since))
            ->orderByDesc('stock_qty')->get(['id', 'code', 'name', 'stock_qty', 'cost'])
            ->map(function (Item $i) use ($withCost) {
                $last = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sale_lines.item_id', $i->id)->where('sales.status', '!=', 'void')->max('sales.sold_at');

                return ['item_id' => $i->id, 'code' => $i->code, 'name' => $i->name, 'stock_qty' => (int) $i->stock_qty, 'last_sold_at' => $last]
                    + ($withCost ? ['value' => (int) $i->stock_qty * (int) $i->cost] : []);
            })->all();

        return ['rows' => $rows, 'totals' => ['items' => count($rows)] + ($withCost ? ['value' => array_sum(array_column($rows, 'value'))] : [])];
    }

    public static function cashiers(string $from, string $to): array
    {
        [$start, $end] = self::range($from, $to);
        $users = DB::table('users')->pluck('name', 'id');
        $rows = [];
        $ensure = function (int $id) use (&$rows, $users): void {
            $rows[$id] ??= ['user_id' => $id, 'cashier' => $users[$id] ?? "#{$id}", 'sales_count' => 0, 'net' => 0, 'voids_count' => 0, 'returns_count' => 0, 'shifts_closed' => 0, 'variance' => 0, 'shifts_with_variance' => 0];
        };

        DB::table('sales')->where('sold_at', '>=', $start)->where('sold_at', '<', $end)->select('user_id', 'status', 'total')->orderBy('id')->each(function ($s) use (&$rows, $ensure) {
            $ensure($s->user_id);
            $r = &$rows[$s->user_id];
            if ($s->status === 'void') {
                $r['voids_count']++;
            } else {
                $r['sales_count']++;
                $r['net'] += $s->total;
            }
        });
        DB::table('returns')->where('returned_at', '>=', $start)->where('returned_at', '<', $end)->select('user_id')->orderBy('id')->each(function ($x) use (&$rows, $ensure) {
            $ensure($x->user_id);
            $r = &$rows[$x->user_id];
            $r['returns_count']++;
        });
        foreach (Shift::whereNotNull('closed_at')->where('closed_at', '>=', $start)->where('closed_at', '<', $end)->get() as $shift) {
            $v = (int) $shift->variance();
            $ensure($shift->user_id);
            $r = &$rows[$shift->user_id];
            $r['shifts_closed']++;
            $r['variance'] += $v;
            $r['shifts_with_variance'] += $v !== 0 ? 1 : 0;
        }
        $rows = array_values($rows);
        usort($rows, fn ($a, $b) => $b['net'] <=> $a['net']);

        return ['rows' => $rows, 'totals' => ['sales_count' => array_sum(array_column($rows, 'sales_count')), 'net' => array_sum(array_column($rows, 'net')), 'variance' => array_sum(array_column($rows, 'variance'))]];
    }

    /** Nilai stok menurut biaya rata-rata sekarang; stok negatif tidak dihitung. */
    public static function stockValue(): array
    {
        $cats = DB::table('categories')->pluck('name', 'id');
        $by = [];
        foreach (Item::where('is_active', true)->get(['category_id', 'stock_qty', 'cost']) as $i) {
            $name = $cats[$i->category_id] ?? 'Tanpa kategori';
            $c = &$by[$name];
            $c ??= ['category' => $name, 'items' => 0, 'qty' => 0, 'value' => 0];
            $c['items']++;
            $c['qty'] += max(0, (int) $i->stock_qty);
            $c['value'] += max(0, (int) $i->stock_qty) * (int) $i->cost;
            unset($c);
        }
        $rows = array_values($by);
        usort($rows, fn ($a, $b) => $b['value'] <=> $a['value']);

        return ['rows' => $rows, 'totals' => ['items' => array_sum(array_column($rows, 'items')), 'qty' => array_sum(array_column($rows, 'qty')), 'value' => array_sum(array_column($rows, 'value'))]];
    }

    /** Persen perubahan dibanding periode sebelumnya, satu desimal; kosong bila pembanding nol (tidak ada dasar untuk persen). */
    private static function delta(int|float $now, int|float $before): ?float
    {
        return $before == 0 ? null : round(($now - $before) / $before * 100, 1);
    }

    /**
     * Kartu "Quick Stats" untuk satu hari (jam toko) dibandingkan dengan hari sebelumnya, plus barang terlaris dan campuran pembayaran.
     * Margin hanya untuk Owner; Manager mendapat kartu Retur sebagai gantinya.
     *
     * @return array{date: string, cards: list<array<string, mixed>>, top_items: list<array<string, mixed>>, payments: array<string, int>, new_orders: int}
     */
    public static function overview(string $date, bool $withCost): array
    {
        $prev = CarbonImmutable::parse($date)->subDay()->format('Y-m-d');
        $today = self::sales($date, $date, 'day');
        $before = self::sales($prev, $prev, 'day');
        $t = $today['totals'];
        $b = $before['totals'];
        $avg = fn (array $x) => $x['sales_count'] > 0 ? intdiv($x['net'], $x['sales_count']) : 0;

        $items = self::items($date, $date, $withCost);
        $cards = [
            ['key' => 'net', 'label' => 'Omzet hari ini', 'value' => $t['net'], 'fmt' => 'rupiah', 'delta' => self::delta($t['net'], $b['net']), 'caption' => 'dibanding kemarin'],
            ['key' => 'sales_count', 'label' => 'Jumlah struk', 'value' => $t['sales_count'], 'fmt' => 'int', 'delta' => self::delta($t['sales_count'], $b['sales_count']), 'caption' => 'dibanding kemarin'],
            ['key' => 'avg_basket', 'label' => 'Rata-rata belanja', 'value' => $avg($t), 'fmt' => 'rupiah', 'delta' => self::delta($avg($t), $avg($b)), 'caption' => 'dibanding kemarin'],
        ];
        $cards[] = $withCost
            ? ['key' => 'margin', 'label' => 'Margin kotor', 'value' => $items['totals']['margin'], 'fmt' => 'rupiah', 'delta' => self::delta($items['totals']['margin'], self::items($prev, $prev, true)['totals']['margin']), 'caption' => 'dibanding kemarin']
            : ['key' => 'returns', 'label' => 'Retur hari ini', 'value' => $t['returns'], 'fmt' => 'rupiah', 'delta' => self::delta($t['returns'], $b['returns']), 'caption' => 'dibanding kemarin'];
        $overdue = Receivables::report(CarbonImmutable::now())['totals']['overdue'];
        $low = Item::where('is_active', true)->where('min_stock', '>', 0)->whereColumn('stock_qty', '<', 'min_stock')->count();
        $cards[] = ['key' => 'overdue', 'label' => 'Piutang menunggak', 'value' => (int) $overdue, 'fmt' => 'rupiah', 'delta' => null, 'caption' => 'perlu ditagih'];
        $cards[] = ['key' => 'low_stock', 'label' => 'Stok menipis', 'value' => $low, 'fmt' => 'int', 'delta' => null, 'caption' => 'di bawah stok minimum'];

        $top = collect($items['rows'])->where('qty_sold', '>', 0)->sortByDesc('qty_sold')->take(5)
            ->map(fn ($r) => ['name' => $r['name'], 'qty_sold' => $r['qty_sold'], 'revenue' => $r['revenue']])->values()->all();

        return ['date' => $date, 'cards' => $cards, 'top_items' => $top, 'payments' => $today['payments'], 'new_orders' => DB::table('orders')->where('status', 'new')->count()];
    }

    /** Teks ringkasan akhir hari untuk WhatsApp pemilik (pemilik yang menekan kirim; tidak ada pengiriman otomatis). */
    public static function daySummaryText(string $date, string $shop): string
    {
        $o = self::overview($date, true);
        $c = collect($o['cards'])->keyBy('key');
        $rp = fn (int $n) => ($n < 0 ? '-' : '').'Rp '.number_format(abs($n), 0, ',', '.');
        $arrow = fn (?float $d) => $d === null ? '' : ' ('.($d >= 0 ? '+' : '').str_replace('.', ',', (string) $d).'% vs kemarin)';

        [$start, $end] = self::range($date, $date);
        $variance = 0;
        $closed = 0;
        foreach (Shift::whereNotNull('closed_at')->where('closed_at', '>=', $start)->where('closed_at', '<', $end)->get() as $sh) {
            $closed++;
            $variance += (int) $sh->variance();
        }

        $lines = ["*{$shop}: ringkasan {$date}*", '',
            'Omzet: '.$rp($c['net']['value']).$arrow($c['net']['delta']),
            "Struk: {$c['sales_count']['value']}".$arrow($c['sales_count']['delta']),
            'Rata-rata belanja: '.$rp($c['avg_basket']['value']),
            'Margin kotor: '.$rp($c['margin']['value']),
        ];
        if ($o['payments']) {
            $names = ['cash' => 'Tunai', 'qris' => 'QRIS', 'kasbon' => 'Kasbon'];
            $lines[] = 'Pembayaran: '.collect($o['payments'])->map(fn ($v, $m) => ($names[$m] ?? $m).' '.$rp($v))->implode(', ');
        }
        if ($o['top_items']) {
            $lines[] = '';
            $lines[] = 'Terlaris:';
            foreach ($o['top_items'] as $i => $t) {
                $lines[] = ($i + 1).". {$t['name']} ({$t['qty_sold']})";
            }
        }
        $lines[] = '';
        if ($closed > 0) {
            $lines[] = "Shift ditutup: {$closed}, selisih kas ".$rp($variance);
        }
        $lines[] = 'Piutang menunggak: '.$rp($c['overdue']['value']);
        $lines[] = "Stok menipis: {$c['low_stock']['value']} barang";
        if ($o['new_orders'] > 0) {
            $lines[] = "Pesanan baru menunggu: {$o['new_orders']}";
        }

        return implode("\n", $lines);
    }
}
