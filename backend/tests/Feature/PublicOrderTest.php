<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Unit;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

/**
 * Pesanan dari pelanggan lewat katalog publik. Harga SELALU dihitung ulang server; pesanan masuk kotak masuk Owner; tautan wa.me
 * disusun server. Permukaan tulis publik: mati bawaan, dibatasi laju, honeypot, persetujuan data pribadi.
 */
class PublicOrderTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Unit $pcs;

    private Unit $karton;

    private Item $mie;

    private Item $teh;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-09 03:00:00');
        config(['catalogue.cache_seconds' => 0]);
        $this->pcs = Unit::create(['name' => 'pcs']);
        $this->karton = Unit::create(['name' => 'karton']);
        $this->mie = $this->item('Mie Goreng', 3500, 100);
        $this->mie->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 40, 'price' => 130000]);
        $this->teh = $this->item('Teh Botol', 5000, 20);
        foreach (['catalogue_enabled' => true, 'orders_enabled' => true, 'whatsapp_number' => '628111222333', 'shop_name' => 'Toko Bu Tini'] as $k => $v) {
            Setting::updateOrCreate(['key' => $k], ['value' => $v]);
        }
    }

    private function item(string $name, int $price, int $stock, array $attrs = []): Item
    {
        $i = Item::create(['code' => 'K'.++$this->n, 'name' => $name, 'base_unit_id' => $this->pcs->id, 'price' => $price, 'cost' => 7777]);
        $i->forceFill(array_merge(['is_public' => true, 'public_id' => 'pub'.str_pad((string) $this->n, 9, '0', STR_PAD_LEFT)], $attrs))->save();
        if ($stock !== 0) {
            StockLedger::post($i->id, $stock, 'adjustment', 'seed:'.$i->id, now()->subYear());
        }

        return $i->fresh();
    }

    /** @param list<array<string, mixed>> $lines */
    private function order(array $lines, array $over = [], string $ip = '10.0.0.1'): TestResponse
    {
        $body = array_merge([
            'client_id' => 'ord-'.++$this->n, 'name' => 'Bu Sari', 'phone' => '081234567890', 'note' => '', 'consent' => true, 'website' => '', 'lines' => $lines,
        ], $over);

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/public/orders', $body);
    }

    private function line(Item $i, int $qty = 1, string $unit = 'pcs'): array
    {
        return ['public_id' => $i->public_id, 'unit' => $unit, 'qty' => $qty];
    }

    // ---- mati bawaan

    public function test_ordering_is_off_by_default_even_when_the_catalogue_is_on(): void
    {
        Setting::where('key', 'orders_enabled')->delete();

        $r = $this->order([$this->line($this->mie)])->assertNotFound();

        $this->assertSame(0, Order::count());
        $this->assertStringNotContainsString('Mie', $r->getContent());
    }

    public function test_the_owner_turns_ordering_on_and_off_and_it_needs_the_catalogue_too(): void
    {
        [, $owner] = $this->signIn(Role::Owner);
        Setting::updateOrCreate(['key' => 'orders_enabled'], ['value' => false]);

        $this->order([$this->line($this->mie)])->assertNotFound();
        $this->withToken($owner)->putJson('/api/settings', ['orders_enabled' => true])->assertOk();
        $this->order([$this->line($this->mie)])->assertCreated();
        Setting::updateOrCreate(['key' => 'catalogue_enabled'], ['value' => false]);
        $this->order([$this->line($this->mie)], [], '10.0.0.2')->assertNotFound();
    }

    // ---- membuat pesanan

    public function test_an_order_is_recorded_with_prices_recomputed_by_the_server(): void
    {
        // baris dikirim dengan harga palsu dari klien: harus diabaikan
        $tampered = [
            ['public_id' => $this->mie->public_id, 'unit' => 'pcs', 'qty' => 2, 'price' => 1, 'unit_price' => 1, 'total' => 1],
            ['public_id' => $this->mie->public_id, 'unit' => 'karton', 'qty' => 1, 'price' => 1],
            ['public_id' => $this->teh->public_id, 'unit' => 'pcs', 'qty' => 3, 'price' => 1],
        ];
        $r = $this->order($tampered, ['total' => 3])->assertCreated();

        $this->assertSame(2 * 3500 + 130000 + 3 * 5000, $r->json('total'));
        $order = Order::sole();
        $this->assertSame($r->json('code'), $order->code);
        $this->assertSame('new', $order->status);
        $this->assertSame(152000, $order->total);
        $this->assertSame('6281234567890', $order->customer_phone, 'nomor dinormalkan ke format 62...');
        $this->assertSame(3, $order->lines()->count());
        $line = $order->lines()->where('unit_name', 'karton')->sole();
        $this->assertSame([130000, 130000, 40], [$line->unit_price, $line->line_total, $line->base_qty]);
        $this->assertSame('Mie Goreng', $line->name);
    }

    public function test_a_pack_without_its_own_price_is_priced_as_factor_times_the_unit_price(): void
    {
        $this->teh->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 12, 'price' => null]);

        $r = $this->order([$this->line($this->teh, 2, 'karton')])->assertCreated();

        $this->assertSame(2 * 12 * 5000, $r->json('total'));
        $this->assertSame(60000, $r->json('lines.0.unit_price'));
        $this->assertSame(24, Order::sole()->lines()->sole()->base_qty);
    }

    public function test_the_code_is_short_readable_and_unique(): void
    {
        $codes = [];
        foreach (range(1, 4) as $i) {
            $codes[] = $this->order([$this->line($this->mie)], ['phone' => '08123456'.str_pad((string) (7000 + $i), 4, '0', STR_PAD_LEFT)], "10.0.1.$i")->assertCreated()->json('code');
        }

        foreach ($codes as $c) {
            $this->assertMatchesRegularExpression('/^PSN-261209-[A-HJ-NP-Z2-9]{4}$/', $c);
        }
        $this->assertCount(4, array_unique($codes));
    }

    public function test_duplicate_lines_are_merged_and_a_retry_with_the_same_client_id_makes_no_second_order(): void
    {
        $body = ['client_id' => 'same-1'];
        $first = $this->order([$this->line($this->mie, 2), $this->line($this->mie, 3)], $body)->assertCreated();
        $again = $this->order([$this->line($this->mie, 2), $this->line($this->mie, 3)], $body)->assertOk();

        $this->assertSame($first->json('code'), $again->json('code'));
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Order::sole()->lines()->count());
        $this->assertSame(5, Order::sole()->lines()->sole()->qty);
        $this->assertSame(5 * 3500, $first->json('total'));
    }

    public function test_placing_an_order_does_not_change_stock(): void
    {
        $this->order([$this->line($this->mie, 50)])->assertCreated();

        $this->assertSame(100, (int) $this->mie->fresh()->stock_qty, 'reservasi stok adalah tugas berikutnya (5.3)');
    }

    public function test_later_price_changes_do_not_alter_a_recorded_order(): void
    {
        $this->order([$this->line($this->mie, 2)])->assertCreated();
        $this->mie->forceFill(['price' => 9999])->save();

        $this->assertSame(7000, Order::sole()->total);
        $this->assertSame(3500, Order::sole()->lines()->sole()->unit_price);
    }

    // ---- penolakan

    public function test_only_public_active_available_items_can_be_ordered(): void
    {
        $private = $this->item('Pribadi', 1000, 5, ['is_public' => false]);
        $off = $this->item('Nonaktif', 1000, 5, ['is_active' => false]);
        $gone = $this->item('Habis', 1000, 0);
        $neg = $this->item('Minus', 1000, -2);

        foreach ([$private, $off, $gone, $neg] as $i) {
            $this->order([$this->line($i)], [], '10.0.2.'.++$this->n)->assertStatus(422);
        }
        $this->order([['public_id' => 'tidak-ada-123', 'unit' => 'pcs', 'qty' => 1]], [], '10.0.3.1')->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_an_order_with_one_bad_line_is_refused_whole_and_says_which(): void
    {
        $gone = $this->item('Habis', 1000, 0);

        $r = $this->order([$this->line($this->mie), $this->line($gone)])->assertStatus(422);

        $this->assertStringContainsString('Habis', $r->getContent());
        $this->assertSame(0, Order::count());
    }

    public function test_units_quantities_and_line_counts_are_validated(): void
    {
        $bad = [
            'unit asing' => [[$this->line($this->mie, 1, 'lusin')], []],
            'qty nol' => [[$this->line($this->mie, 0)], []],
            'qty negatif' => [[$this->line($this->mie, -1)], []],
            'qty terlalu besar' => [[$this->line($this->mie, 1000)], []],
            'qty pecahan' => [[['public_id' => $this->mie->public_id, 'unit' => 'pcs', 'qty' => 1.5]], []],
            'tanpa baris' => [[], []],
            'terlalu banyak baris' => [array_fill(0, 31, $this->line($this->mie)), []],
        ];
        foreach ($bad as $name => [$lines, $over]) {
            $this->order($lines, $over, '10.0.4.'.++$this->n)->assertStatus(422);
        }
        $this->assertSame(0, Order::count());
    }

    public function test_contact_details_and_consent_are_required_and_validated(): void
    {
        $lines = [$this->line($this->mie)];
        $cases = [
            ['consent' => false],
            ['consent' => null],
            ['name' => ''],
            ['name' => str_repeat('x', 101)],
            ['phone' => ''],
            ['phone' => '12345'],
            ['phone' => 'abc'],
            ['phone' => '15551234567'],
            ['note' => str_repeat('x', 201)],
            ['client_id' => 'pakai spasi'],
            ['client_id' => ''],
        ];
        foreach ($cases as $i => $over) {
            $this->order($lines, $over, '10.0.5.'.$i)->assertStatus(422);
        }
        $this->assertSame(0, Order::count());
    }

    public function test_the_honeypot_catches_bots(): void
    {
        $this->order([$this->line($this->mie)], ['website' => 'http://spam.example'])->assertStatus(422);

        $this->assertSame(0, Order::count());
    }

    public function test_phone_numbers_are_normalised_to_62(): void
    {
        foreach ([['081234567890', '6281234567890'], ['+62 812-3456-7891', '6281234567891'], ['8123456789', '628123456789']] as [$in, $out]) {
            $ip = '10.0.6.'.++$this->n;
            $this->order([$this->line($this->mie)], ['phone' => $in], $ip)->assertCreated();
            $this->assertSame($out, Order::latest('id')->first()->customer_phone);
        }
    }

    // ---- tautan WhatsApp

    public function test_the_whatsapp_link_carries_the_code_the_items_and_the_total(): void
    {
        $r = $this->order([$this->line($this->mie, 2), $this->line($this->teh, 1)], ['note' => 'tolong diantar sore'])->assertCreated();

        $url = $r->json('whatsapp_url');
        $this->assertStringStartsWith('https://wa.me/628111222333?text=', $url);
        $text = urldecode(substr($url, strlen('https://wa.me/628111222333?text=')));
        foreach ([$r->json('code'), 'Toko Bu Tini', 'Bu Sari', '2 x Mie Goreng', 'Rp 7.000', '1 x Teh Botol', 'Rp 12.000', 'tolong diantar sore'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
    }

    public function test_without_a_shop_number_the_order_is_still_recorded_but_has_no_link(): void
    {
        Setting::where('key', 'whatsapp_number')->delete();

        $r = $this->order([$this->line($this->mie)])->assertCreated();

        $this->assertNull($r->json('whatsapp_url'));
        $this->assertSame(1, Order::count());
    }

    public function test_the_response_has_only_what_the_customer_needs(): void
    {
        $r = $this->order([$this->line($this->mie, 1)])->assertCreated();

        $this->assertEqualsCanonicalizing(['code', 'total', 'lines', 'whatsapp_url', 'duplicate', 'fulfillment', 'pickup_date', 'pickup_slot', 'delivery_zone', 'delivery_fee', 'address'], array_keys($r->json()));
        $this->assertEqualsCanonicalizing(['name', 'unit', 'qty', 'unit_price', 'line_total'], array_keys($r->json('lines.0')));
        foreach (['7777', 'stock', 'cost', '"id"', 'Bu Sari', '6281234567890'] as $secret) {
            $this->assertStringNotContainsString($secret, $r->getContent(), "bocor: $secret");
        }
    }

    // ---- penyalahgunaan

    public function test_orders_are_rate_limited_per_address(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->order([$this->line($this->mie)], ['phone' => '0812345600'.$i], '10.0.7.7')->assertCreated();
        }
        $blocked = $this->order([$this->line($this->mie)], ['phone' => '081234560099'], '10.0.7.7');

        $blocked->assertStatus(429);
        $this->assertNotNull($blocked->headers->get('Retry-After'));
        $this->assertSame(5, Order::count());
        $this->order([$this->line($this->mie)], ['phone' => '081234560098'], '10.0.7.8')->assertCreated(); // alamat lain
    }

    public function test_one_phone_number_cannot_flood_the_inbox_from_many_addresses(): void
    {
        foreach (range(1, 3) as $i) {
            $this->order([$this->line($this->mie)], ['phone' => '081200000001'], "10.0.8.$i")->assertCreated();
        }

        $this->order([$this->line($this->mie)], ['phone' => '081200000001'], '10.0.8.9')->assertStatus(429);
        $this->assertSame(3, Order::count());
    }

    public function test_the_inbox_stops_taking_new_orders_when_too_many_are_waiting(): void
    {
        config(['catalogue.max_open_orders' => 3]);
        foreach (range(1, 3) as $i) {
            $this->order([$this->line($this->mie)], ['phone' => '0812000000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)], "10.0.9.$i")->assertCreated();
        }

        $this->order([$this->line($this->mie)], ['phone' => '081200000077'], '10.0.9.9')->assertStatus(503);
        $this->assertSame(3, Order::count());
    }

    public function test_creating_an_order_is_audited_without_personal_details(): void
    {
        $r = $this->order([$this->line($this->mie)])->assertCreated();

        $log = AuditLog::where('action', 'order.created')->sole();
        $this->assertNull($log->user_id);
        $this->assertSame($r->json('code'), $log->meta['code']);
        $this->assertStringNotContainsString('Bu Sari', json_encode($log->meta));
        $this->assertStringNotContainsString('0812345', json_encode($log->meta));
    }

    // ---- kotak masuk Owner

    public function test_the_owner_and_manager_read_the_inbox_and_nobody_else_does(): void
    {
        $code = $this->order([$this->line($this->mie, 2)], ['note' => 'sore ya'])->assertCreated()->json('code');
        $this->app['auth']->forgetGuards();
        [, $owner] = $this->signIn(Role::Owner);
        $this->app['auth']->forgetGuards();
        [, $manager] = $this->signIn(Role::Manager);
        $this->app['auth']->forgetGuards();
        [, $cashier] = $this->signIn(Role::Cashier);
        $this->app['auth']->forgetGuards();
        [, $clerk] = $this->signIn(Role::StockClerk);

        $list = $this->withToken($owner)->getJson('/api/orders')->assertOk();
        $this->assertSame($code, $list->json('data.0.code'));
        $this->assertSame(1, $list->json('summary.new'));
        $id = $list->json('data.0.id');

        $detail = $this->withToken($owner)->getJson("/api/orders/$id")->assertOk();
        $this->assertSame('Bu Sari', $detail->json('customer_name'));
        $this->assertSame('6281234567890', $detail->json('customer_phone'));
        $this->assertSame('sore ya', $detail->json('note'));
        $this->assertSame(7000, $detail->json('total'));
        $this->assertSame('2 x Mie Goreng', $detail->json('lines.0.qty').' x '.$detail->json('lines.0.name'));
        $this->assertStringStartsWith('https://wa.me/6281234567890?text=', $detail->json('customer_whatsapp_url'));

        $this->app['auth']->forgetGuards();
        $this->withToken($manager)->getJson('/api/orders')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($cashier)->getJson('/api/orders')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($clerk)->getJson("/api/orders/$id")->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->getJson('/api/orders')->assertUnauthorized();
    }

    public function test_the_inbox_lists_newest_first_and_can_be_filtered_by_status(): void
    {
        $this->order([$this->line($this->mie)], ['phone' => '081200000011'], '10.1.0.1')->assertCreated();
        $this->travelTo(now()->addMinute());
        $second = $this->order([$this->line($this->teh)], ['phone' => '081200000012'], '10.1.0.2')->assertCreated()->json('code');
        [, $owner] = $this->signIn(Role::Owner);

        $all = $this->withToken($owner)->getJson('/api/orders')->json('data');
        $this->assertSame($second, $all[0]['code']);
        $this->assertCount(2, $all);
        $this->assertCount(2, $this->withToken($owner)->getJson('/api/orders?status=new')->json('data'));
        $this->assertCount(0, $this->withToken($owner)->getJson('/api/orders?status=cancelled')->json('data'));
        $this->withToken($owner)->getJson('/api/orders?status=aneh')->assertStatus(422);
    }
}
