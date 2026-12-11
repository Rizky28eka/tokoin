<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Mesin promo di server. Harus memberi hasil yang sama dengan `frontend/src/lib/promo.ts`; keduanya diuji dengan
 * vektor bersama `docs/contract/promo-vectors.json`. Semua uang bilangan bulat rupiah.
 *
 * Aturan menumpuk: lihat komentar di promo.ts (promo tidak menumpuk tidak berlaku pada baris berdiskon manual,
 * satu promo tidak menumpuk terbesar per baris, belanja minimum tidak menumpuk hanya bila tidak ada promo baris).
 */
class Promos
{
    /**
     * @param  list<array<string, mixed>>  $lines  itemId, unitId, baseUnitId, unitPrice, qty, subtotal, discount
     * @param  list<array<string, mixed>>  $promos  bentuk datar camelCase (lihat toArray)
     * @param  array{date: string, dow: int, minutes: int}  $at
     * @return array{lineAmounts: list<int>, cartAmount: int, applied: list<array{promoId: int, name: string, amount: int}>}
     */
    public static function evaluate(array $lines, array $promos, array $at): array
    {
        $active = array_values(array_filter($promos, fn (array $p) => self::isActiveAt($p, $at)));
        usort($active, fn ($a, $b) => $a['id'] <=> $b['id']);
        $totals = [];
        $note = function (array $p, int $amount) use (&$totals) {
            if ($amount > 0) {
                $totals[$p['id']] = ($totals[$p['id']] ?? 0) + $amount;
            }
        };

        $lineAmounts = [];
        foreach ($lines as $l) {
            $room = $l['subtotal'] - $l['discount'];
            $cands = [];
            foreach ($active as $p) {
                if ($p['type'] === 'min_spend' || (! $p['stackable'] && $l['discount'] !== 0)) {
                    continue;
                }
                $amount = self::lineDiscount($p, $l);
                if ($amount > 0) {
                    $cands[] = ['p' => $p, 'amount' => $amount];
                }
            }
            $single = array_values(array_filter($cands, fn ($c) => ! $c['p']['stackable']));
            usort($single, fn ($a, $b) => [$b['amount'], $a['p']['id']] <=> [$a['amount'], $b['p']['id']]);
            $picked = array_merge($single ? [$single[0]] : [], array_values(array_filter($cands, fn ($c) => $c['p']['stackable'])));
            $left = $room;
            foreach ($picked as $c) {
                $take = min($c['amount'], $left);
                $left -= $take;
                $note($c['p'], $take);
            }
            $lineAmounts[] = $room - $left;
        }

        $lineSum = array_sum($lineAmounts);
        $base = array_sum(array_map(fn ($l) => $l['subtotal'] - $l['discount'], $lines)) - $lineSum;
        $spends = [];
        foreach ($active as $p) {
            if ($p['type'] !== 'min_spend') {
                continue;
            }
            $amount = self::cartDiscount($p, $base);
            if ($amount > 0) {
                $spends[] = ['p' => $p, 'amount' => $amount];
            }
        }
        $single = $lineSum === 0 ? array_values(array_filter($spends, fn ($c) => ! $c['p']['stackable'])) : [];
        usort($single, fn ($a, $b) => [$b['amount'], $a['p']['id']] <=> [$a['amount'], $b['p']['id']]);
        $cartLeft = $base;
        foreach (array_merge($single ? [$single[0]] : [], array_values(array_filter($spends, fn ($c) => $c['p']['stackable']))) as $c) {
            $take = min($c['amount'], $cartLeft);
            $cartLeft -= $take;
            $note($c['p'], $take);
        }

        ksort($totals);
        $names = array_column($active, 'name', 'id');
        $applied = [];
        foreach ($totals as $id => $amount) {
            $applied[] = ['promoId' => (int) $id, 'name' => $names[$id], 'amount' => $amount];
        }

        return ['lineAmounts' => $lineAmounts, 'cartAmount' => $base - $cartLeft, 'applied' => $applied];
    }

    /** @param array<string, mixed> $p */
    public static function isActiveAt(array $p, array $t): bool
    {
        if ($p['startsOn'] && $t['date'] < $p['startsOn']) {
            return false;
        }
        if ($p['endsOn'] && $t['date'] > $p['endsOn']) {
            return false;
        }
        if ($p['days'] && ! in_array($t['dow'], $p['days'], true)) {
            return false;
        }
        if ($p['timeFrom'] && $p['timeTo']) {
            $from = self::minutes($p['timeFrom']);
            $to = self::minutes($p['timeTo']);

            return $from <= $to ? ($t['minutes'] >= $from && $t['minutes'] < $to) : ($t['minutes'] >= $from || $t['minutes'] < $to);
        }

        return true;
    }

    /** Waktu lokal toko (zona waktu dari pengaturan) untuk saat penjualan. */
    public static function localTime(\DateTimeInterface $at, string $timezone): array
    {
        $local = Carbon::instance($at)->setTimezone($timezone);

        return ['date' => $local->format('Y-m-d'), 'dow' => (int) $local->format('w'), 'minutes' => (int) $local->format('G') * 60 + (int) $local->format('i')];
    }

    private static function minutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return $h * 60 + $m;
    }

    private static function roundDiv(int $numerator, int $denominator): int
    {
        return intdiv($numerator * 2 + $denominator, $denominator * 2);
    }

    /** @param array<string, mixed> $p */
    private static function lineDiscount(array $p, array $l): int
    {
        if ($p['itemId'] !== $l['itemId'] || ($p['unitId'] ?? $l['baseUnitId']) !== $l['unitId']) {
            return 0;
        }

        return match ($p['type']) {
            'buy_x_get_y' => ($p['buyQty'] ?? 0) < 1 || ($p['freeQty'] ?? 0) < 1 ? 0
                : intdiv($l['qty'], $p['buyQty'] + $p['freeQty']) * $p['freeQty'] * $l['unitPrice'],
            'bundle' => ($p['bundleQty'] ?? 0) < 2 || $p['bundlePrice'] === null ? 0
                : intdiv($l['qty'], $p['bundleQty']) * max(0, $p['bundleQty'] * $l['unitPrice'] - $p['bundlePrice']),
            'time_price' => $p['price'] === null ? 0 : max(0, $l['unitPrice'] - $p['price']) * $l['qty'],
            default => 0,
        };
    }

    /** @param array<string, mixed> $p */
    private static function cartDiscount(array $p, int $base): int
    {
        if ($p['minAmount'] === null || $p['discountType'] === null || $p['discountValue'] === null || $base < $p['minAmount']) {
            return 0;
        }
        $raw = $p['discountType'] === 'percent' ? self::roundDiv($base * min($p['discountValue'], 100), 100) : $p['discountValue'];
        $capped = $p['discountType'] === 'percent' && $p['maxDiscount'] !== null ? min($raw, $p['maxDiscount']) : $raw;

        return min($capped, $base);
    }
}
