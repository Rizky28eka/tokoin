<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Item;
use App\Models\Promo;
use App\Models\Sale;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class PromoTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Item $mie;

    protected function setUp(): void
    {
        parent::setUp();
        $pcs = Unit::create(['name' => 'pcs']);
        $this->mie = Item::create(['code' => 'M', 'name' => 'Mie Goreng', 'base_unit_id' => $pcs->id, 'price' => 3500, 'cost' => 2800]);
    }

    private function body(array $over = []): array
    {
        return array_merge(['name' => 'Beli 2 gratis 1', 'type' => 'buy_x_get_y', 'item_id' => $this->mie->id, 'buy_qty' => 2, 'free_qty' => 1], $over);
    }

    public function test_owner_creates_each_type_and_it_is_audited(): void
    {
        [, $token] = $this->signIn(Role::Owner);

        $this->withToken($token)->postJson('/api/promos', $this->body())->assertCreated()
            ->assertJsonPath('type', 'buy_x_get_y')->assertJsonPath('buyQty', 2)->assertJsonPath('stackable', false);
        $this->withToken($token)->postJson('/api/promos', $this->body(['name' => 'Paket 3', 'type' => 'bundle', 'buy_qty' => null, 'free_qty' => null, 'bundle_qty' => 3, 'bundle_price' => 9000]))
            ->assertCreated()->assertJsonPath('bundlePrice', 9000)->assertJsonPath('buyQty', null);
        $this->withToken($token)->postJson('/api/promos', $this->body(['name' => 'Happy hour', 'type' => 'time_price', 'price' => 3000, 'days' => [1, 2, 3], 'time_from' => '14:00', 'time_to' => '17:00']))
            ->assertCreated()->assertJsonPath('days', [1, 2, 3])->assertJsonPath('timeFrom', '14:00');
        $this->withToken($token)->postJson('/api/promos', ['name' => 'Hemat', 'type' => 'min_spend', 'min_amount' => 100000, 'discount_type' => 'percent', 'discount_value' => 10, 'max_discount' => 20000])
            ->assertCreated()->assertJsonPath('itemId', null)->assertJsonPath('maxDiscount', 20000);

        $this->assertSame(4, Promo::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'promo.created']);
    }

    public function test_invalid_promos_are_rejected(): void
    {
        [, $token] = $this->signIn(Role::Owner);

        foreach ([
            $this->body(['buy_qty' => 0]),
            $this->body(['free_qty' => null]),
            $this->body(['item_id' => 9999]),
            $this->body(['type' => 'hadiah']),
            $this->body(['starts_on' => '2026-12-10', 'ends_on' => '2026-12-09']),
            $this->body(['days' => [7]]),
            $this->body(['days' => [1, 1]]),
            $this->body(['time_from' => '14:00']),
            $this->body(['time_from' => '14:00', 'time_to' => '14:00']),
            $this->body(['unit_id' => Unit::create(['name' => 'lusin'])->id]),
            $this->body(['type' => 'bundle', 'bundle_qty' => 3, 'bundle_price' => 10500]),
            $this->body(['type' => 'time_price', 'price' => 3500]),
            ['name' => 'X', 'type' => 'min_spend', 'min_amount' => 1000, 'discount_type' => 'percent', 'discount_value' => 150],
            ['name' => 'X', 'type' => 'min_spend', 'min_amount' => 1000, 'discount_type' => 'amount', 'discount_value' => 500, 'max_discount' => 100],
        ] as $bad) {
            $this->withToken($token)->postJson('/api/promos', $bad)->assertStatus(422);
        }
        $this->assertSame(0, Promo::count());
    }

    public function test_only_the_owner_writes_and_sellers_read_active_promos(): void
    {
        [, $owner] = $this->signIn(Role::Owner);
        [, $manager] = $this->signIn(Role::Manager);
        [, $cashier] = $this->signIn(Role::Cashier);
        [, $clerk] = $this->signIn(Role::StockClerk);

        $id = $this->withToken($owner)->postJson('/api/promos', $this->body())->json('id');
        $this->withToken($owner)->postJson('/api/promos', $this->body(['name' => 'Mati', 'is_active' => false]))->assertCreated();
        $this->withToken($owner)->postJson('/api/promos', $this->body(['name' => 'Lama', 'ends_on' => now()->subDays(5)->toDateString()]))->assertCreated();

        foreach ([$manager, $cashier, $clerk] as $t) {
            $this->app['auth']->forgetGuards(); // pengguna di-cache per proses uji; paksa baca token baru
            $this->withToken($t)->postJson('/api/promos', $this->body())->assertForbidden();
            $this->withToken($t)->patchJson("/api/promos/{$id}", ['name' => 'x'])->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->withToken($clerk)->getJson('/api/promos')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->assertCount(1, $this->withToken($cashier)->getJson('/api/promos')->assertOk()->json('promos'));
        // kasir tidak bisa meminta yang nonaktif; manajer bisa
        $this->assertCount(1, $this->withToken($cashier)->getJson('/api/promos?all=1')->json('promos'));
        $this->app['auth']->forgetGuards();
        $this->assertCount(3, $this->withToken($manager)->getJson('/api/promos?all=1')->json('promos'));
    }

    public function test_partial_update_keeps_the_rest_and_can_deactivate(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        $id = $this->withToken($token)->postJson('/api/promos', $this->body(['days' => [1, 2]]))->json('id');

        $this->withToken($token)->patchJson("/api/promos/{$id}", ['buy_qty' => 3])->assertOk()
            ->assertJsonPath('buyQty', 3)->assertJsonPath('freeQty', 1)->assertJsonPath('days', [1, 2])->assertJsonPath('name', 'Beli 2 gratis 1');
        $this->withToken($token)->patchJson("/api/promos/{$id}", ['is_active' => false])->assertOk()->assertJsonPath('isActive', false);
        $this->withToken($token)->patchJson("/api/promos/{$id}", ['buy_qty' => 0])->assertStatus(422);
        $this->assertDatabaseHas('audit_logs', ['action' => 'promo.updated']);
    }

    public function test_changing_type_clears_fields_of_the_old_type(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        $id = $this->withToken($token)->postJson('/api/promos', $this->body())->json('id');

        $this->withToken($token)->patchJson("/api/promos/{$id}", ['type' => 'time_price', 'price' => 3000])->assertOk()
            ->assertJsonPath('buyQty', null)->assertJsonPath('freeQty', null)->assertJsonPath('price', 3000);
    }

    // ---------- penjualan dengan promo ----------

    private function shiftAndPromo(): array
    {
        [$user, $token] = $this->signIn(Role::Cashier);
        $this->withToken($token)->postJson('/api/sync', ['operations' => [[
            'id' => 'open-1', 'type' => 'shift_open',
            'payload' => ['opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 100000, 'cashier_id' => $user->id, 'device_code' => $this->device->code],
        ]]])->assertJsonPath('results.0.status', 'acknowledged');
        $promo = Promo::create(['name' => 'Beli 2 gratis 1', 'type' => 'buy_x_get_y', 'item_id' => $this->mie->id, 'buy_qty' => 2, 'free_qty' => 1]);

        return [$user, $token, $promo];
    }

    /** 3 mie @3500 dengan promo beli 2 gratis 1: potongan 3500, total 7000. */
    private function promoSale(int $cashierId, int $promoId, array $over = []): array
    {
        return array_merge([
            'shift_id' => 'open-1', 'receipt_no' => 'TKN-A1-20261209-0001', 'created_at' => '2026-12-09T03:00:00.000Z',
            'cashier_id' => $cashierId, 'device_code' => 'A1', 'customer_group_id' => null,
            'subtotal' => 10500, 'line_discounts' => 0, 'cart_discount' => 0, 'promo_discount' => 3500, 'rounding' => 0, 'total' => 7000,
            'promos' => [['promoId' => $promoId, 'name' => 'Beli 2 gratis 1', 'amount' => 3500]],
            'lines' => [[
                'itemId' => $this->mie->id, 'name' => 'Mie Goreng', 'unitId' => $this->mie->base_unit_id, 'qty' => 3, 'baseQty' => 3,
                'unitPrice' => 3500, 'listPrice' => 3500, 'subtotal' => 10500, 'discount' => 0, 'promoDiscount' => 3500, 'total' => 7000,
            ]],
            'payments' => [['method' => 'cash', 'amount' => 7000, 'tendered' => 7000, 'change' => 0]],
        ], $over);
    }

    private function push(string $token, array $payload)
    {
        return $this->withToken($token)->postJson('/api/sync', ['operations' => [['id' => 'op-1', 'type' => 'sale', 'payload' => $payload]]]);
    }

    public function test_a_correct_promo_sale_is_stored_without_flags(): void
    {
        [$user, $token, $promo] = $this->shiftAndPromo();

        $this->push($token, $this->promoSale($user->id, $promo->id))->assertJsonPath('results.0.status', 'acknowledged')->assertJsonMissingPath('results.0.flags');

        $sale = Sale::with(['lines', 'promos'])->firstOrFail();
        $this->assertSame(3500, $sale->promo_discount);
        $this->assertSame(0, $sale->line_discounts);
        $this->assertSame(3500, $sale->lines[0]->promo_discount);
        $this->assertSame(7000, $sale->lines[0]->total);
        $this->assertSame([[$promo->id, 'Beli 2 gratis 1', 3500]], $sale->promos->map(fn ($p) => [$p->promo_id, $p->name, $p->amount])->all());
        $this->assertNull($sale->flags);
    }

    public function test_promo_discount_does_not_count_against_the_manual_discount_limit(): void
    {
        [$user, $token, $promo] = $this->shiftAndPromo();
        // potongan 33% dari subtotal, jauh di atas batas kasir 5%, tetapi seluruhnya promo
        $this->push($token, $this->promoSale($user->id, $promo->id))->assertJsonMissingPath('results.0.flags');
        $this->assertNull(Sale::firstOrFail()->flags);
    }

    public function test_inconsistent_promo_arithmetic_is_rejected(): void
    {
        [$user, $token, $promo] = $this->shiftAndPromo();

        $cases = [
            'total tidak memperhitungkan promo' => ['total' => 10500, 'payments' => [['method' => 'cash', 'amount' => 10500, 'tendered' => 10500, 'change' => 0]]],
            'rincian promo tidak sama dengan potongan' => ['promos' => [['promoId' => $promo->id, 'name' => 'x', 'amount' => 3000]]],
            'potongan promo kurang dari jumlah baris' => ['promo_discount' => 1000, 'promos' => [['promoId' => $promo->id, 'name' => 'x', 'amount' => 1000]]],
            'potongan promo melebihi harga' => ['promo_discount' => 20000, 'promos' => [['promoId' => $promo->id, 'name' => 'x', 'amount' => 20000]]],
        ];
        foreach ($cases as $why => $over) {
            $this->push($token, $this->promoSale($user->id, $promo->id, $over))->assertJsonPath('results.0.status', 'rejected', $why);
        }
        $this->assertSame(0, Sale::count());
    }

    public function test_line_promo_that_does_not_add_up_is_rejected(): void
    {
        [$user, $token, $promo] = $this->shiftAndPromo();
        $sale = $this->promoSale($user->id, $promo->id);
        $sale['lines'][0]['total'] = 7500;

        $this->push($token, $sale)->assertJsonPath('results.0.status', 'rejected');
    }

    public function test_overstated_promo_is_accepted_but_flagged_for_review(): void
    {
        [$user, $token, $promo] = $this->shiftAndPromo();
        // klien mengaku potongan 7000 padahal aturan promo hanya memberi 3500: aritmetika konsisten, tetapi tidak cocok dengan promonya
        $sale = $this->promoSale($user->id, $promo->id, [
            'promo_discount' => 7000, 'total' => 3500, 'promos' => [['promoId' => $promo->id, 'name' => 'Beli 2 gratis 1', 'amount' => 7000]],
            'payments' => [['method' => 'cash', 'amount' => 3500, 'tendered' => 3500, 'change' => 0]],
        ]);
        $sale['lines'][0]['promoDiscount'] = 7000;
        $sale['lines'][0]['total'] = 3500;

        $this->push($token, $sale)->assertJsonPath('results.0.status', 'acknowledged')->assertJsonPath('results.0.flags', ['promo_mismatch']);
        $this->assertSame(['promo_mismatch'], Sale::firstOrFail()->flags);
    }

    public function test_unknown_promo_id_is_flagged_and_stored_without_a_link(): void
    {
        [$user, $token] = $this->shiftAndPromo();

        $this->push($token, $this->promoSale($user->id, 987654))->assertJsonPath('results.0.status', 'acknowledged')->assertJsonPath('results.0.flags', ['promo_mismatch']);
        $this->assertNull(Sale::firstOrFail()->promos()->first()->promo_id);
    }

    public function test_promo_outside_its_time_window_at_sale_time_is_flagged(): void
    {
        [$user, $token, $promo] = $this->shiftAndPromo();
        // penjualan 10:00 WIB; promo hanya 14:00-17:00
        $promo->update(['time_from' => '14:00', 'time_to' => '17:00']);

        $this->push($token, $this->promoSale($user->id, $promo->id))->assertJsonPath('results.0.flags', ['promo_mismatch']);
    }

    public function test_old_clients_without_promo_fields_still_sync(): void
    {
        [$user, $token] = $this->shiftAndPromo();
        $sale = $this->promoSale($user->id, 1, ['promo_discount' => 0, 'total' => 10500, 'payments' => [['method' => 'cash', 'amount' => 10500, 'tendered' => 10500, 'change' => 0]]]);
        unset($sale['promo_discount'], $sale['promos']);
        $sale['lines'][0]['total'] = 10500;
        unset($sale['lines'][0]['promoDiscount']);

        $this->push($token, $sale)->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertSame(0, Sale::firstOrFail()->promo_discount);
    }
}
