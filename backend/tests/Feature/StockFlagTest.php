<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\StockFlag;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

/** Stok negatif sah (penjualan offline terlambat), tetapi selalu ditandai sampai stoknya kembali >= 0 lewat buku besar. */
class StockFlagTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Unit $pcs;

    private Item $teh;

    private Item $mie;

    private User $cashier;

    private array $tokens = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pcs = Unit::create(['name' => 'pcs']);
        $this->teh = $this->item('T', 'Teh', 5000, 4000, 10);
        $this->mie = $this->item('M', 'Mie', 3500, 2800, 50);
        foreach ([Role::Owner, Role::Manager, Role::StockClerk, Role::Cashier] as $role) {
            [$u, $this->tokens[$role->value]] = $this->signIn($role);
            if ($role === Role::Cashier) {
                $this->cashier = $u;
            }
        }
        $this->sync('open', 'shift_open', ['opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 0, 'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code]);
    }

    private function item(string $code, string $name, int $price, int $cost, int $stock): Item
    {
        $i = Item::create(['code' => $code, 'name' => $name, 'base_unit_id' => $this->pcs->id, 'price' => $price, 'cost' => $cost]);
        StockLedger::post($i->id, $stock, 'adjustment', 'seed:'.$i->id, now()->subYear());

        return $i->fresh();
    }

    private function as(string $role): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokens[$role]);
    }

    private function stock(Item $i): int
    {
        return (int) $i->fresh()->stock_qty;
    }

    private function sync(string $id, string $type, array $payload): TestResponse
    {
        return $this->as('cashier')->postJson('/api/sync', ['operations' => [['id' => $id, 'type' => $type, 'payload' => $payload]]]);
    }

    private function sell(string $id, Item $item, int $qty, string $at = '2026-12-09T03:00:00.000Z'): TestResponse
    {
        $price = $item->price;

        return $this->sync($id, 'sale', [
            'shift_id' => 'open', 'receipt_no' => sprintf('TKN-%s-20261209-%04d', $this->device->code, ++$this->n), 'created_at' => $at,
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'customer_group_id' => null,
            'subtotal' => $price * $qty, 'line_discounts' => 0, 'cart_discount' => 0, 'rounding' => 0, 'total' => $price * $qty,
            'payments' => [['method' => 'cash', 'amount' => $price * $qty, 'tendered' => $price * $qty, 'change' => 0]],
            'lines' => [['itemId' => $item->id, 'name' => $item->name, 'unitId' => $this->pcs->id, 'qty' => $qty, 'baseQty' => $qty,
                'unitPrice' => $price, 'listPrice' => $price, 'subtotal' => $price * $qty, 'discount' => 0, 'total' => $price * $qty]],
        ]);
    }

    private function receive(Item $i, int $qty): void
    {
        // pelaku harus pengguna yang benar-benar ada: MySQL tidak mengulang id dari 1 setiap tes seperti SQLite
        StockLedger::post($i->id, $qty, 'purchase', 'rcv:'.++$this->n, now(), $this->cashier->id);
    }

    private function flags(string $status = 'all', string $role = 'owner'): array
    {
        return $this->as($role)->getJson("/api/stock-flags?status=$status")->assertOk()->json();
    }

    // ---- membuka tanda

    public function test_a_sale_that_takes_stock_below_zero_is_accepted_and_flagged_and_the_device_is_told(): void
    {
        $r = $this->sell('s1', $this->teh, 14); // stok 10 -> -4

        $this->assertSame('acknowledged', $r->json('results.0.status'));
        $this->assertSame(-4, $this->stock($this->teh));
        $this->assertSame([['item_id' => $this->teh->id, 'name' => 'Teh', 'stock_qty' => -4]], $r->json('results.0.negative_stock'));

        $flag = StockFlag::sole();
        $this->assertSame('open', $flag->status);
        $this->assertSame(-4, $flag->lowest_qty);
        $this->assertSame('sale', $flag->cause_type);
        $this->assertStringStartsWith('sale_line:', $flag->cause_ref);
        $this->assertSame(1, AuditLog::where('action', 'stock.negative_opened')->count());
    }

    public function test_a_sale_that_leaves_stock_at_or_above_zero_raises_no_flag(): void
    {
        $r = $this->sell('s1', $this->teh, 10); // tepat 0

        $this->assertSame('acknowledged', $r->json('results.0.status'));
        $this->assertNull($r->json('results.0.negative_stock'));
        $this->assertSame(0, StockFlag::count());
    }

    public function test_further_overselling_lowers_the_mark_instead_of_opening_another(): void
    {
        $this->sell('s1', $this->teh, 14); // -4
        $this->sell('s2', $this->teh, 3);  // -7

        $flag = StockFlag::sole();
        $this->assertSame(-7, $flag->lowest_qty);
        $this->assertSame(1, AuditLog::where('action', 'stock.negative_opened')->count());
    }

    public function test_replaying_the_sale_does_not_flag_or_move_anything_again(): void
    {
        $this->sell('s1', $this->teh, 14);
        $payload = $this->sell('s1', $this->teh, 14);

        $this->assertSame('duplicate', $payload->json('results.0.status'));
        $this->assertSame(-4, $this->stock($this->teh));
        $this->assertSame(1, StockFlag::count());
        $this->assertSame(-4, StockFlag::sole()->lowest_qty);
    }

    public function test_a_late_sale_records_how_late_it_arrived(): void
    {
        $this->travelTo('2026-12-09 09:00:00');
        $this->sell('s1', $this->teh, 14, '2026-12-09T03:00:00.000Z'); // terjadi 03:00, tiba 09:00

        $row = $this->flags('open')['data'][0];

        $this->assertSame(360, $row['late_minutes']);
        $this->assertSame($this->teh->id, $row['item_id']);
    }

    // ---- menutup tanda

    public function test_the_flag_closes_by_itself_when_stock_is_back_at_zero_or_more_and_says_what_fixed_it(): void
    {
        $this->sell('s1', $this->teh, 14); // -4
        $this->receive($this->teh, 3);     // -1: masih terbuka
        $this->assertSame('open', StockFlag::sole()->status);

        $this->receive($this->teh, 1);     // 0: tutup

        $flag = StockFlag::sole();
        $this->assertSame('resolved', $flag->status);
        $this->assertSame('purchase', $flag->resolved_type);
        $this->assertNotNull($flag->resolved_at);
        $this->assertSame(1, AuditLog::where('action', 'stock.negative_resolved')->count());
    }

    public function test_going_negative_again_opens_a_new_flag_and_keeps_the_history(): void
    {
        $this->sell('s1', $this->teh, 14);
        $this->receive($this->teh, 10); // 6: tutup
        $this->sell('s2', $this->teh, 9); // -3: tanda baru

        $this->assertSame(2, StockFlag::count());
        $this->assertSame(['open' => 1, 'resolved' => 1], StockFlag::query()->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status')->all());
        $this->assertSame(1, $this->flags('open')['summary']['open']);
        $this->assertCount(2, $this->flags('all')['data']);
    }

    public function test_a_void_that_restores_the_goods_closes_the_flag(): void
    {
        $this->sell('s1', $this->teh, 14);
        $this->assertSame('open', StockFlag::sole()->status);

        StockLedger::post($this->teh->id, 14, 'sale_void', 'void:1:1', now());

        $this->assertSame('resolved', StockFlag::sole()->status);
        $this->assertSame('sale_void', StockFlag::sole()->resolved_type);
    }

    // ---- daftar dan tinjauan

    public function test_the_list_filters_by_status_and_summarises_what_is_short(): void
    {
        $this->sell('s1', $this->teh, 14); // -4 (biaya 4000)
        $this->sell('s2', $this->mie, 52); // -2 (biaya 2800)
        $this->receive($this->mie, 2);     // tutup

        $open = $this->flags('open');
        $this->assertCount(1, $open['data']);
        $this->assertSame(-4, $open['data'][0]['stock_qty']);
        $this->assertSame(1, $open['summary']['open']);
        $this->assertSame(4, $open['summary']['units_short']);
        $this->assertSame(4 * 4000, $open['summary']['value_short']);
        $this->assertCount(1, $this->flags('resolved')['data']);
        $this->assertCount(2, $this->flags('all')['data']);
    }

    public function test_stock_clerks_see_the_flags_but_not_values_and_cashiers_do_not(): void
    {
        $this->sell('s1', $this->teh, 14);

        $body = $this->as('stock_clerk')->getJson('/api/stock-flags?status=open')->assertOk()->getContent();
        $this->assertStringNotContainsString('value_short', $body);
        $this->assertStringNotContainsString('4000', $body);
        $this->as('cashier')->getJson('/api/stock-flags')->assertForbidden();
    }

    public function test_owner_and_manager_can_mark_a_flag_reviewed_with_a_note_and_it_stays_open_until_stock_is_fixed(): void
    {
        $this->sell('s1', $this->teh, 14);
        $id = StockFlag::sole()->id;

        $this->as('owner')->postJson("/api/stock-flags/$id/review", [])->assertStatus(422);
        $this->as('stock_clerk')->postJson("/api/stock-flags/$id/review", ['note' => 'x'])->assertForbidden();
        $this->as('manager')->postJson("/api/stock-flags/$id/review", ['note' => 'barang dari gudang belakang belum dicatat'])->assertOk();

        $flag = StockFlag::sole();
        $this->assertSame('open', $flag->status);
        $this->assertNotNull($flag->reviewed_at);
        $this->assertSame('barang dari gudang belakang belum dicatat', $flag->review_note);
        $this->assertSame(1, AuditLog::where('action', 'stock.flag_reviewed')->count());
        $this->assertTrue($this->flags('open')['data'][0]['reviewed']);
    }

    // ---- penyebab selain penjualan

    public function test_a_manual_adjustment_cannot_push_stock_below_zero(): void
    {
        $adjust = fn (int $q, string $reason = 'lost') => $this->as('stock_clerk')->postJson('/api/stock/adjustments', [
            'client_id' => 'adj-'.++$this->n, 'item_id' => $this->teh->id, 'quantity' => $q, 'reason' => $reason,
        ]);

        $adjust(-11)->assertStatus(422);
        $this->assertSame(10, $this->stock($this->teh));
        $this->assertSame(0, StockFlag::count());
        $adjust(-10)->assertCreated(); // tepat 0 boleh
        $this->assertSame(0, $this->stock($this->teh));
        $adjust(-1)->assertStatus(422);
    }

    public function test_negative_stock_from_other_causes_is_still_flagged_with_its_cause(): void
    {
        $this->sell('s1', $this->teh, 4); // stok 6
        StockLedger::post($this->teh->id, -8, 'stocktake', 'stocktake_line:5', now()); // opname diterapkan ke stok yang sudah turun

        $flag = StockFlag::sole();
        $this->assertSame('stocktake', $flag->cause_type);
        $this->assertSame(-2, $flag->lowest_qty);
    }

    public function test_flags_never_change_the_stock_balance_or_break_the_ledger_check(): void
    {
        $this->sell('s1', $this->teh, 14);
        $this->receive($this->teh, 2);
        $this->sell('s2', $this->mie, 60);

        $this->assertSame([], StockLedger::drift());
        $this->assertSame(-2, $this->stock($this->teh));
        $this->assertSame(StockLedger::balance($this->teh->id), $this->stock($this->teh));
        $this->assertSame(0, StockMovement::where('type', 'flag')->count());
    }
}
