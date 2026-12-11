<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Setting;
use App\Models\Unit;
use App\Support\BatchLedger;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

/**
 * Katalog publik: tanpa login, hanya baca, dan hanya kolom yang sengaja didaftarkan. Tidak pernah memuat biaya, jumlah stok,
 * id internal, data pelanggan, atau pengaturan lain. Mati secara bawaan; Owner menyalakan dan memilih barangnya.
 */
class PublicCatalogueTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Unit $pcs;

    private Unit $karton;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-09 03:00:00');
        config(['catalogue.cache_seconds' => 0]);
        $this->pcs = Unit::create(['name' => 'pcs']);
        $this->karton = Unit::create(['name' => 'karton']);
        $this->enable();
    }

    private function enable(bool $on = true): void
    {
        Setting::updateOrCreate(['key' => 'catalogue_enabled'], ['value' => $on]);
    }

    private function item(string $name, array $attrs = [], int $stock = 10, ?Category $cat = null): Item
    {
        $i = Item::create(['code' => 'K'.++$this->n, 'name' => $name, 'base_unit_id' => $this->pcs->id, 'category_id' => $cat?->id, 'price' => 3500, 'cost' => 7777]);
        $i->forceFill(array_merge(['is_public' => true, 'public_id' => 'pub'.str_pad((string) $this->n, 9, '0', STR_PAD_LEFT)], $attrs))->save();
        if ($stock !== 0) {
            StockLedger::post($i->id, $stock, 'adjustment', 'seed:'.$i->id, now()->subYear());
        }

        return $i->fresh();
    }

    private function catalogue(string $query = '', string $ip = '10.0.0.1'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->getJson('/api/public/catalogue'.$query);
    }

    private function names(TestResponse $r): array
    {
        return array_column($r->json('items'), 'name');
    }

    // ---- mati secara bawaan

    public function test_the_catalogue_is_off_by_default_and_reveals_nothing_when_off(): void
    {
        Setting::where('key', 'catalogue_enabled')->delete();
        $this->item('Mie');

        $r = $this->catalogue()->assertNotFound();

        $this->assertStringNotContainsString('Mie', $r->getContent());
        $this->assertStringNotContainsString('shop', $r->getContent());
    }

    public function test_the_owner_turns_it_on_and_off_from_settings(): void
    {
        $this->enable(false);
        [, $owner] = $this->signIn(Role::Owner);
        $this->item('Mie');

        $this->catalogue()->assertNotFound();
        $this->withToken($owner)->putJson('/api/settings', ['catalogue_enabled' => true])->assertOk();
        $this->catalogue()->assertOk();
        $this->withToken($owner)->putJson('/api/settings', ['catalogue_enabled' => false])->assertOk();
        $this->catalogue()->assertNotFound();
    }

    // ---- siapa yang tampil

    public function test_only_items_the_owner_made_public_and_active_are_listed(): void
    {
        $this->item('Mie Publik');
        $this->item('Mie Pribadi', ['is_public' => false]);
        $this->item('Mie Nonaktif', ['is_active' => false]);

        $r = $this->catalogue()->assertOk();

        $this->assertSame(['Mie Publik'], $this->names($r));
        $this->assertSame(1, $r->json('total'));
        $this->assertSame([], $this->names($this->catalogue('?q=Pribadi')), 'pencarian tidak menemukan barang non-publik');
        $this->assertSame([], $this->names($this->catalogue('?q=Nonaktif')));
    }

    // ---- apa yang tidak boleh bocor

    public function test_the_payload_has_exactly_the_whitelisted_fields_and_leaks_no_internal_data(): void
    {
        $cat = Category::create(['name' => 'Makanan']);
        $mie = $this->item('Mie Goreng', ['description' => 'Mie instan goreng', 'photo_url' => 'https://example.com/mie.jpg'], 4242, $cat);
        $mie->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 40, 'price' => 130000]);
        Customer::create(['name' => 'Pelanggan Rahasia', 'phone' => '628999888777']);
        Setting::updateOrCreate(['key' => 'whatsapp_number'], ['value' => '628123456789']);
        Setting::updateOrCreate(['key' => 'qris_image_url'], ['value' => 'https://example.com/qris-rahasia.png']);
        Setting::updateOrCreate(['key' => 'discount_limit_percent'], ['value' => ['cashier' => 7, 'manager' => 19]]);

        $r = $this->catalogue()->assertOk();
        $body = $r->getContent();

        $this->assertEqualsCanonicalizing(['shop', 'categories', 'items', 'page', 'per_page', 'total', 'last_page'], array_keys($r->json()));
        $this->assertEqualsCanonicalizing(['name', 'logo_url', 'primary_color', 'whatsapp_number', 'orders_open', 'pickup_slots', 'zones'], array_keys($r->json('shop')));
        $this->assertEqualsCanonicalizing(
            ['public_id', 'name', 'category', 'price', 'unit', 'packs', 'available', 'description', 'photo_url'],
            array_keys($r->json('items.0')),
        );
        $this->assertEqualsCanonicalizing(['unit', 'factor', 'price'], array_keys($r->json('items.0.packs.0')));

        foreach (['7777', '4242', 'Rahasia', '628999888777', 'qris-rahasia', 'stock_qty', 'cost', 'code', 'K1', 'discount_limit'] as $secret) {
            $this->assertStringNotContainsString($secret, $body, "bocor: $secret");
        }
        $this->assertSame('628123456789', $r->json('shop.whatsapp_number'));
        $this->assertFalse($r->json('shop.orders_open'), 'pemesanan mati bawaan');
    }

    public function test_the_page_is_told_whether_ordering_is_open(): void
    {
        $this->item('Mie');
        $this->assertFalse($this->catalogue()->json('shop.orders_open'));

        Setting::updateOrCreate(['key' => 'orders_enabled'], ['value' => true]);

        $this->assertTrue($this->catalogue()->json('shop.orders_open'));
    }

    public function test_availability_is_a_yes_or_no_and_never_a_number(): void
    {
        $ok = $this->item('Ada', [], 5);
        $this->item('Habis', [], 0);
        $this->item('Minus', [], -3);

        $items = collect($this->catalogue()->json('items'))->keyBy('name');

        $this->assertTrue($items['Ada']['available']);
        $this->assertFalse($items['Habis']['available']);
        $this->assertFalse($items['Minus']['available']);
        $this->assertIsBool($items['Ada']['available']);
        $this->assertSame($ok->public_id, $items['Ada']['public_id']);
    }

    public function test_expiring_items_count_as_available_only_while_a_sellable_batch_exists(): void
    {
        $fresh = $this->item('Susu Segar', ['tracks_expiry' => true], 10);
        $old = $this->item('Susu Basi', ['tracks_expiry' => true], 10);
        $unbatched = $this->item('Susu Tanpa Batch', ['tracks_expiry' => true], 10);
        BatchLedger::receive($fresh->id, 'A', '2027-02-01', 10, 'seed:f', now());
        BatchLedger::receive($old->id, 'B', '2026-12-01', 10, 'seed:o', now());

        $items = collect($this->catalogue()->json('items'))->keyBy('name');

        $this->assertTrue($items['Susu Segar']['available']);
        $this->assertFalse($items['Susu Basi']['available'], 'semua batch tercatat sudah kedaluwarsa');
        $this->assertTrue($items['Susu Tanpa Batch']['available'], 'belum ada batch tercatat: tidak diblokir');
    }

    public function test_prices_and_pack_sizes_are_shown_without_customer_group_prices(): void
    {
        $mie = $this->item('Mie');
        $mie->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 40, 'price' => 130000]);
        $other = $this->item('Teh');
        $other->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 12, 'price' => null]); // tanpa harga sendiri
        $mie->priceTiers()->create(['unit_id' => null, 'customer_group_id' => null, 'min_qty' => 10, 'price' => 2987]);

        $items = collect($this->catalogue()->json('items'))->keyBy('name');

        $this->assertSame(3500, $items['Mie']['price']);
        $this->assertSame('pcs', $items['Mie']['unit']);
        $this->assertSame([['unit' => 'karton', 'factor' => 40, 'price' => 130000]], $items['Mie']['packs']);
        $this->assertSame(12 * 3500, $items['Teh']['packs'][0]['price'], 'tanpa harga sendiri: faktor x harga satuan');
        $this->assertStringNotContainsString('2987', json_encode($items['Mie']), 'harga bertingkat tidak dibuka ke publik');
    }

    // ---- pencarian, kategori, halaman

    public function test_search_is_case_insensitive_and_wildcards_are_escaped(): void
    {
        $this->item('Mie Goreng');
        $this->item('Teh Botol');
        $this->item('Diskon 50% Sabun');

        $this->assertSame(['Mie Goreng'], $this->names($this->catalogue('?q=mIE')));
        $this->assertSame(['Diskon 50% Sabun'], $this->names($this->catalogue('?q='.urlencode('%'))), '% dicari apa adanya, bukan "semua"');
        $this->assertSame([], $this->names($this->catalogue('?q='.urlencode('_'))));
        $this->assertSame(3, $this->catalogue('?q=')->json('total'));
    }

    public function test_categories_list_only_those_with_public_items_and_filter_works(): void
    {
        $food = Category::create(['name' => 'Makanan']);
        $drink = Category::create(['name' => 'Minuman']);
        $empty = Category::create(['name' => 'Kosong']);
        $hidden = Category::create(['name' => 'Rahasia']);
        $this->item('Mie', [], 5, $food);
        $this->item('Teh', [], 5, $drink);
        $this->item('Obat', ['is_public' => false], 5, $hidden);

        $r = $this->catalogue()->assertOk();

        $this->assertSame(['Makanan', 'Minuman'], array_column($r->json('categories'), 'name'));
        $this->assertSame(['Mie'], $this->names($this->catalogue('?category='.$food->id)));
        $this->assertSame([], $this->names($this->catalogue('?category='.$empty->id)));
        $this->assertStringNotContainsString('Rahasia', $r->getContent());
    }

    public function test_results_are_sorted_by_name_and_paginated_within_limits(): void
    {
        foreach (range(1, 30) as $i) {
            $this->item(sprintf('Barang %02d', $i));
        }

        $page1 = $this->catalogue()->json();
        $page2 = $this->catalogue('?page=2')->json();

        $this->assertSame(24, count($page1['items']));
        $this->assertSame('Barang 01', $page1['items'][0]['name']);
        $this->assertSame(6, count($page2['items']));
        $this->assertSame(['page' => 1, 'per_page' => 24, 'total' => 30, 'last_page' => 2], array_intersect_key($page1, array_flip(['page', 'per_page', 'total', 'last_page'])));
        $this->assertSame(5, count($this->catalogue('?per_page=5')->json('items')));
        $this->catalogue('?per_page=49')->assertStatus(422);
        $this->catalogue('?per_page=0')->assertStatus(422);
        $this->catalogue('?page=0')->assertStatus(422);
        $this->catalogue('?q='.str_repeat('x', 51))->assertStatus(422);
        $this->catalogue('?category=abc')->assertStatus(422);
    }

    public function test_the_page_costs_a_bounded_number_of_queries(): void
    {
        $cat = Category::create(['name' => 'Makanan']);
        foreach (range(1, 24) as $i) {
            $m = $this->item("Barang $i", [], 5, $cat);
            $m->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 10, 'price' => 30000]);
        }

        DB::enableQueryLog();
        $this->catalogue()->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(12, $queries, "terlalu banyak kueri ($queries): ada N+1");
    }

    // ---- akses dan batas

    public function test_no_login_is_needed_and_credentials_do_not_change_the_answer(): void
    {
        $this->item('Mie');
        [, $owner] = $this->signIn(Role::Owner);

        $anon = $this->catalogue()->assertOk()->json();
        $this->app['auth']->forgetGuards();
        $withToken = $this->withToken($owner)->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->getJson('/api/public/catalogue')->assertOk()->json();

        $this->assertSame($anon, $withToken, 'pemilik yang masuk pun melihat jawaban publik yang sama (tanpa stok atau biaya)');
    }

    public function test_only_reading_is_allowed_and_the_answer_is_cacheable_for_a_short_time(): void
    {
        $this->item('Mie');

        $this->postJson('/api/public/catalogue', [])->assertStatus(405);
        $this->putJson('/api/public/catalogue', [])->assertStatus(405);
        $r = $this->catalogue()->assertOk();
        $this->assertStringContainsString('public', $r->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=30', $r->headers->get('Cache-Control'));
    }

    public function test_requests_are_rate_limited_per_address(): void
    {
        $this->item('Mie');

        for ($i = 0; $i < 60; $i++) {
            $this->catalogue('', '10.0.0.7')->assertOk();
        }
        $blocked = $this->catalogue('', '10.0.0.7');
        $blocked->assertStatus(429);
        $this->assertNotNull($blocked->headers->get('Retry-After'));
        $this->assertStringNotContainsString('Mie', $blocked->getContent());

        $this->catalogue('', '10.0.0.8')->assertOk(); // alamat lain tidak terpengaruh
    }

    public function test_the_response_is_cached_briefly_to_protect_the_database(): void
    {
        config(['catalogue.cache_seconds' => 30]);
        Cache::flush();
        $mie = $this->item('Mie', [], 5);

        $this->assertTrue($this->catalogue()->json('items.0.available'));
        StockLedger::post($mie->id, -5, 'sale', 'sale_line:1', now()); // stok habis
        $this->assertTrue($this->catalogue()->json('items.0.available'), 'masih dari cache');

        Cache::flush();
        $this->assertFalse($this->catalogue()->json('items.0.available'));
        $this->assertNotSame($this->catalogue('?q=zzz')->json('total'), $this->catalogue()->json('total'), 'kunci cache berbeda per parameter');
    }

    // ---- pengaturan barang oleh Owner

    public function test_the_owner_publishes_items_with_a_description_and_photo_and_it_is_validated(): void
    {
        [, $owner] = $this->signIn(Role::Owner);
        $i = Item::create(['code' => 'P', 'name' => 'Pulpen', 'base_unit_id' => $this->pcs->id, 'price' => 2000]);
        $patch = fn (array $d) => $this->withToken($owner)->patchJson("/api/items/{$i->id}", $d);

        $patch(['is_public' => true, 'description' => 'Pulpen biru', 'photo_url' => 'https://example.com/p.jpg'])->assertOk()->assertJsonPath('is_public', true);
        $this->assertSame(['Pulpen'], $this->names($this->catalogue()));

        $patch(['photo_url' => 'http://example.com/p.jpg'])->assertStatus(422);
        $patch(['photo_url' => 'javascript:alert(1)'])->assertStatus(422);
        $patch(['photo_url' => 'bukan url'])->assertStatus(422);
        $patch(['description' => str_repeat('x', 301)])->assertStatus(422);
        $patch(['photo_url' => null, 'description' => null])->assertOk();
        $patch(['is_public' => false])->assertOk();
        $this->assertSame([], $this->names($this->catalogue()));
    }

    public function test_the_public_id_is_random_stable_and_never_the_internal_id(): void
    {
        [, $owner] = $this->signIn(Role::Owner);
        $i = Item::create(['code' => 'P', 'name' => 'Pulpen', 'base_unit_id' => $this->pcs->id, 'price' => 2000]);
        $this->assertNull($i->public_id);

        $this->withToken($owner)->patchJson("/api/items/{$i->id}", ['is_public' => true])->assertOk();
        $first = $i->fresh()->public_id;
        $this->withToken($owner)->patchJson("/api/items/{$i->id}", ['is_public' => false])->assertOk();
        $this->withToken($owner)->patchJson("/api/items/{$i->id}", ['is_public' => true])->assertOk();

        $this->assertMatchesRegularExpression('/^[a-z0-9]{12}$/', $first);
        $this->assertSame($first, $i->fresh()->public_id, 'tautan lama tidak berubah saat dipublikasikan ulang');
        $this->assertNotSame((string) $i->id, $first);
    }

    public function test_only_the_owner_changes_what_is_public(): void
    {
        $i = Item::create(['code' => 'P', 'name' => 'Pulpen', 'base_unit_id' => $this->pcs->id, 'price' => 2000]);
        foreach ([Role::Manager, Role::Cashier, Role::StockClerk] as $role) {
            [, $token] = $this->signIn($role, $role->value);
            $this->withToken($token)->patchJson("/api/items/{$i->id}", ['is_public' => true])->assertForbidden();
            $this->app['auth']->forgetGuards();
        }
        $this->assertFalse($i->fresh()->is_public);
    }
}
