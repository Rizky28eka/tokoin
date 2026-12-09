<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\Order;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

/**
 * Status pesanan dan reservasi stok. Reservasi DIHITUNG dari status (dikonfirmasi atau siap, dan belum kedaluwarsa), bukan disimpan
 * terpisah: batal dan kedaluwarsa melepasnya otomatis. Reservasi tidak mengubah stok; ia hanya mengurangi yang bisa DIJANJIKAN.
 */
class OrderLifecycleTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Unit $pcs;

    private Unit $karton;

    private Item $mie;

    private Item $teh;

    private array $tokens = [];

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
        $this->teh = $this->item('Teh Botol', 5000, 10);
        foreach (['catalogue_enabled' => true, 'orders_enabled' => true, 'whatsapp_number' => '628111222333', 'shop_name' => 'Toko Bu Tini'] as $k => $v) {
            Setting::updateOrCreate(['key' => $k], ['value' => $v]);
        }
        foreach ([Role::Owner, Role::Manager, Role::Cashier, Role::StockClerk] as $role) {
            [, $this->tokens[$role->value]] = $this->signIn($role);
        }
    }

    private function item(string $name, int $price, int $stock): Item
    {
        $i = Item::create(['code' => 'K'.++$this->n, 'name' => $name, 'base_unit_id' => $this->pcs->id, 'price' => $price, 'cost' => 7777]);
        $i->forceFill(['is_public' => true, 'public_id' => 'pub'.str_pad((string) $this->n, 9, '0', STR_PAD_LEFT)])->save();
        if ($stock !== 0) {
            StockLedger::post($i->id, $stock, 'adjustment', 'seed:'.$i->id, now()->subYear());
        }

        return $i->fresh();
    }

    private function as(string $role): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokens[$role]);
    }

    /** Pesanan baru langsung di database (tanpa batas laju publik). @param list<array{0: Item, 1: int, 2?: string, 3?: int}> $lines [barang, jumlah, satuan, faktor] */
    private function newOrder(array $lines, ?string $createdAt = null): Order
    {
        $created = $createdAt ? now()->parse($createdAt) : now();
        $order = Order::create([
            'code' => 'PSN-261209-'.str_pad((string) ++$this->n, 4, 'X', STR_PAD_LEFT), 'client_id' => 'c'.$this->n, 'status' => 'new',
            'customer_name' => 'Bu Sari', 'customer_phone' => '6281234567890', 'total' => 1000, 'consented_at' => $created,
        ]);
        $order->forceFill(['expires_at' => $created->copy()->addHours(48), 'created_at' => $created])->save();
        foreach ($lines as $l) {
            $order->lines()->create([
                'item_id' => $l[0]->id, 'name' => $l[0]->name, 'unit_name' => $l[2] ?? 'pcs', 'qty' => $l[1], 'base_qty' => $l[1] * ($l[3] ?? 1),
                'unit_price' => $l[0]->price, 'line_total' => $l[1] * $l[0]->price,
            ]);
        }

        return $order;
    }

    private function act(Order $o, string $action, array $body = [], string $role = 'owner'): TestResponse
    {
        return $this->as($role)->postJson("/api/orders/{$o->id}/$action", $body);
    }

    private function catalogueAvailable(Item $i): bool
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $r = $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.'.++$this->n])->getJson('/api/public/catalogue')->assertOk();

        return (bool) collect($r->json('items'))->firstWhere('name', $i->name)['available'];
    }

    private function statusOf(Order $o): string
    {
        return $o->fresh()->status;
    }

    // ---- konfirmasi dan reservasi

    public function test_confirming_reserves_stock_without_touching_the_stock_ledger(): void
    {
        $o = $this->newOrder([[$this->teh, 10]]);
        $this->assertTrue($this->catalogueAvailable($this->teh));

        $r = $this->act($o, 'confirm')->assertOk();

        $this->assertSame('confirmed', $r->json('status'));
        $this->assertSame('confirmed', $this->statusOf($o));
        $this->assertSame(10, (int) $this->teh->fresh()->stock_qty, 'stok fisik tidak berubah');
        $this->assertSame(0, StockMovement::where('type', '<>', 'adjustment')->count());
        $this->assertFalse($this->catalogueAvailable($this->teh), 'seluruh stok dipesan: tidak bisa dijanjikan lagi');
        $this->assertTrue($this->catalogueAvailable($this->mie), 'barang lain tidak terpengaruh');
        $this->assertNotNull($o->fresh()->confirmed_at);
        $this->assertSame($this->as('owner')->getJson("/api/orders/{$o->id}")->json('reserved'), true);
    }

    public function test_reservation_counts_base_units_of_packs(): void
    {
        $o = $this->newOrder([[$this->mie, 2, 'karton', 40]]); // 80 pcs

        $this->act($o, 'confirm')->assertOk();
        $big = $this->newOrder([[$this->mie, 21]]); // 21 > 100 - 80

        $this->act($big, 'confirm')->assertStatus(422);
        $small = $this->newOrder([[$this->mie, 20]]);
        $this->act($small, 'confirm')->assertOk();
    }

    public function test_a_confirmation_that_would_promise_more_than_is_left_is_refused_and_changes_nothing(): void
    {
        $first = $this->newOrder([[$this->teh, 7]]);
        $second = $this->newOrder([[$this->mie, 1], [$this->teh, 4]]); // 7 + 4 > 10

        $this->act($first, 'confirm')->assertOk();
        $r = $this->act($second, 'confirm')->assertStatus(422);

        $this->assertStringContainsString('Teh Botol', $r->json('message'));
        $this->assertSame('new', $this->statusOf($second), 'tidak ada reservasi sebagian untuk barang lain');
        $this->assertTrue($this->catalogueAvailable($this->mie));
    }

    public function test_cancelling_the_first_order_lets_the_second_be_confirmed(): void
    {
        $first = $this->newOrder([[$this->teh, 8]]);
        $second = $this->newOrder([[$this->teh, 8]]);
        $this->act($first, 'confirm')->assertOk();
        $this->act($second, 'confirm')->assertStatus(422);

        $this->act($first, 'cancel', ['reason' => 'pelanggan batal'])->assertOk();

        $this->act($second, 'confirm')->assertOk();
    }

    public function test_reservation_applies_to_ready_orders_too(): void
    {
        $o = $this->newOrder([[$this->teh, 10]]);
        $this->act($o, 'confirm')->assertOk();
        $this->act($o, 'ready')->assertOk();

        $this->assertSame('ready', $this->statusOf($o));
        $this->assertFalse($this->catalogueAvailable($this->teh), 'siap diambil: stok masih terpesan');
    }

    // ---- batal dan alur status

    public function test_cancelling_needs_a_reason_and_releases_the_reservation_from_every_open_status(): void
    {
        foreach (['new', 'confirmed', 'ready'] as $from) {
            $o = $this->newOrder([[$this->teh, 10]]);
            if ($from !== 'new') {
                $this->act($o, 'confirm')->assertOk();
            }
            if ($from === 'ready') {
                $this->act($o, 'ready')->assertOk();
            }

            $this->act($o, 'cancel', [])->assertStatus(422);
            $this->act($o, 'cancel', ['reason' => 'x'])->assertStatus(422);
            $this->act($o, 'cancel', ['reason' => 'stok ternyata rusak'])->assertOk();

            $this->assertSame('cancelled', $this->statusOf($o), $from);
            $this->assertTrue($this->catalogueAvailable($this->teh), "reservasi lepas setelah batal dari $from");
            $this->assertSame('stok ternyata rusak', $o->fresh()->cancel_reason);
        }
    }

    public function test_invalid_transitions_are_refused(): void
    {
        $new = $this->newOrder([[$this->teh, 1]]);
        $this->act($new, 'ready')->assertStatus(422); // harus dikonfirmasi dulu

        $this->act($new, 'confirm')->assertOk();
        $cancelled = $this->newOrder([[$this->teh, 1]]);
        $this->act($cancelled, 'cancel', ['reason' => 'salah pesan'])->assertOk();
        $this->act($cancelled, 'confirm')->assertStatus(422);
        $this->act($cancelled, 'ready')->assertStatus(422);

        $done = $this->newOrder([[$this->teh, 1]]);
        $done->forceFill(['status' => 'done'])->save();
        foreach (['confirm', 'ready'] as $a) {
            $this->act($done, $a)->assertStatus(422);
        }
        $this->act($done, 'cancel', ['reason' => 'sudah selesai'])->assertStatus(422);
        $expired = $this->newOrder([[$this->teh, 1]]);
        $expired->forceFill(['status' => 'expired'])->save();
        $this->act($expired, 'confirm')->assertStatus(422);
    }

    public function test_repeating_a_transition_is_harmless_and_not_audited_twice(): void
    {
        $o = $this->newOrder([[$this->teh, 3]]);

        $this->act($o, 'confirm')->assertOk()->assertJsonPath('duplicate', false);
        $this->act($o, 'confirm')->assertOk()->assertJsonPath('duplicate', true);
        $this->act($o, 'ready')->assertOk();
        $this->act($o, 'ready')->assertOk()->assertJsonPath('duplicate', true);
        $this->act($o, 'cancel', ['reason' => 'batal ya'])->assertOk();
        $this->act($o, 'cancel', ['reason' => 'batal ya'])->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame(1, AuditLog::where('action', 'order.confirmed')->count());
        $this->assertSame(1, AuditLog::where('action', 'order.ready')->count());
        $this->assertSame(1, AuditLog::where('action', 'order.cancelled')->count());
    }

    public function test_each_transition_is_audited_with_who_and_why(): void
    {
        $o = $this->newOrder([[$this->teh, 2]]);
        $this->act($o, 'confirm')->assertOk();
        $this->act($o, 'cancel', ['reason' => 'pelanggan tidak bisa ambil'], 'manager')->assertOk();

        $confirmed = AuditLog::where('action', 'order.confirmed')->sole();
        $this->assertNotNull($confirmed->user_id);
        $this->assertSame($o->code, $confirmed->meta['code']);
        $cancelled = AuditLog::where('action', 'order.cancelled')->sole();
        $this->assertSame('pelanggan tidak bisa ambil', $cancelled->reason);
        $this->assertNotSame($confirmed->user_id, $cancelled->user_id, 'dilakukan manajer');
    }

    public function test_only_owner_and_manager_change_orders(): void
    {
        $o = $this->newOrder([[$this->teh, 1]]);

        foreach (['cashier', 'stock_clerk'] as $role) {
            $this->act($o, 'confirm', [], $role)->assertForbidden();
            $this->act($o, 'ready', [], $role)->assertForbidden();
            $this->act($o, 'cancel', ['reason' => 'coba-coba'], $role)->assertForbidden();
        }
        $this->act($o, 'confirm', [], 'manager')->assertOk();
        $this->assertSame('confirmed', $this->statusOf($o));
    }

    // ---- kedaluwarsa

    public function test_a_new_order_nobody_answers_expires_and_a_confirmed_one_not_collected_expires_and_frees_stock(): void
    {
        $stale = $this->newOrder([[$this->mie, 1]]); // baru, tak dijawab
        $held = $this->newOrder([[$this->teh, 10]]);
        $this->act($held, 'confirm')->assertOk();
        $this->assertFalse($this->catalogueAvailable($this->teh));

        $this->travelTo(now()->addHours(25)); // lewat masa tahan 24 jam, belum lewat 48 jam
        $this->artisan('tokoin:expire-orders')->assertExitCode(0);

        $this->assertSame('expired', $this->statusOf($held));
        $this->assertSame('new', $this->statusOf($stale));
        $this->assertTrue($this->catalogueAvailable($this->teh), 'stok dilepas');

        $this->travelTo(now()->addHours(30));
        $this->artisan('tokoin:expire-orders')->assertExitCode(0);
        $this->assertSame('expired', $this->statusOf($stale));
        $this->assertSame(2, AuditLog::where('action', 'order.expired')->count());
        $this->assertNull(AuditLog::where('action', 'order.expired')->first()->user_id, 'oleh sistem');
    }

    public function test_the_command_is_idempotent_and_leaves_open_orders_alone(): void
    {
        $open = $this->newOrder([[$this->teh, 1]]);
        $this->act($open, 'confirm')->assertOk();

        $this->artisan('tokoin:expire-orders')->expectsOutputToContain('0')->assertExitCode(0);
        $this->assertSame('confirmed', $this->statusOf($open));

        $this->travelTo(now()->addHours(30));
        $this->artisan('tokoin:expire-orders')->assertExitCode(0);
        $this->artisan('tokoin:expire-orders')->assertExitCode(0);
        $this->assertSame(1, AuditLog::where('action', 'order.expired')->count());
    }

    public function test_a_hold_past_its_deadline_no_longer_reserves_even_before_the_command_runs(): void
    {
        $o = $this->newOrder([[$this->teh, 10]]);
        $this->act($o, 'confirm')->assertOk();
        $this->assertFalse($this->catalogueAvailable($this->teh));

        $this->travelTo(now()->addHours(25)); // tanpa menjalankan perintah

        $this->assertSame('confirmed', $this->statusOf($o), 'status belum diubah');
        $this->assertTrue($this->catalogueAvailable($this->teh), 'tetapi reservasi sudah tidak dihitung');
    }

    public function test_an_expired_hold_cannot_be_marked_ready(): void
    {
        $o = $this->newOrder([[$this->teh, 1]]);
        $this->act($o, 'confirm')->assertOk();
        $this->travelTo(now()->addHours(25));

        $this->act($o, 'ready')->assertStatus(422);

        $this->assertSame('expired', $this->statusOf($o), 'dan statusnya ikut ditandai');
    }

    public function test_opening_the_inbox_refreshes_expired_statuses_without_the_scheduler(): void
    {
        $o = $this->newOrder([[$this->teh, 1]]);
        $this->act($o, 'confirm')->assertOk();
        $this->travelTo(now()->addHours(25));

        $list = $this->as('owner')->getJson('/api/orders')->assertOk();

        $this->assertSame('expired', $list->json('data.0.status'));
        $this->assertSame(1, $list->json('summary.expired'));
        $this->assertSame(1, AuditLog::where('action', 'order.expired')->count());
    }

    public function test_opening_one_order_refreshes_its_status_too(): void
    {
        $o = $this->newOrder([[$this->teh, 1]]);
        $this->act($o, 'confirm')->assertOk();
        $this->travelTo(now()->addHours(25));

        $detail = $this->as('owner')->getJson("/api/orders/{$o->id}")->assertOk();

        $this->assertSame('expired', $detail->json('status'));
        $this->assertFalse($detail->json('reserved'));
    }

    public function test_the_deadlines_come_from_settings_and_are_validated(): void
    {
        $this->as('owner')->putJson('/api/settings', ['order_hold_hours' => 2, 'order_new_ttl_hours' => 6])->assertOk();
        $this->as('owner')->putJson('/api/settings', ['order_hold_hours' => 0])->assertStatus(422);
        $this->as('owner')->putJson('/api/settings', ['order_new_ttl_hours' => 721])->assertStatus(422);
        $this->as('manager')->putJson('/api/settings', ['order_hold_hours' => 5])->assertForbidden();

        $o = $this->newOrder([[$this->teh, 1]]);
        $this->act($o, 'confirm')->assertOk();
        $this->assertSame('2026-12-09 05:00:00', $o->fresh()->expires_at->format('Y-m-d H:i:s'), 'masa tahan 2 jam sejak dikonfirmasi');
        $this->travelTo(now()->addHours(3));
        $this->assertTrue($this->catalogueAvailable($this->teh));
    }

    public function test_orders_placed_through_the_public_api_get_their_deadline_from_settings(): void
    {
        Setting::updateOrCreate(['key' => 'order_new_ttl_hours'], ['value' => 6]);
        $this->flushHeaders();
        $r = $this->withServerVariables(['REMOTE_ADDR' => '10.5.5.5'])->postJson('/api/public/orders', [
            'client_id' => 'pub-1', 'name' => 'Bu Sari', 'phone' => '081234567890', 'note' => '', 'consent' => true, 'website' => '',
            'lines' => [['public_id' => $this->teh->public_id, 'unit' => 'pcs', 'qty' => 1]],
        ])->assertCreated();

        $order = Order::where('code', $r->json('code'))->sole();
        $this->assertSame('2026-12-09 09:00:00', $order->expires_at->format('Y-m-d H:i:s'));
    }

    // ---- kekurangan stok setelah dikonfirmasi

    public function test_a_sale_at_the_counter_can_leave_a_confirmed_order_short_and_the_inbox_says_so(): void
    {
        $o = $this->newOrder([[$this->teh, 8]]);
        $this->act($o, 'confirm')->assertOk();

        StockLedger::post($this->teh->id, -5, 'sale', 'sale_line:900', now()); // dijual di kasir: stok 5 < 8

        $detail = $this->as('owner')->getJson("/api/orders/{$o->id}")->assertOk();
        $this->assertSame('confirmed', $detail->json('status'), 'tidak dibatalkan otomatis');
        $this->assertSame(3, $detail->json('lines.0.short_by'));
        $this->assertTrue($detail->json('has_shortfall'));
    }

    public function test_a_fully_covered_order_has_no_shortfall(): void
    {
        $o = $this->newOrder([[$this->teh, 8]]);
        $this->act($o, 'confirm')->assertOk();

        $detail = $this->as('owner')->getJson("/api/orders/{$o->id}")->json();

        $this->assertFalse($detail['has_shortfall']);
        $this->assertSame(0, $detail['lines'][0]['short_by']);
    }

    // ---- pesan ke pelanggan dan kotak masuk

    public function test_the_customer_message_follows_the_status(): void
    {
        $o = $this->newOrder([[$this->teh, 2]]);
        $text = fn () => urldecode(substr($this->as('owner')->getJson("/api/orders/{$o->id}")->json('customer_whatsapp_url'), strlen('https://wa.me/6281234567890?text=')));

        $this->assertStringContainsString($o->code, $text());
        $this->act($o, 'confirm')->assertOk();
        $this->assertStringContainsString('dikonfirmasi', $text());
        $this->act($o, 'ready')->assertOk();
        $this->assertStringContainsString('siap diambil', $text());
        $this->act($o, 'cancel', ['reason' => 'stok rusak'])->assertOk();
        $this->assertStringContainsString('dibatalkan', $text());
        $this->assertStringContainsString('stok rusak', $text());
    }

    public function test_the_inbox_filters_and_counts_by_status(): void
    {
        $a = $this->newOrder([[$this->teh, 1]]);
        $this->newOrder([[$this->teh, 1]]);
        $this->act($a, 'confirm')->assertOk();

        $this->assertCount(1, $this->as('owner')->getJson('/api/orders?status=confirmed')->json('data'));
        $s = $this->as('owner')->getJson('/api/orders')->json('summary');
        $this->assertSame(1, $s['new']);
        $this->assertSame(1, $s['confirmed']);
    }
}
