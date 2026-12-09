<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\PurchaseInvoice;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Unit;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class PurchaseTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Unit $pcs;

    private Unit $karton;

    private Supplier $supplier;

    private Item $mie;

    private string $owner;

    private string $clerk;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pcs = Unit::create(['name' => 'pcs']);
        $this->karton = Unit::create(['name' => 'karton']);
        $this->supplier = Supplier::create(['name' => 'PT Maju', 'lead_time_days' => 3]);
        $this->mie = $this->item('M', 'Mie', 1500, 1000);
        $this->mie->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 40, 'price' => 58000]);
        [, $this->owner] = $this->signIn(Role::Owner);
        [, $this->clerk] = $this->signIn(Role::StockClerk);
    }

    private function item(string $code, string $name, int $price, int $cost, int $stock = 0): Item
    {
        $i = Item::create(['code' => $code, 'name' => $name, 'base_unit_id' => $this->pcs->id, 'price' => $price, 'cost' => $cost]);
        if ($stock !== 0) {
            StockLedger::post($i->id, $stock, 'adjustment', 'seed:'.$i->id, now()->subYear());
        }

        return $i->fresh();
    }

    /** @param list<array{item: Item, qty: int, total: int, unit?: Unit}> $lines */
    private function receive(array $lines, array $over = [], ?string $token = null): TestResponse
    {
        $payloadLines = array_map(fn ($l) => [
            'item_id' => $l['item']->id, 'unit_id' => ($l['unit'] ?? $this->pcs)->id, 'qty' => $l['qty'], 'line_total' => $l['total'],
        ], $lines);
        $payload = array_merge([
            'client_id' => 'rcv-'.++$this->n, 'supplier_id' => $this->supplier->id, 'invoice_no' => 'INV-'.$this->n, 'invoice_date' => now()->toDateString(),
            'invoice_total' => array_sum(array_column($lines, 'total')), 'lines' => $payloadLines,
        ], $over);

        return $this->withToken($token ?? $this->owner)->postJson('/api/purchases', $payload);
    }

    private function stock(Item $i): int
    {
        return (int) $i->fresh()->stock_qty;
    }

    private function cost(Item $i): int
    {
        return (int) $i->fresh()->cost;
    }

    public function test_receiving_adds_stock_through_the_ledger_in_base_units(): void
    {
        $this->receive([['item' => $this->mie, 'qty' => 2, 'total' => 80000, 'unit' => $this->karton]])->assertCreated();

        $this->assertSame(80, $this->stock($this->mie));
        $m = StockMovement::where('item_id', $this->mie->id)->sole();
        $this->assertSame('purchase', $m->type);
        $this->assertSame(80, $m->quantity);
        $this->assertSame([], StockLedger::drift());
    }

    public function test_cost_is_the_moving_average_over_stock_on_hand(): void
    {
        $mie = $this->item('M2', 'Mie 2', 1500, 1000, 100);

        $this->receive([['item' => $mie, 'qty' => 100, 'total' => 120000]])->assertCreated();

        $this->assertSame(1100, $this->cost($mie)); // (100*1000 + 120000) / 200
        $this->assertSame(200, $this->stock($mie));
    }

    public function test_carton_line_is_costed_per_base_unit_from_the_line_total(): void
    {
        $mie = $this->item('M3', 'Mie 3', 3500, 0);
        $mie->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 40, 'price' => 130000]);

        $this->receive([['item' => $mie, 'qty' => 1, 'total' => 100000, 'unit' => $this->karton]])->assertCreated();

        $this->assertSame(2500, $this->cost($mie)); // 100000 / 40
    }

    public function test_average_rounds_half_up_to_whole_rupiah(): void
    {
        $a = $this->item('A', 'A', 5000, 1000, 3);
        $this->receive([['item' => $a, 'qty' => 2, 'total' => 2001]])->assertCreated();
        $this->assertSame(1000, $this->cost($a)); // 5001/5 = 1000.2

        $b = $this->item('B', 'B', 5000, 1000, 1);
        $this->receive([['item' => $b, 'qty' => 1, 'total' => 1001]])->assertCreated();
        $this->assertSame(1001, $this->cost($b)); // 2001/2 = 1000.5 -> 1001
    }

    public function test_negative_stock_does_not_drag_the_average(): void
    {
        $i = $this->item('N', 'N', 5000, 1000, -5);

        $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]])->assertCreated();

        $this->assertSame(1200, $this->cost($i)); // stok negatif dihitung 0
        $this->assertSame(5, $this->stock($i));
    }

    public function test_unknown_cost_takes_the_incoming_cost_instead_of_averaging_with_zero(): void
    {
        $i = $this->item('U', 'U', 5000, 0, 50);

        $this->receive([['item' => $i, 'qty' => 50, 'total' => 100000]])->assertCreated();

        $this->assertSame(2000, $this->cost($i));
    }

    public function test_two_lines_of_the_same_item_chain_the_average(): void
    {
        $i = $this->item('C', 'C', 5000, 1000, 10);

        $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000], ['item' => $i, 'qty' => 20, 'total' => 36000]])->assertCreated();

        // (10*1000 + 12000)/20 = 1100; (20*1100 + 36000)/40 = 1450
        $this->assertSame(1450, $this->cost($i));
        $this->assertSame(40, $this->stock($i));
    }

    public function test_a_cost_increase_above_the_threshold_raises_an_alert_with_a_suggested_price(): void
    {
        $i = $this->item('P', 'P', 1500, 1000, 0);

        $r = $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]])->assertCreated();

        $line = $r->json('lines.0');
        $this->assertSame(['cost_increase'], $line['alerts']);
        $this->assertSame(1000, $line['cost_before']);
        $this->assertSame(1200, $line['cost_after']);
        $this->assertSame(1800, $line['suggested_price']); // markup 50% dipertahankan
        $this->assertSame(1500, (int) $i->fresh()->price, 'harga jual tidak diubah otomatis');
    }

    public function test_suggested_price_rounds_up_to_the_next_hundred(): void
    {
        $i = $this->item('R', 'R', 3500, 2800, 0);

        $r = $this->receive([['item' => $i, 'qty' => 10, 'total' => 33000]])->assertCreated(); // 3300/pcs

        $this->assertSame(4200, $r->json('lines.0.suggested_price')); // 3300*3500/2800 = 4125 -> 4200
    }

    public function test_an_increase_exactly_at_the_threshold_raises_no_alert(): void
    {
        $i = $this->item('T', 'T', 1500, 1000, 0);

        $r = $this->receive([['item' => $i, 'qty' => 10, 'total' => 11000]])->assertCreated(); // tepat +10%

        $this->assertSame([], $r->json('lines.0.alerts'));
        $this->assertNull($r->json('lines.0.suggested_price'));
    }

    public function test_the_threshold_comes_from_settings(): void
    {
        Setting::updateOrCreate(['key' => 'cost_alert_percent'], ['value' => 25]);
        $i = $this->item('S', 'S', 1500, 1000, 0);

        $r = $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]])->assertCreated(); // +20% < 25%

        $this->assertSame([], $r->json('lines.0.alerts'));
    }

    public function test_an_average_cost_at_or_above_the_price_raises_a_below_cost_alert(): void
    {
        $i = $this->item('Z', 'Z', 1200, 1000, 0);

        $r = $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]])->assertCreated(); // biaya 1200 = harga jual

        $this->assertContains('below_cost', $r->json('lines.0.alerts'));
    }

    public function test_a_stock_clerk_can_receive_but_sees_no_costs_or_alerts(): void
    {
        $i = $this->item('K', 'K', 1500, 1000, 0);

        $r = $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]], token: $this->clerk)->assertCreated();

        $this->assertSame(10, $this->stock($i));
        $this->assertSame(1200, $this->cost($i));
        $line = $r->json('lines.0');
        $this->assertArrayNotHasKey('cost_before', $line);
        $this->assertArrayNotHasKey('cost_after', $line);
        $this->assertArrayNotHasKey('alerts', $line);
        $this->assertArrayNotHasKey('suggested_price', $line);
        $this->assertStringNotContainsString('1800', $r->getContent());
    }

    public function test_retrying_the_same_client_id_does_not_double_the_stock(): void
    {
        $i = $this->item('D', 'D', 1500, 1000, 0);
        $over = ['client_id' => 'same-1', 'invoice_no' => 'INV-X'];

        $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]], $over)->assertCreated();
        $again = $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]], $over)->assertOk();

        $this->assertTrue($again->json('duplicate'));
        $this->assertSame(10, $this->stock($i));
        $this->assertSame(1, PurchaseInvoice::count());
        $this->assertSame(1200, $this->cost($i));
    }

    public function test_the_same_supplier_invoice_number_cannot_be_received_twice_under_different_ids(): void
    {
        $i = $this->item('E', 'E', 1500, 1000, 0);
        $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]], ['client_id' => 'one', 'invoice_no' => 'INV-77'])->assertCreated();

        $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]], ['client_id' => 'two', 'invoice_no' => 'INV-77'])->assertStatus(422);

        $this->assertSame(10, $this->stock($i));

        $other = Supplier::create(['name' => 'CV Lain']);
        $this->receive([['item' => $i, 'qty' => 5, 'total' => 6000]], ['client_id' => 'three', 'invoice_no' => 'INV-77', 'supplier_id' => $other->id])->assertCreated();
    }

    public function test_an_invoice_total_that_does_not_match_the_lines_is_rejected_and_changes_nothing(): void
    {
        $i = $this->item('F', 'F', 1500, 1000, 5);

        $r = $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]], ['invoice_total' => 12500])->assertStatus(422);

        $this->assertStringContainsString('500', $r->json('message'));
        $this->assertSame(5, $this->stock($i));
        $this->assertSame(1000, $this->cost($i));
        $this->assertSame(0, PurchaseInvoice::count());
    }

    public function test_one_bad_line_rejects_the_whole_invoice(): void
    {
        $ok = $this->item('G', 'G', 1500, 1000, 0);
        $noUnit = $this->item('H', 'H', 1500, 1000, 0); // tidak punya konversi karton

        $this->receive([
            ['item' => $ok, 'qty' => 10, 'total' => 12000],
            ['item' => $noUnit, 'qty' => 1, 'total' => 1000, 'unit' => $this->karton],
        ])->assertStatus(422);

        $this->assertSame(0, $this->stock($ok));
        $this->assertSame(1000, $this->cost($ok));
        $this->assertSame(0, PurchaseInvoice::count());
    }

    public function test_invalid_inputs_are_rejected(): void
    {
        $i = $this->item('V', 'V', 1500, 1000, 0);
        $off = $this->item('W', 'W', 1500, 1000, 0);
        $off->forceFill(['is_active' => false])->save();

        $this->receive([['item' => $i, 'qty' => 0, 'total' => 1000]])->assertStatus(422);
        $this->receive([['item' => $i, 'qty' => -3, 'total' => 1000]])->assertStatus(422);
        $this->receive([['item' => $i, 'qty' => 3, 'total' => -1000]])->assertStatus(422);
        $this->receive([['item' => $off, 'qty' => 3, 'total' => 3000]])->assertStatus(422);
        $this->receive([], ['lines' => []])->assertStatus(422);
        $this->receive([['item' => $i, 'qty' => 3, 'total' => 3000]], ['supplier_id' => 9999])->assertStatus(422);
        $this->receive([['item' => $i, 'qty' => 3, 'total' => 3000]], ['invoice_date' => now()->addDays(5)->toDateString()])->assertStatus(422);

        $this->assertSame(0, StockMovement::where('type', 'purchase')->count());
    }

    public function test_a_free_bonus_line_is_allowed_and_lowers_the_average(): void
    {
        $i = $this->item('Y', 'Y', 5000, 1000, 10);

        $this->receive([['item' => $i, 'qty' => 10, 'total' => 0]])->assertCreated();

        $this->assertSame(500, $this->cost($i));
        $this->assertSame(20, $this->stock($i));
    }

    public function test_large_values_do_not_overflow_or_lose_precision(): void
    {
        $i = $this->item('L', 'L', 9000000, 1000000, 1000000);

        $this->receive([['item' => $i, 'qty' => 1000000, 'total' => 3000000000000]])->assertCreated(); // 3.000.000/pcs

        $this->assertSame(2000000, $this->cost($i)); // (1e6*1e6 + 3e12) / 2e6
    }

    public function test_receipt_is_audited(): void
    {
        $i = $this->item('J', 'J', 1500, 1000, 0);

        $r = $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]])->assertCreated();

        $log = AuditLog::where('action', 'purchase.received')->sole();
        $this->assertSame((int) $r->json('id'), (int) $log->subject_id);
        $this->assertSame(12000, $log->meta['total']);
        $this->assertSame(1, $log->meta['alerts']);
    }

    public function test_invoices_and_lines_cannot_be_changed_or_deleted(): void
    {
        $i = $this->item('Q', 'Q', 1500, 1000, 0);
        $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]])->assertCreated();
        $invoice = PurchaseInvoice::with('lines')->sole();

        $this->expectException(LogicException::class);
        $invoice->lines->first()->delete();
    }

    public function test_owner_and_manager_can_list_and_read_invoices_with_costs(): void
    {
        $i = $this->item('O', 'O', 1500, 1000, 0);
        $id = $this->receive([['item' => $i, 'qty' => 10, 'total' => 12000]])->json('id');

        $this->withToken($this->owner)->getJson('/api/purchases')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.total', 12000);
        $this->withToken($this->owner)->getJson("/api/purchases/$id")->assertOk()->assertJsonPath('lines.0.cost_after', 1200);
        $this->app['auth']->forgetGuards();
        $this->withToken($this->clerk)->getJson('/api/purchases')->assertForbidden();
    }

    public function test_suppliers_can_be_created_by_owner_and_manager_and_read_by_stock_roles(): void
    {
        $this->withToken($this->owner)->postJson('/api/suppliers', ['name' => 'Toko Grosir', 'phone' => '628123456789', 'lead_time_days' => 2])->assertCreated();
        $this->withToken($this->owner)->postJson('/api/suppliers', ['name' => 'Toko Grosir'])->assertStatus(422);
        $this->app['auth']->forgetGuards();
        $this->withToken($this->clerk)->postJson('/api/suppliers', ['name' => 'X'])->assertForbidden();
        $this->withToken($this->clerk)->getJson('/api/suppliers')->assertOk()->assertJsonCount(2, 'data');
    }
}
