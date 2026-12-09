<?php

namespace App\Support;

/**
 * Hitungan nilai refund. HARUS identik dengan frontend/src/lib/refund.ts; keduanya diuji dengan berkas vektor
 * yang sama (docs/contract/refund-vectors.json).
 *
 * Total struk (sudah termasuk diskon keranjang dan pembulatan) dibagi ke baris menurut nilai barisnya
 * (metode sisa terbesar). Refund per jumlah memakai pembulatan KUMULATIF, sehingga retur satu-satu maupun sekaligus
 * selalu berjumlah tepat sama dengan alokasi barisnya.
 */
class Refund
{
    /**
     * @param  list<int>  $lineTotals
     * @return list<int>
     */
    public static function allocate(array $lineTotals, int $saleTotal): array
    {
        $sum = array_sum($lineTotals);
        if ($sum === 0) {
            return array_fill(0, count($lineTotals), 0);
        }

        $out = [];
        $fracs = [];
        foreach ($lineTotals as $i => $l) {
            $num = $saleTotal * $l; // < 9,2e18 untuk uang rupiah yang masuk akal (dibatasi di validasi)
            $out[$i] = intdiv($num, $sum);
            $fracs[$i] = $num % $sum;
        }

        $remainder = $saleTotal - array_sum($out);
        $order = array_keys($lineTotals);
        usort($order, fn (int $a, int $b) => $fracs[$b] <=> $fracs[$a] ?: $a <=> $b);
        foreach ($order as $i) {
            if ($remainder-- <= 0) {
                break;
            }
            $out[$i]++;
        }

        return $out;
    }

    public static function amount(int $alloc, int $lineQty, int $before, int $qty): int
    {
        return intdiv($alloc * ($before + $qty), $lineQty) - intdiv($alloc * $before, $lineQty);
    }
}
