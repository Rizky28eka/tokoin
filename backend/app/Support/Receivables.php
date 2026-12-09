<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\Setting;
use Carbon\CarbonImmutable;

/**
 * Umur piutang. Dihitung dari JATUH TEMPO (bukan tanggal penjualan) atas utang terbuka (Ledger::openItems: pembayaran sudah
 * dialokasikan ke utang tertua). Bucket menurut hari keterlambatan pada tanggal laporan:
 *   current  = belum jatuh tempo atau jatuh tempo hari itu (belum menunggak)
 *   d1_7     = telat 1 sampai 7 hari
 *   d8_30    = telat 8 sampai 30 hari
 *   d31_plus = telat lebih dari 30 hari
 * Kredit toko (saldo negatif) adalah kewajiban toko, dilaporkan terpisah dan tidak mengurangi piutang.
 */
class Receivables
{
    public const DEFAULT_TEMPLATE = 'Halo {nama}, ini pengingat dari {toko}. Utang Anda sebesar {jumlah} sudah lewat jatuh tempo sejak {jatuh_tempo}. Mohon segera dibayar ya. Terima kasih.';

    public static function bucket(int $daysOverdue): string
    {
        return match (true) {
            $daysOverdue <= 0 => 'current',
            $daysOverdue <= 7 => 'd1_7',
            $daysOverdue <= 30 => 'd8_30',
            default => 'd31_plus',
        };
    }

    /** @return array<string, mixed> */
    public static function report(CarbonImmutable $asOf): array
    {
        $day = $asOf->startOfDay();
        $settings = Setting::current();
        $template = (string) (($settings['reminder_template'] ?? null) ?: self::DEFAULT_TEMPLATE);
        $shop = (string) ($settings['shop_name'] ?? 'Toko');

        $totals = ['current' => 0, 'd1_7' => 0, 'd8_30' => 0, 'd31_plus' => 0];
        $rows = [];

        foreach (Customer::where('balance', '>', 0)->get() as $c) {
            $buckets = ['current' => 0, 'd1_7' => 0, 'd8_30' => 0, 'd31_plus' => 0];
            $overdue = 0;
            $oldestOverdue = null;
            $maxDays = 0;
            foreach (Ledger::openItems($c->id) as $item) {
                $days = (int) CarbonImmutable::parse($item['due_date'])->startOfDay()->diffInDays($day, false);
                $buckets[self::bucket($days)] += $item['open'];
                if ($days > 0) {
                    $overdue += $item['open'];
                    $oldestOverdue = $oldestOverdue === null || $item['due_date'] < $oldestOverdue ? $item['due_date'] : $oldestOverdue;
                }
                $maxDays = max($maxDays, $days);
            }
            foreach ($buckets as $k => $v) {
                $totals[$k] += $v;
            }

            $message = $overdue > 0 ? self::message($template, $c->name, $overdue, $oldestOverdue, $shop) : null;
            $rows[] = [
                'customer_id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'is_active' => $c->is_active,
                'balance' => (int) $c->balance, 'buckets' => $buckets, 'overdue' => $overdue, 'days_overdue' => max(0, $maxDays),
                'oldest_overdue_due' => $oldestOverdue, 'last_reminded_at' => $c->last_reminded_at,
                'message' => $message,
                'phone_missing' => $overdue > 0 && ! $c->phone,
                'whatsapp_url' => $message !== null && $c->phone ? 'https://wa.me/'.$c->phone.'?text='.rawurlencode($message) : null,
            ];
        }

        usort($rows, fn ($a, $b) => [$b['overdue'], $b['balance'], $a['name']] <=> [$a['overdue'], $a['balance'], $b['name']]);
        $overdueTotal = $totals['d1_7'] + $totals['d8_30'] + $totals['d31_plus'];

        return [
            'as_of' => $day->toDateString(),
            'totals' => [
                'buckets' => $totals, 'receivable' => array_sum($totals), 'overdue' => $overdueTotal, 'customers' => count($rows),
                'overdue_without_phone' => count(array_filter($rows, fn ($r) => $r['phone_missing'])),
                'store_credit' => (int) -Customer::where('balance', '<', 0)->sum('balance'),
            ],
            'customers' => $rows,
        ];
    }

    /** Isi pesan dari templat Owner: {nama}, {toko}, {jumlah}, {jatuh_tempo}. Penanda lain dibiarkan apa adanya. */
    public static function message(string $template, string $name, int $overdue, ?string $due, string $shop): string
    {
        return strtr($template, [
            '{nama}' => $name,
            '{toko}' => $shop,
            '{jumlah}' => 'Rp '.number_format($overdue, 0, ',', '.'),
            '{jatuh_tempo}' => $due ? CarbonImmutable::parse($due)->format('d/m/Y') : '-',
        ]);
    }
}
