<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Item;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\Unit;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

/**
 * Titik pesan ulang = stok minimum + permintaan selama lead time; sasaran = stok minimum + permintaan selama (lead time + hari cadangan).
 * Permintaan = penjualan bersih 28 hari terakhir (penjualan - void - retur layak jual).
 */
class PurchaseSuggestionTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Unit $pcs;

    private Unit $karton;

    private Supplier $maju;

    private array $tokens = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-09 08:00:00');
        $this->pcs = Unit::create(['name' => 'pcs']);
        $this->karton = Unit::create(['name' => 'karton']);
        $this->maju = Supplier::create(['name' => 'PT Maju', 'phone' => '628111111111', 'lead_time_days' => 3]);
        foreach ([Role::Owner, Role::Manager, Role::StockClerk, Role::Cashier] as $role) {
            [, $this->tokens[$role->value]] = $this->signIn($role);
        }
    }

    private function as(string $role): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokens[$role]);
    }

    private function item(string $name, int $stock, int $min = 0, ?Supplier $supplier = null, int $cost = 1000): Item
    {
        $i = Item::create(['code' => 'C'.++$this->n, 'name' => $name, 'base_unit_id' => $this->pcs->id, 'price' => $cost * 2, 'cost' => $cost]);
        $i->forceFill(['min_stock' => $min, 'supplier_id' => ($supplier ?? $this->maju)->id])->save();
        $this->move($i, $stock, 'adjustment', now()->subDays(90));

        return $i->fresh();
    }

    private function move(Item $i, int $qty, string $type, $at): void
    {
        StockLedger::post($i->id, $qty, $type, "t:{$type}:{$i->id}:".++$this->n, $at);
    }

    /** Jual `$qty` pcs `$daysAgo` hari lalu. */
    private function sold(Item $i, int $qty, int $daysAgo = 1): void
    {
        $this->move($i, -$qty, 'sale', now()->subDays($daysAgo));
    }

    private function suggest(string $role = 'owner'): array
    {
        return $this->as($role)->getJson('/api/purchase-suggestions')->assertOk()->json();
    }

    private function line(array $r, Item $i): ?array
    {
        foreach ($r['suppliers'] as $s) {
            foreach ($s['items'] as $l) {
                if ($l['item_id'] === $i->id) {
                    return $l;
                }
            }
        }

        return null;
    }

    // ---- pengaturan barang

    public function test_owner_sets_minimum_stock_and_primary_supplier_and_they_reach_the_device_payload(): void
    {
        $i = Item::create(['code' => 'X', 'name' => 'X', 'base_unit_id' => $this->pcs->id, 'price' => 2000]);

        $this->as('owner')->patchJson("/api/items/{$i->id}", ['min_stock' => 12, 'supplier_id' => $this->maju->id])->assertOk()
            ->assertJsonPath('min_stock', 12)->assertJsonPath('supplier_id', $this->maju->id);

        $this->assertSame(12, $this->as('cashier')->getJson('/api/items')->json('items.0.min_stock'));
        $this->as('owner')->patchJson("/api/items/{$i->id}", ['min_stock' => -1])->assertStatus(422);
        $this->as('owner')->patchJson("/api/items/{$i->id}", ['supplier_id' => 9999])->assertStatus(422);
        $this->as('manager')->patchJson("/api/items/{$i->id}", ['min_stock' => 1])->assertForbidden();
        $this->as('owner')->patchJson("/api/items/{$i->id}", ['supplier_id' => null])->assertOk()->assertJsonPath('supplier_id', null);
    }

    // ---- rumus

    public function test_below_minimum_with_no_sales_suggests_the_shortfall_to_the_minimum(): void
    {
        $i = $this->item('Mie', stock: 3, min: 10);

        $l = $this->line($this->suggest(), $i);

        $this->assertSame(10, $l['reorder_point']);
        $this->assertSame(10, $l['target']);
        $this->assertSame(7, $l['qty']);
        $this->assertTrue($l['below_min']);
    }

    public function test_demand_over_28_days_drives_the_reorder_point_and_target(): void
    {
        $i = $this->item('Teh', stock: 61);
        $this->sold($i, 56); // 2/hari; sisa 5

        $l = $this->line($this->suggest(), $i);

        $this->assertSame(56, $l['sold_28d']);
        $this->assertSame(6, $l['reorder_point']); // ceil(56 * 3 / 28)
        $this->assertSame(20, $l['target']);       // ceil(56 * (3 + 7) / 28)
        $this->assertSame(15, $l['qty']);          // 20 - 5
        $this->assertFalse($l['below_min']);
    }

    public function test_fractional_demand_rounds_up_so_the_shop_never_orders_too_little(): void
    {
        $i = $this->item('Cabai', stock: 12);
        $this->sold($i, 10); // sisa 2; 10/28 per hari

        $l = $this->line($this->suggest(), $i);

        $this->assertSame(2, $l['reorder_point']); // ceil(10 * 3 / 28) = ceil(1,07)
        $this->assertSame(4, $l['target']);        // ceil(10 * 10 / 28) = ceil(3,57)
        $this->assertSame(2, $l['qty']);
    }

    public function test_an_item_above_its_reorder_point_is_not_listed(): void
    {
        $i = $this->item('Gula', stock: 63);
        $this->sold($i, 56); // sisa 7 > titik pesan ulang 6

        $this->assertNull($this->line($this->suggest(), $i));
    }

    public function test_exactly_at_the_reorder_point_is_listed(): void
    {
        $i = $this->item('Kopi', stock: 62);
        $this->sold($i, 56); // sisa 6 = titik pesan ulang

        $this->assertSame(14, $this->line($this->suggest(), $i)['qty']);
    }

    public function test_negative_stock_is_covered_by_the_target(): void
    {
        $i = $this->item('Susu', stock: 0);
        $this->move($i, -4, 'adjustment', now()->subDay()); // stok -4
        $this->move($i, -28, 'sale', now()->subDays(2));    // 28 terjual => 1/hari; stok -32
        $this->move($i, 28, 'adjustment', now()->subDay()); // kembali ke -4

        $this->assertSame(-4, (int) $i->fresh()->stock_qty);
        Supplier::whereKey($this->maju->id)->update(['lead_time_days' => 2]);

        $l = $this->line($this->suggest(), $i);

        $this->assertSame(9 + 4, $l['qty']); // sasaran ceil(28*(2+7)/28)=9, ditambah 4 yang kurang
    }

    public function test_only_the_last_28_days_count(): void
    {
        $i = $this->item('Roti', stock: 100);
        $this->sold($i, 50, daysAgo: 29); // di luar jendela
        $this->sold($i, 10, daysAgo: 27); // di dalam

        $this->assertNull($this->line($this->suggest(), $i), 'stok 40 jauh di atas titik pesan ulang');
        $this->move($i, -39, 'adjustment', now()); // stok 1 <= titik pesan ulang 2

        $this->assertSame(10, $this->line($this->suggest(), $i)['sold_28d']);
    }

    public function test_voids_and_resellable_returns_reduce_demand_but_damaged_returns_do_not(): void
    {
        $i = $this->item('Minyak', stock: 100);
        $this->sold($i, 40);
        $this->move($i, 10, 'sale_void', now()->subDay());   // 10 batal
        $this->move($i, 5, 'return_in', now()->subDay());    // 5 diretur layak jual
        $this->move($i, 3, 'return_in', now()->subDay());    // 3 diretur rusak:
        $this->move($i, -3, 'damaged_out', now()->subDay()); // masuk lalu keluar, permintaan tidak berkurang
        $this->move($i, -80, 'adjustment', now());           // stok jadi cukup rendah untuk terdaftar

        $this->assertSame(40 - 10 - 5, $this->line($this->suggest(), $i)['sold_28d']);
    }

    public function test_the_cover_days_setting_changes_the_target(): void
    {
        $i = $this->item('Beras', stock: 61);
        $this->sold($i, 56);
        Setting::updateOrCreate(['key' => 'purchase_cover_days'], ['value' => 14]);

        $this->assertSame(34 - 5, // ceil(56 * (3 + 14) / 28) = 34; stok 5
            $this->line($this->suggest(), $i)['qty']);
    }

    // ---- pengelompokan dan satuan

    public function test_suggestions_are_grouped_per_supplier_with_a_group_for_items_without_one(): void
    {
        $other = Supplier::create(['name' => 'CV Berkah', 'lead_time_days' => 5]);
        $a = $this->item('A', stock: 1, min: 5);
        $b = $this->item('B', stock: 1, min: 5, supplier: $other);
        $c = $this->item('C', stock: 1, min: 5);
        $c->forceFill(['supplier_id' => null])->save();
        $off = $this->item('Off', stock: 0, min: 5);
        $off->forceFill(['is_active' => false])->save();

        $r = $this->suggest();

        $names = array_map(fn ($s) => $s['name'] ?? null, $r['suppliers']);
        $this->assertSame(['CV Berkah', 'PT Maju', null], $names); // urut nama, tanpa pemasok di akhir
        $this->assertSame([$b->id], array_column($r['suppliers'][0]['items'], 'item_id'));
        $this->assertSame([$a->id], array_column($r['suppliers'][1]['items'], 'item_id'));
        $this->assertSame([$c->id], array_column($r['suppliers'][2]['items'], 'item_id'));
        $this->assertSame(5, $r['suppliers'][0]['lead_time_days']);
        $this->assertNull($this->line($r, $off));
    }

    public function test_the_lead_time_of_the_items_own_supplier_is_used(): void
    {
        $slow = Supplier::create(['name' => 'Jauh', 'lead_time_days' => 14]);
        $fast = $this->item('F', stock: 100);
        $far = $this->item('G', stock: 100, supplier: $slow);
        foreach ([$fast, $far] as $i) {
            $this->sold($i, 56);
            $this->move($i, -37, 'adjustment', now()); // sisa 7
        }

        $r = $this->suggest();

        $this->assertNull($this->line($r, $fast));       // 7 > titik 6 (lead 3)
        $this->assertNotNull($this->line($r, $far));     // 7 <= titik 28 (lead 14)
    }

    public function test_quantity_is_also_given_in_whole_packs_of_the_largest_conversion(): void
    {
        $i = $this->item('Mie', stock: 0, min: 15);
        $i->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 40, 'price' => 70000]);
        $small = Unit::create(['name' => 'pak']);
        $i->conversions()->create(['unit_id' => $small->id, 'factor' => 5, 'price' => 9000]);

        $pack = $this->line($this->suggest(), $i)['pack'];
        $this->assertSame(['unit_id' => $this->karton->id, 'name' => 'karton', 'factor' => 40, 'packs' => 1], $pack);

        $this->move($i, -26, 'adjustment', now()); // butuh 41
        $this->assertSame(2, $this->line($this->suggest(), $i)['pack']['packs']);

        $plain = $this->item('Polos', stock: 0, min: 4);
        $this->assertNull($this->line($this->suggest(), $plain)['pack']);
    }

    // ---- biaya dan hak akses

    public function test_costs_are_shown_to_owner_and_manager_but_not_to_stock_clerks(): void
    {
        $i = $this->item('Mie', stock: 3, min: 10, cost: 2800);

        $owner = $this->suggest('owner');
        $this->assertSame(7 * 2800, $this->line($owner, $i)['est_cost']);
        $this->assertSame(7 * 2800, $owner['suppliers'][0]['total_cost']);
        $this->assertSame(7 * 2800, $this->line($this->suggest('manager'), $i)['est_cost']);

        $clerk = $this->as('stock_clerk')->getJson('/api/purchase-suggestions')->assertOk();
        $this->assertStringNotContainsString('est_cost', $clerk->getContent());
        $this->assertStringNotContainsString('total_cost', $clerk->getContent());
        $this->assertStringNotContainsString('2800', $clerk->getContent());
        $this->assertSame(7, $this->line($clerk->json(), $i)['qty']);

        $this->as('cashier')->getJson('/api/purchase-suggestions')->assertForbidden();
    }

    public function test_an_empty_shop_returns_an_empty_list(): void
    {
        $r = $this->suggest();

        $this->assertSame([], $r['suppliers']);
        $this->assertSame(28, $r['window_days']);
        $this->assertSame(7, $r['cover_days']);
    }
}
