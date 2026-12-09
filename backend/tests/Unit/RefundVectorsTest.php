<?php

namespace Tests\Unit;

use App\Support\Refund;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Vektor yang sama dipakai tes klien: hitungan refund harus identik di kedua sisi. */
class RefundVectorsTest extends TestCase
{
    /** @return array<string, array{0: array}> */
    public static function vectors(): array
    {
        $fx = json_decode(file_get_contents(__DIR__.'/../../../docs/contract/refund-vectors.json'), true);

        return collect($fx['cases'])->mapWithKeys(fn ($c) => [$c['name'] => [$c]])->all();
    }

    #[DataProvider('vectors')]
    public function test_matches_the_shared_vector(array $c): void
    {
        $alloc = Refund::allocate($c['lineTotals'], $c['saleTotal']);
        $this->assertSame($c['allocations'], $alloc);

        $returned = array_fill(0, count($c['lineTotals']), 0);
        $got = [];
        foreach ($c['steps'] as $s) {
            $got[] = Refund::amount($alloc[$s['line']], $c['qtys'][$s['line']], $returned[$s['line']], $s['qty']);
            $returned[$s['line']] += $s['qty'];
        }
        $this->assertSame($c['amounts'], $got);
    }

    public function test_full_return_in_any_steps_sums_to_the_allocation(): void
    {
        mt_srand(11);
        for ($n = 0; $n < 300; $n++) {
            $qty = mt_rand(1, 12);
            $alloc = mt_rand(0, 100000);
            $before = 0;
            $sum = 0;
            while ($before < $qty) {
                $q = mt_rand(1, $qty - $before);
                $sum += Refund::amount($alloc, $qty, $before, $q);
                $before += $q;
            }
            $this->assertSame($alloc, $sum);
        }
    }
}
