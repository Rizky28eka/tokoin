<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class ItemTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private function payload(array $override = []): array
    {
        $pcs = Unit::firstOrCreate(['name' => 'pcs']);
        $karton = Unit::firstOrCreate(['name' => 'karton']);

        return array_merge([
            'code' => 'MIE-01', 'name' => 'Mie Instan Goreng', 'base_unit_id' => $pcs->id,
            'price' => 3500, 'cost' => 2800,
            'barcodes' => [['barcode' => '8998866200318'], ['barcode' => '18998866200315', 'unit_id' => $karton->id]],
            'conversions' => [['unit_id' => $karton->id, 'factor' => 40, 'price' => 130000]],
            'price_tiers' => [['min_qty' => 10, 'price' => 3300]],
        ], $override);
    }

    public function test_owner_creates_an_item_with_barcodes_conversions_and_tiers(): void
    {
        [, $token] = $this->signIn(Role::Owner);

        $res = $this->withToken($token)->postJson('/api/items', $this->payload())->assertCreated();

        $res->assertJsonCount(2, 'barcodes')->assertJsonPath('conversions.0.factor', 40)->assertJsonPath('price_tiers.0.price', 3300);
        $this->assertDatabaseHas('item_barcodes', ['barcode' => '8998866200318']);
    }

    public function test_money_must_be_whole_rupiah(): void
    {
        [, $token] = $this->signIn(Role::Owner);

        $this->withToken($token)->postJson('/api/items', $this->payload(['price' => 3500.5]))->assertStatus(422)->assertJsonValidationErrors('price');
        $this->withToken($token)->postJson('/api/items', $this->payload(['price' => -1]))->assertStatus(422);
        $this->withToken($token)->postJson('/api/items', $this->payload(['price' => '3.500']))->assertStatus(422);
    }

    public function test_barcode_is_unique_across_items_and_within_the_payload(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        $this->withToken($token)->postJson('/api/items', $this->payload())->assertCreated();

        $this->withToken($token)->postJson('/api/items', $this->payload(['code' => 'X', 'name' => 'Lain']))
            ->assertStatus(422)->assertJsonValidationErrors('barcodes.0.barcode');

        $this->withToken($token)->postJson('/api/items', $this->payload([
            'code' => 'Y', 'name' => 'Ganda', 'barcodes' => [['barcode' => '111'], ['barcode' => '111']],
        ]))->assertStatus(422);
    }

    public function test_conversion_cannot_use_the_base_unit(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        $pcs = Unit::firstOrCreate(['name' => 'pcs']);

        $this->withToken($token)->postJson('/api/items', $this->payload([
            'conversions' => [['unit_id' => $pcs->id, 'factor' => 12]],
        ]))->assertStatus(422);
        $this->assertSame(0, Item::count());
    }

    public function test_cashier_never_sees_purchase_cost_but_manager_does(): void
    {
        [, $ownerToken] = $this->signIn(Role::Owner);
        $this->withToken($ownerToken)->postJson('/api/items', $this->payload())->assertCreated();
        $this->app['auth']->forgetGuards();

        [, $cashierToken] = $this->signIn(Role::Cashier);
        $list = $this->withToken($cashierToken)->getJson('/api/items')->assertOk();
        $this->assertArrayNotHasKey('cost', $list->json('items.0'));
        $this->assertStringNotContainsString('2800', $list->getContent());
        $this->assertArrayNotHasKey('cost', $this->withToken($cashierToken)->getJson('/api/items/1')->json());
        $this->app['auth']->forgetGuards();

        [, $managerToken] = $this->signIn(Role::Manager);
        $this->assertSame(2800, $this->withToken($managerToken)->getJson('/api/items')->json('items.0.cost'));
    }

    public function test_only_owner_writes_items_and_lookups(): void
    {
        foreach ([Role::Manager, Role::Cashier, Role::StockClerk] as $role) {
            [, $token] = $this->signIn($role, $role->value);
            $this->withToken($token)->postJson('/api/items', $this->payload())->assertForbidden();
            $this->withToken($token)->postJson('/api/categories', ['name' => 'Minuman'])->assertForbidden();
            $this->app['auth']->forgetGuards();
        }
    }

    public function test_price_change_is_audited_with_before_and_after(): void
    {
        [$owner, $token] = $this->signIn(Role::Owner);
        $id = $this->withToken($token)->postJson('/api/items', $this->payload())->json('id');

        $this->withToken($token)->patchJson("/api/items/{$id}", ['price' => 3700])->assertOk()->assertJsonPath('price', 3700);

        $log = AuditLog::where('action', 'item.price_changed')->firstOrFail();
        $this->assertSame($owner->id, $log->user_id);
        $this->assertSame(3500, $log->meta['before']['price']);
        $this->assertSame(3700, $log->meta['after']['price']);
    }

    public function test_update_replaces_children_only_when_sent(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        $id = $this->withToken($token)->postJson('/api/items', $this->payload())->json('id');

        $this->withToken($token)->patchJson("/api/items/{$id}", ['name' => 'Mie Goreng'])->assertOk()->assertJsonCount(2, 'barcodes');
        $this->withToken($token)->patchJson("/api/items/{$id}", ['barcodes' => [['barcode' => '999']]])->assertOk()->assertJsonCount(1, 'barcodes');
    }

    public function test_updated_since_returns_only_changed_items_for_sync(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        $this->travelTo(now()->subDays(2));
        $this->withToken($token)->postJson('/api/items', $this->payload())->assertCreated();
        $this->travelBack();
        $this->withToken($token)->postJson('/api/items', $this->payload([
            'code' => 'TEH-1', 'name' => 'Teh Botol', 'barcodes' => [['barcode' => '8991']], 'conversions' => [], 'price_tiers' => [],
        ]))->assertCreated();

        $res = $this->withToken($token)->getJson('/api/items?updated_since='.urlencode(now()->subDay()->toIso8601String()))->assertOk();

        $this->assertSame(['Teh Botol'], collect($res->json('items'))->pluck('name')->all());
        $this->assertNotEmpty($res->json('server_time'));
    }

    /** Regresi: kursor ISO dibandingkan sebagai teks dengan kolom waktu, sehingga perubahan di hari yang SAMA tak pernah ditemukan. */
    public function test_updated_since_finds_changes_made_earlier_the_same_day_and_skips_older_ones(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        $this->travelTo(now()->startOfDay()->addHours(8));
        $oldId = $this->withToken($token)->postJson('/api/items', $this->payload(['code' => 'LAMA', 'name' => 'Barang Lama', 'barcodes' => [['barcode' => '111']], 'conversions' => [], 'price_tiers' => []]))->json('id');

        $this->travelTo(now()->startOfDay()->addHours(10));
        $cursor = now()->toIso8601String(); // perangkat terakhir sinkron jam 10:00
        $this->travelTo(now()->startOfDay()->addHours(11));
        $newId = $this->withToken($token)->postJson('/api/items', $this->payload(['code' => 'BARU', 'name' => 'Barang Baru', 'barcodes' => [['barcode' => '222']], 'conversions' => [], 'price_tiers' => []]))->json('id');
        $this->withToken($token)->patchJson("/api/items/{$oldId}", ['price' => 9900])->assertOk();

        $ids = collect($this->withToken($token)->getJson('/api/items?updated_since='.urlencode($cursor))->assertOk()->json('items'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$oldId, $newId], $ids); // keduanya berubah setelah jam 10:00 pada hari yang sama
        $before = collect($this->withToken($token)->getJson('/api/items?updated_since='.urlencode(now()->addMinute()->toIso8601String()))->json('items'));
        $this->assertCount(0, $before);
        $this->travelBack();
    }

    public function test_updated_since_understands_timezone_offsets(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        $this->travelTo(now()->startOfDay()->addHours(12)); // 12:00 UTC
        $id = $this->withToken($token)->postJson('/api/items', $this->payload())->json('id');

        // 18:00+07:00 = 11:00 UTC: sebelum barang dibuat -> ditemukan; 20:00+07:00 = 13:00 UTC: sesudah -> tidak
        $this->assertSame([$id], collect($this->withToken($token)->getJson('/api/items?updated_since='.urlencode(now()->startOfDay()->addHours(18)->format('Y-m-d\TH:i:s').'+07:00'))->json('items'))->pluck('id')->all());
        $this->assertCount(0, $this->withToken($token)->getJson('/api/items?updated_since='.urlencode(now()->startOfDay()->addHours(20)->format('Y-m-d\TH:i:s').'+07:00'))->json('items'));
        $this->travelBack();
    }
}
