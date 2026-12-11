<?php

namespace Tests\Unit;

use App\Support\Promos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Vektor yang sama dipakai tes klien (promo.test.ts): hasil promo harus identik di kedua sisi. */
class PromoVectorsTest extends TestCase
{
    /** @return array<string, array{0: array}> */
    public static function vectors(): array
    {
        $fx = json_decode(file_get_contents(__DIR__.'/../../../docs/contract/promo-vectors.json'), true);

        return collect($fx['cases'])->mapWithKeys(fn ($c) => [$c['name'] => [$c]])->all();
    }

    #[DataProvider('vectors')]
    public function test_matches_the_shared_vector(array $c): void
    {
        $this->assertSame($c['expect'], Promos::evaluate($c['lines'], $c['promos'], $c['at']));
    }
}
