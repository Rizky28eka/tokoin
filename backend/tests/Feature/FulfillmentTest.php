<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\DeliveryZone;
use App\Models\Item;
use App\Models\Order;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Unit;
use App\Support\Orders;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

/** Jam ambil, zona antar beserta ongkos, dan pesanan yang menjadi penjualan (5.4). Sekarang di tes: Rabu 2026-12-09 10:00 WIB. */
class FulfillmentTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Item $mie;

    private int $n = 0;

    private array $tokens = [];

    private int $cashierId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-09 03:00:00');
        config(['catalogue.cache_seconds' => 0]);
        $pcs = Unit::create(['name' => 'pcs']);
        $this->mie = Item::create(['code' => 'M', 'name' => 'Mie Goreng', 'base_unit_id' => $pcs->id, 'price' => 3500, 'cost' => 2800]);
        $this->mie->forceFill(['is_public' => true, 'public_id' => 'pubmie00001'])->save();
        StockLedger::post($this->mie->id, 100, 'adjustment', 'seed', now()->subYear());
        foreach (['catalogue_enabled' => true, 'orders_enabled' => true, 'whatsapp_number' => '628111222333', 'shop_name' => 'Toko Bu Tini'] as $k => $v) {
            Setting::updateOrCreate(['key' => $k], ['value' => $v]);
        }
        foreach ([Role::Owner, Role::Cashier] as $role) {
            [$u, $this->tokens[$role->value]] = $this->signIn($role);
            if ($role === Role::Cashier) {
                $this->cashierId = $u->id;
            }
        }
    }

    private function as(string $role): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokens[$role]);
    }

    private function order(array $over = []): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '10.0.'.random_int(0, 250).'.'.random_int(1, 250)])->postJson('/api/public/orders', array_merge([
            'client_id' => 'ord-'.++$this->n, 'name' => 'Bu Sari', 'phone' => '081234567890', 'consent' => true, 'website' => '',
            'lines' => [['public_id' => 'pubmie00001', 'unit' => 'pcs', 'qty' => 2]],
        ], $over));
    }

    private function slots(array $slots): void
    {
        $this->as('owner')->putJson('/api/settings', ['pickup_slots' => $slots])->assertOk();
    }

    private function zone(string $name = 'Perumahan Melati', int $fee = 5000, bool $active = true): DeliveryZone
    {
        return DeliveryZone::create(['name' => $name, 'fee' => $fee, 'is_active' => $active]);
    }

    // ---------- pengaturan ----------

    public function test_owner_manages_zones_and_slots_and_the_catalogue_shows_only_active_ones(): void
    {
        $this->as('owner')->postJson('/api/delivery-zones', ['name' => 'Melati', 'fee' => 5000])->assertCreated()->assertJsonPath('fee', 5000);
        $this->as('owner')->postJson('/api/delivery-zones', ['name' => 'Mawar', 'fee' => 8000, 'is_active' => false])->assertCreated();
        $this->as('owner')->postJson('/api/delivery-zones', ['name' => 'Melati', 'fee' => 1])->assertStatus(422);
        $this->as('owner')->postJson('/api/delivery-zones', ['name' => 'X', 'fee' => -1])->assertStatus(422);
        $id = DeliveryZone::where('name', 'Melati')->value('id');
        $this->as('owner')->patchJson("/api/delivery-zones/{$id}", ['fee' => 6000])->assertOk()->assertJsonPath('fee', 6000);
        $this->as('cashier')->postJson('/api/delivery-zones', ['name' => 'Z', 'fee' => 1])->assertForbidden();
        $this->slots(['08:00-10:00', '14:00-16:00']);

        $shop = $this->getJson('/api/public/catalogue')->assertOk()->json('shop');

        $this->assertSame(['08:00-10:00', '14:00-16:00'], $shop['pickup_slots']);
        $this->assertSame([['id' => $id, 'name' => 'Melati', 'fee' => 6000]], $shop['zones']);
    }

    public function test_bad_slots_are_rejected_by_settings(): void
    {
        foreach ([['8-10'], ['25:00-26:00'], ['08:00-10:00', '08:00-10:00'], ['bukan jam'], array_fill(0, 13, '08:00-09:00')] as $bad) {
            $this->as('owner')->putJson('/api/settings', ['pickup_slots' => $bad])->assertStatus(422);
        }
    }

    // ---------- jam ambil ----------

    public function test_a_pickup_order_stores_the_slot_and_the_message_names_it(): void
    {
        $this->slots(['14:00-16:00']);

        $r = $this->order(['fulfillment' => 'pickup', 'pickup_date' => '2026-12-09', 'pickup_slot' => '14:00-16:00'])->assertCreated();

        $this->assertSame('pickup', $r->json('fulfillment'));
        $this->assertSame('14:00-16:00', $r->json('pickup_slot'));
        $order = Order::firstOrFail();
        $this->assertSame('2026-12-09', $order->pickup_date->format('Y-m-d'));
        $this->assertSame(7000, $order->total);
        $this->assertStringContainsString('Diambil 2026-12-09 pukul 14:00 sampai 16:00', urldecode($r->json('whatsapp_url')));
    }

    public function test_pickup_slot_rules(): void
    {
        $this->slots(['08:00-09:00', '14:00-16:00']);

        $cases = [
            'tanpa jam' => [['pickup_date' => '2026-12-09'], 'Pilih tanggal dan jam ambil'],
            'jam tidak dibuka toko' => [['pickup_date' => '2026-12-09', 'pickup_slot' => '20:00-22:00'], 'Pilih tanggal dan jam ambil'],
            'jam hari ini yang sudah lewat' => [['pickup_date' => '2026-12-09', 'pickup_slot' => '08:00-09:00'], 'sudah lewat'],
            'tanggal kemarin' => [['pickup_date' => '2026-12-08', 'pickup_slot' => '14:00-16:00'], 'hari ini sampai 7 hari'],
            'terlalu jauh' => [['pickup_date' => '2026-12-17', 'pickup_slot' => '14:00-16:00'], 'hari ini sampai 7 hari'],
        ];
        foreach ($cases as $why => [$over, $msg]) {
            $this->order($over)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, $msg) || $this->fail("{$why}: {$m}"));
        }
        $this->assertSame(0, Order::count());

        // jam pagi sudah lewat hari ini tetapi besok sah; hari ke-7 sah
        $this->order(['pickup_date' => '2026-12-10', 'pickup_slot' => '08:00-09:00'])->assertCreated();
        $this->order(['pickup_date' => '2026-12-16', 'pickup_slot' => '14:00-16:00'])->assertCreated();
    }

    public function test_a_shop_without_slots_takes_pickup_orders_without_a_time(): void
    {
        $r = $this->order()->assertCreated();

        $this->assertNull($r->json('pickup_slot'));
        $this->assertStringNotContainsString('Diambil', urldecode($r->json('whatsapp_url')));
    }

    // ---------- antar ----------

    public function test_a_delivery_order_adds_the_fee_computed_by_the_server_and_copies_the_zone(): void
    {
        $zone = $this->zone('Perumahan Melati', 5000);

        $r = $this->order(['fulfillment' => 'delivery', 'zone_id' => $zone->id, 'address' => 'Jl. Melati 3 No. 7', 'delivery_fee' => 1, 'total' => 1])->assertCreated();

        $this->assertSame(12000, $r->json('total'), '2 x 3.500 + ongkos 5.000; kiriman klien tentang ongkos/total diabaikan');
        $this->assertSame(5000, $r->json('delivery_fee'));
        $order = Order::firstOrFail();
        $this->assertSame(['delivery', 'Perumahan Melati', 5000, 'Jl. Melati 3 No. 7'], [$order->fulfillment, $order->delivery_zone_name, $order->delivery_fee, $order->address]);
        $message = urldecode($r->json('whatsapp_url'));
        $this->assertStringContainsString('Diantar ke Perumahan Melati: Jl. Melati 3 No. 7', $message);
        $this->assertStringContainsString('Ongkos antar: Rp 5.000', $message);

        $zone->update(['fee' => 9000, 'name' => 'Berubah']);
        $this->assertSame(5000, $order->fresh()->delivery_fee);
        $this->assertSame('Perumahan Melati', $order->fresh()->delivery_zone_name);
    }

    public function test_delivery_validation(): void
    {
        $active = $this->zone('Melati', 5000);
        $off = $this->zone('Mawar', 3000, false);

        $this->order(['fulfillment' => 'delivery', 'zone_id' => $off->id, 'address' => 'Jl. Mawar 1 No. 2'])->assertStatus(422)->assertJsonPath('message', 'Pilih zona antar yang tersedia.');
        $this->order(['fulfillment' => 'delivery', 'zone_id' => 9999, 'address' => 'Jl. Mawar 1 No. 2'])->assertStatus(422);
        $this->order(['fulfillment' => 'delivery', 'address' => 'Jl. Mawar 1 No. 2'])->assertStatus(422);
        $this->order(['fulfillment' => 'delivery', 'zone_id' => $active->id, 'address' => 'Jl'])->assertStatus(422)->assertJsonPath('message', 'Alamat antar belum lengkap.');
        $this->order(['fulfillment' => 'delivery', 'zone_id' => $active->id])->assertStatus(422);
        $this->order(['fulfillment' => 'kurir'])->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_delivery_is_unavailable_when_no_zone_is_active(): void
    {
        $this->order(['fulfillment' => 'delivery', 'zone_id' => 1, 'address' => 'Jl. Melati 3 No. 7'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'tidak tersedia'));
    }

    public function test_an_owner_sees_the_fulfilment_in_the_inbox_and_detail(): void
    {
        $zone = $this->zone();
        $this->order(['fulfillment' => 'delivery', 'zone_id' => $zone->id, 'address' => 'Jl. Melati 3 No. 7'])->assertCreated();
        $id = Order::firstOrFail()->id;

        $row = $this->as('owner')->getJson('/api/orders')->assertOk()->json('data.0');
        $this->assertSame(['delivery', 'Perumahan Melati'], [$row['fulfillment'], $row['delivery_zone']]);
        $d = $this->as('owner')->getJson("/api/orders/{$id}")->assertOk()->json();
        $this->assertSame([5000, 'Jl. Melati 3 No. 7'], [$d['delivery_fee'], $d['address']]);
        $this->assertSame($this->mie->id, $d['lines'][0]['item_id']);

        $this->as('owner')->postJson("/api/orders/{$id}/confirm")->assertOk();
        $this->as('owner')->postJson("/api/orders/{$id}/ready")->assertOk();
        $this->assertStringContainsString('siap diantar', urldecode($this->as('owner')->getJson("/api/orders/{$id}")->json('customer_whatsapp_url')));
    }

    // ---------- pesanan menjadi penjualan ----------

    private function openShift(): void
    {
        $this->as('cashier')->postJson('/api/sync', ['operations' => [['id' => 'open-1', 'type' => 'shift_open',
            'payload' => ['opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 0, 'cashier_id' => $this->cashierId, 'device_code' => $this->device->code]]]])->assertOk();
    }

    /** Penjualan 2 mie (7.000) + ongkos; $over menimpa. */
    private function saleFor(?int $orderId, int $fee = 5000, array $over = []): array
    {
        $total = 7000 + $fee;

        return array_merge([
            'shift_id' => 'open-1', 'receipt_no' => sprintf('TKN-%s-20261209-%04d', $this->device->code, ++$this->n), 'created_at' => '2026-12-09T03:30:00.000Z',
            'cashier_id' => $this->cashierId, 'device_code' => $this->device->code, 'customer_group_id' => null,
            'subtotal' => 7000, 'line_discounts' => 0, 'cart_discount' => 0, 'promo_discount' => 0, 'promos' => [], 'delivery_fee' => $fee, 'order_id' => $orderId,
            'rounding' => 0, 'total' => $total,
            'lines' => [['itemId' => $this->mie->id, 'name' => 'Mie Goreng', 'unitId' => $this->mie->base_unit_id, 'qty' => 2, 'baseQty' => 2, 'unitPrice' => 3500,
                'listPrice' => 3500, 'subtotal' => 7000, 'discount' => 0, 'promoDiscount' => 0, 'total' => 7000]],
            'payments' => [['method' => 'cash', 'amount' => $total, 'tendered' => $total, 'change' => 0]],
        ], $over);
    }

    private function push(array $sale): TestResponse
    {
        return $this->as('cashier')->postJson('/api/sync', ['operations' => [['id' => 'sale-'.$sale['receipt_no'], 'type' => 'sale', 'payload' => $sale]]]);
    }

    private function confirmedOrder(): Order
    {
        $zone = $this->zone();
        $this->order(['fulfillment' => 'delivery', 'zone_id' => $zone->id, 'address' => 'Jl. Melati 3 No. 7'])->assertCreated();
        $order = Order::firstOrFail();
        $this->as('owner')->postJson("/api/orders/{$order->id}/confirm")->assertOk();

        return $order->fresh();
    }

    public function test_a_sale_with_the_order_id_closes_the_order_releases_the_reservation_and_includes_the_fee(): void
    {
        $this->openShift();
        $order = $this->confirmedOrder();
        $this->assertSame(2, Orders::reserved([$this->mie->id])[$this->mie->id] ?? 0, 'dipesan menahan 2 unit');

        $this->push($this->saleFor($order->id))->assertJsonPath('results.0.status', 'acknowledged')->assertJsonMissingPath('results.0.flags');

        $sale = Sale::firstOrFail();
        $this->assertSame([5000, 12000, $order->id], [$sale->delivery_fee, $sale->total, $sale->order_id]);
        $order->refresh();
        $this->assertSame(['done', $sale->id], [$order->status, $order->sale_id]);
        $this->assertSame(98, (int) $this->mie->fresh()->stock_qty, 'stok berkurang sekali, oleh penjualan');
        $this->assertSame(0, Orders::reserved([$this->mie->id])[$this->mie->id] ?? 0, 'reservasi lepas');
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.completed']);
        $this->assertSame(0, \Artisan::call('tokoin:stock-check'));
    }

    public function test_the_delivery_fee_must_add_up_in_the_sale_total(): void
    {
        $this->openShift();
        $order = $this->confirmedOrder();

        $bad = $this->saleFor($order->id, 5000, ['total' => 7000, 'payments' => [['method' => 'cash', 'amount' => 7000, 'tendered' => 7000, 'change' => 0]]]);
        $this->push($bad)->assertJsonPath('results.0.status', 'rejected');

        $this->assertSame(0, Sale::count());
        $this->assertSame('confirmed', $order->fresh()->status, 'pesanan tidak tertutup oleh penjualan yang ditolak');
    }

    public function test_a_sale_for_an_order_that_is_not_open_is_accepted_but_flagged(): void
    {
        $this->openShift();
        $zone = $this->zone();
        $this->order(['fulfillment' => 'delivery', 'zone_id' => $zone->id, 'address' => 'Jl. Melati 3 No. 7'])->assertCreated();
        $newOrder = Order::firstOrFail(); // masih `new`, belum dikonfirmasi

        $this->push($this->saleFor($newOrder->id))->assertJsonPath('results.0.status', 'acknowledged')->assertJsonPath('results.0.flags', ['order_not_open']);
        $this->assertSame('new', $newOrder->fresh()->status);

        $this->push($this->saleFor(987654))->assertJsonPath('results.0.flags', ['order_not_open']);
    }

    public function test_one_order_is_closed_by_only_one_sale_even_when_two_arrive_together(): void
    {
        $this->openShift();
        $order = $this->confirmedOrder();

        $this->push($this->saleFor($order->id))->assertJsonPath('results.0.status', 'acknowledged');
        $second = $this->push($this->saleFor($order->id))->assertJsonPath('results.0.status', 'acknowledged')->assertJsonPath('results.0.flags', ['order_not_open']);

        $this->assertSame(2, Sale::count(), 'barangnya memang sudah dijual dua kali; tidak ditolak, tetapi ditandai');
        $this->assertSame(Sale::orderBy('id')->first()->id, $order->fresh()->sale_id);
        $this->assertNotNull($second);
    }

    public function test_voiding_the_sale_reopens_the_order_and_holds_the_stock_again(): void
    {
        $this->openShift();
        $order = $this->confirmedOrder();
        $this->push($this->saleFor($order->id))->assertJsonPath('results.0.status', 'acknowledged');
        $sale = Sale::firstOrFail();

        $this->travelTo('2026-12-09 03:40:00'); // persetujuan PIN hanya berlaku 5 menit sekitar waktu void
        $token = $this->as('cashier')->postJson('/api/approvals', ['username' => 'owner-user', 'pin' => '123456', 'purpose' => 'void', 'sale_id' => $sale->client_id])->assertOk()->json('token');
        $this->as('cashier')->postJson('/api/sync', ['operations' => [['id' => 'void-1', 'type' => 'sale_void', 'payload' => [
            'sale_id' => $sale->client_id, 'shift_id' => 'open-1', 'created_at' => '2026-12-09T03:40:00.000Z', 'cashier_id' => $this->cashierId,
            'device_code' => $this->device->code, 'reason' => 'salah input', 'approval_token' => $token]]]])->assertJsonPath('results.0.status', 'acknowledged');

        $this->assertSame(['ready', null], [$order->fresh()->status, $order->fresh()->sale_id]);
        $this->assertSame(2, Orders::reserved([$this->mie->id])[$this->mie->id] ?? 0);
        $this->assertSame(100, (int) $this->mie->fresh()->stock_qty);
    }

    public function test_a_full_return_refunds_the_goods_but_not_the_delivery_fee(): void
    {
        $this->openShift();
        $order = $this->confirmedOrder();
        $this->push($this->saleFor($order->id))->assertJsonPath('results.0.status', 'acknowledged');
        $sale = Sale::firstOrFail();
        $this->as('cashier')->getJson('/api/sales/lookup?receipt_no='.$sale->receipt_no)->assertOk()->assertJsonPath('delivery_fee', 5000);

        $ret = fn (int $amount) => $this->as('cashier')->postJson('/api/sync', ['operations' => [['id' => "ret-{$amount}", 'type' => 'return', 'payload' => [
            'shift_id' => 'open-1', 'sale_id' => $sale->client_id, 'return_no' => sprintf('RTN-%s-20261209-%05d', $this->device->code, $amount), 'created_at' => '2026-12-09T04:00:00.000Z',
            'cashier_id' => $this->cashierId, 'device_code' => $this->device->code, 'total' => $amount,
            'lines' => [['line_index' => 0, 'qty' => 2, 'amount' => $amount, 'condition' => 'resellable']], 'refunds' => [['method' => 'cash', 'amount' => $amount]]]]]]);

        $ret(12000)->assertJsonPath('results.0.status', 'rejected');
        $ret(7000)->assertJsonPath('results.0.status', 'acknowledged');
    }

    public function test_old_clients_without_delivery_fields_still_sync(): void
    {
        $this->openShift();
        $sale = $this->saleFor(null, 0);
        unset($sale['delivery_fee'], $sale['order_id']);

        $this->push($sale)->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertSame(0, Sale::firstOrFail()->delivery_fee);
    }
}
