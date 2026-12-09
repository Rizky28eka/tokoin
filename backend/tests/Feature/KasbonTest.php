<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Approval;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Item;
use App\Models\LedgerTransaction;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\Unit;
use App\Models\User;
use App\Support\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

/**
 * Kasbon pada penjualan. Server tidak menolak kasbon di atas batas atau untuk pelanggan menunggak (barangnya sudah keluar,
 * seperti stok negatif) tetapi menandainya, kecuali ada persetujuan PIN Owner/Manager yang sah.
 */
class KasbonTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Unit $pcs;

    private Item $teh;

    private User $cashier;

    private string $cashierToken;

    private Customer $sari;

    private int $n = 0;

    private ?string $tokenOverride = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-09 03:00:00');
        $this->pcs = Unit::create(['name' => 'pcs']);
        $this->teh = Item::create(['code' => 'T', 'name' => 'Teh', 'base_unit_id' => $this->pcs->id, 'price' => 15000, 'cost' => 10000]);
        [$this->cashier, $this->cashierToken] = $this->signIn(Role::Cashier);
        User::factory()->role(Role::Manager)->create(['username' => 'manajer', 'pin' => '654321']);
        $this->sari = Customer::create(['name' => 'Bu Sari']);
        $this->sari->forceFill(['credit_limit' => 100000])->save();
        $this->op('open', 'shift_open', ['opened_at' => '2026-11-01T00:00:00.000Z', 'opening_float' => 0, 'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code]);
    }

    private function op(string $id, string $type, array $payload): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokenOverride ?? $this->cashierToken)->postJson('/api/sync', ['operations' => [['id' => $id, 'type' => $type, 'payload' => $payload]]]);
    }

    /** Jual `$qty` Teh; `$kasbon` rupiah dibayar kasbon, sisanya tunai pas. */
    private function sell(string $id, int $kasbon, ?Customer $customer = null, int $qty = 2, string $at = '2026-12-09T03:00:00.000Z', array $over = []): TestResponse
    {
        $total = 15000 * $qty;
        $cash = $total - $kasbon;
        $payments = array_values(array_filter([
            $cash > 0 ? ['method' => 'cash', 'amount' => $cash, 'tendered' => $cash, 'change' => 0] : null,
            $kasbon > 0 ? ['method' => 'kasbon', 'amount' => $kasbon] : null,
        ]));

        return $this->op($id, 'sale', array_merge([
            'shift_id' => 'open', 'receipt_no' => sprintf('TKN-%s-%s-%04d', $this->device->code, str_replace('-', '', substr($at, 0, 10)), ++$this->n), 'created_at' => $at,
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'customer_group_id' => null,
            'customer_id' => ($customer ?? $this->sari)->id,
            'subtotal' => $total, 'line_discounts' => 0, 'cart_discount' => 0, 'rounding' => 0, 'total' => $total, 'payments' => $payments,
            'lines' => [['itemId' => $this->teh->id, 'name' => 'Teh', 'unitId' => $this->pcs->id, 'qty' => $qty, 'baseQty' => $qty,
                'unitPrice' => 15000, 'listPrice' => 15000, 'subtotal' => $total, 'discount' => 0, 'total' => $total]],
        ], $over));
    }

    private function verdict(TestResponse $r): string
    {
        return $r->json('results.0.status');
    }

    private function flags(TestResponse $r): array
    {
        return $r->json('results.0.flags') ?? [];
    }

    private function balance(?Customer $c = null): int
    {
        return (int) ($c ?? $this->sari)->fresh()->balance;
    }

    /** Persetujuan kredit dari manajer untuk pelanggan dan jumlah tertentu. */
    private function approval(?Customer $customer = null, int $amount = 50000): string
    {
        $this->app['auth']->forgetGuards();

        return (string) $this->withToken($this->cashierToken)->postJson('/api/approvals', [
            'username' => 'manajer', 'pin' => '654321', 'purpose' => 'credit', 'customer_id' => ($customer ?? $this->sari)->id, 'amount' => $amount,
        ])->assertOk()->json('token');
    }

    // ---- penjualan kasbon dalam batas

    public function test_a_kasbon_sale_within_the_limit_is_accepted_and_charged_to_the_ledger_with_a_due_date(): void
    {
        $r = $this->sell('s1', 30000);

        $this->assertSame('acknowledged', $this->verdict($r));
        $this->assertSame([], $this->flags($r));
        $this->assertSame(30000, $this->balance());
        $sale = Sale::sole();
        $this->assertSame($this->sari->id, (int) $sale->customer_id);
        $tx = LedgerTransaction::where('type', 'charge')->sole();
        $this->assertSame("sale:{$sale->id}", $tx->ref);
        $this->assertSame('2026-12-16', $tx->due_date->toDateString()); // 9 Des + 7 hari (bawaan)
        $this->assertSame([], Ledger::drift());
        $this->assertSame([], Ledger::unbalanced());
    }

    public function test_a_part_cash_part_kasbon_sale_charges_only_the_kasbon_part_and_leaves_the_drawer_alone(): void
    {
        $this->sell('s1', 20000, qty: 2); // total 30000: tunai 10000 + kasbon 20000

        $this->assertSame(20000, $this->balance());
        $shift = Shift::sole();
        $this->assertSame(10000, $shift->cashSales(), 'kasbon bukan uang di laci');
    }

    public function test_a_customers_own_due_days_override_the_default(): void
    {
        $this->sari->forceFill(['due_days' => 14])->save();

        $this->sell('s1', 10000);

        $this->assertSame('2026-12-23', LedgerTransaction::where('type', 'charge')->sole()->due_date->toDateString());
    }

    public function test_replaying_a_kasbon_sale_never_charges_twice(): void
    {
        $this->sell('s1', 30000);
        $this->assertSame('duplicate', $this->verdict($this->sell('s1', 30000)));

        $this->assertSame(30000, $this->balance());
        $this->assertSame(1, LedgerTransaction::where('type', 'charge')->count());
    }

    public function test_a_kasbon_payment_needs_a_known_active_customer_and_no_cash_fields(): void
    {
        $this->assertSame('rejected', $this->verdict($this->sell('a', 10000, over: ['customer_id' => null])));
        $this->assertSame('rejected', $this->verdict($this->sell('b', 10000, over: ['customer_id' => 9999])));
        $inactive = Customer::create(['name' => 'Tutup']);
        $inactive->forceFill(['is_active' => false, 'credit_limit' => 99999])->save();
        $this->assertSame('rejected', $this->verdict($this->sell('c', 10000, $inactive)));

        $this->assertSame(0, Sale::count());
        $this->assertSame(0, LedgerTransaction::count());
    }

    public function test_a_kasbon_line_with_change_fields_or_a_second_kasbon_line_is_rejected(): void
    {
        $withChange = $this->sell('a', 10000, over: ['payments' => [['method' => 'kasbon', 'amount' => 30000, 'tendered' => 30000, 'change' => 0]]]);
        $this->assertSame('rejected', $this->verdict($withChange));
        $two = $this->sell('b', 10000, over: ['payments' => [['method' => 'kasbon', 'amount' => 10000], ['method' => 'kasbon', 'amount' => 20000]]]);
        $this->assertSame('rejected', $this->verdict($two));
        $this->assertSame(0, Sale::count());
    }

    public function test_a_sale_without_kasbon_ignores_the_customer_and_never_touches_the_ledger(): void
    {
        $this->assertSame('acknowledged', $this->verdict($this->sell('s1', 0)));

        $this->assertSame(0, LedgerTransaction::count());
        $this->assertSame(0, $this->balance());
    }

    // ---- batas kasbon

    public function test_exactly_at_the_limit_is_fine_but_one_rupiah_over_is_flagged_and_still_accepted(): void
    {
        $this->sari->forceFill(['credit_limit' => 30000])->save();

        $atLimit = $this->sell('s1', 30000);
        $this->assertSame([], $this->flags($atLimit));

        $over = $this->sell('s2', 1000, qty: 1);
        $this->assertSame('acknowledged', $this->verdict($over), 'barangnya sudah keluar: tidak ditolak');
        $this->assertSame(['credit_over_limit'], $this->flags($over));
        $this->assertSame(31000, $this->balance());
        $this->assertSame(1, AuditLog::where('action', 'sale.flagged')->count());
    }

    public function test_a_customer_without_a_limit_is_over_limit_for_any_kasbon(): void
    {
        $this->sari->forceFill(['credit_limit' => 0])->save();

        $this->assertSame(['credit_over_limit'], $this->flags($this->sell('s1', 5000, qty: 1)));
    }

    public function test_the_limit_is_judged_against_the_balance_when_the_sale_arrives(): void
    {
        $this->sell('s1', 60000, qty: 4);
        $second = $this->sell('s2', 50000, qty: 4); // 60000 + 50000 > 100000

        $this->assertSame(['credit_over_limit'], $this->flags($second));
    }

    // ---- persetujuan

    public function test_a_valid_approval_lets_a_sale_go_over_the_limit_without_a_flag_and_is_single_use(): void
    {
        $token = $this->approval(amount: 150000);

        $first = $this->sell('s1', 120000, qty: 8, over: ['credit_approval_token' => $token]);
        $this->assertSame('acknowledged', $this->verdict($first));
        $this->assertSame([], $this->flags($first));
        $this->assertNotNull(Approval::where('purpose', 'credit')->sole()->used_at);

        $again = $this->sell('s2', 10000, qty: 1, over: ['credit_approval_token' => $token]);
        $this->assertSame(['credit_over_limit'], $this->flags($again), 'token yang sudah dipakai tidak berlaku lagi');
        $this->assertSame(130000, $this->balance());
    }

    public function test_an_approval_for_a_smaller_amount_another_customer_another_device_or_too_late_does_not_count(): void
    {
        $other = Customer::create(['name' => 'Pak Budi']);
        $other->forceFill(['credit_limit' => 100000])->save();

        $small = $this->approval(amount: 20000);
        $this->assertSame(['credit_over_limit'], $this->flags($this->sell('a', 120000, qty: 8, over: ['credit_approval_token' => $small])));

        $forOther = $this->approval($other, 200000);
        $this->assertSame(['credit_over_limit'], $this->flags($this->sell('b', 120000, qty: 8, over: ['credit_approval_token' => $forOther])));

        $late = $this->approval(amount: 200000); // diterbitkan 03:00, penjualan terjadi 03:06
        $this->assertSame(['credit_over_limit'], $this->flags($this->sell('c', 120000, qty: 8, at: '2026-12-09T03:06:00.000Z', over: ['credit_approval_token' => $late])));

        $this->assertSame(['credit_over_limit'], $this->flags($this->sell('d', 120000, qty: 8, over: ['credit_approval_token' => 'ngawur'])));
    }

    public function test_an_approval_issued_on_one_device_does_not_work_on_another(): void
    {
        $token = $this->approval(amount: 200000); // diterbitkan di perangkat A1

        [, $keyB] = Device::register('HP B2', 'B2');
        $cashierB = User::factory()->role(Role::Cashier)->create(['username' => 'kasir-b', 'pin' => '123456']);
        $tokenB = $this->withHeader('X-Device-Key', $keyB)->postJson('/api/login', ['username' => 'kasir-b', 'pin' => '123456'])->assertOk()->json('token');
        $this->tokenOverride = $tokenB;
        $this->assertSame('acknowledged', $this->verdict($this->op('openB', 'shift_open', ['opened_at' => '2026-11-01T00:00:00.000Z', 'opening_float' => 0, 'cashier_id' => $cashierB->id, 'device_code' => 'B2'])));

        $r = $this->sell('b1', 120000, qty: 8, over: [
            'shift_id' => 'openB', 'device_code' => 'B2', 'cashier_id' => $cashierB->id, 'receipt_no' => 'TKN-B2-20261209-0001', 'credit_approval_token' => $token,
        ]);

        $this->assertSame('acknowledged', $this->verdict($r));
        $this->assertSame(['credit_over_limit'], $this->flags($r));
    }

    public function test_an_approval_from_someone_who_lost_the_approver_role_does_not_count(): void
    {
        $token = $this->approval(amount: 200000);
        User::where('username', 'manajer')->update(['role' => Role::Cashier->value]);

        $this->assertSame(['credit_over_limit'], $this->flags($this->sell('a', 120000, qty: 8, over: ['credit_approval_token' => $token])));
    }

    public function test_the_approval_endpoint_needs_customer_and_amount_and_the_right_pin(): void
    {
        $post = fn (array $o) => $this->withToken($this->cashierToken)->postJson('/api/approvals', $o + ['username' => 'manajer', 'pin' => '654321', 'purpose' => 'credit']);

        $this->app['auth']->forgetGuards();
        $post(['amount' => 1000])->assertStatus(422);
        $post(['customer_id' => $this->sari->id])->assertStatus(422);
        $post(['customer_id' => 9999, 'amount' => 1000])->assertStatus(422);
        $post(['customer_id' => $this->sari->id, 'amount' => 0])->assertStatus(422);
        $post(['customer_id' => $this->sari->id, 'amount' => 1000, 'pin' => '000000'])->assertStatus(422);
        $post(['customer_id' => $this->sari->id, 'amount' => 1000])->assertOk()->assertJsonStructure(['token', 'expires_in', 'approver']);
        $this->assertSame("customer:{$this->sari->id}:1000", Approval::where('purpose', 'credit')->sole()->subject);
        $this->assertSame(1, AuditLog::where('action', 'approval.granted')->count());
    }

    // ---- menunggak

    public function test_unpaid_debt_past_its_due_date_makes_the_customer_overdue_and_new_kasbon_is_flagged(): void
    {
        $this->sell('old', 30000, qty: 2, at: '2026-11-20T03:00:00.000Z'); // jatuh tempo 27 Nov

        $r = $this->sell('new', 10000, qty: 1);

        $this->assertSame(['customer_overdue'], $this->flags($r));
        $this->assertSame('acknowledged', $this->verdict($r));
    }

    public function test_debt_not_yet_due_or_due_today_is_not_overdue(): void
    {
        $this->sell('a', 30000, qty: 2, at: '2026-12-05T03:00:00.000Z'); // jatuh tempo 12 Des
        $this->assertSame([], $this->flags($this->sell('b', 10000, qty: 1)));

        $this->sell('c', 15000, qty: 1, at: '2026-12-02T03:00:00.000Z'); // jatuh tempo 9 Des = hari ini
        $this->assertSame([], $this->flags($this->sell('d', 10000, qty: 1, at: '2026-12-09T04:00:00.000Z')));
    }

    public function test_a_payment_clears_the_oldest_debt_first_so_a_partial_one_may_still_leave_the_customer_overdue(): void
    {
        $this->sell('old', 30000, qty: 2, at: '2026-11-20T03:00:00.000Z'); // 30000, jatuh tempo 27 Nov
        $this->sell('mid', 15000, qty: 1, at: '2026-12-08T03:00:00.000Z'); // 15000, jatuh tempo 15 Des

        Ledger::payment($this->sari->id, 20000, 'pay:1', now());
        $this->assertSame(['customer_overdue'], $this->flags($this->sell('x', 5000, qty: 1)), 'tertua baru terbayar 20000 dari 30000');

        Ledger::payment($this->sari->id, 10000, 'pay:2', now());
        $this->assertSame([], $this->flags($this->sell('y', 5000, qty: 1)), 'tertua lunas; sisanya belum jatuh tempo');
    }

    public function test_overdue_is_computed_by_oldest_first_allocation_and_ignores_voided_charges(): void
    {
        $c = Customer::create(['name' => 'Uji']);
        $at = fn (string $d) => CarbonImmutable::parse($d.' 03:00:00');
        Ledger::charge($c->id, 100, 'sale:a', $at('2026-11-01'), dueDate: '2026-11-08');
        Ledger::charge($c->id, 50, 'sale:b', $at('2026-11-10'), dueDate: '2026-11-17');
        Ledger::charge($c->id, 70, 'sale:c', $at('2026-11-12'), dueDate: '2026-11-19');
        Ledger::reverseCharge($c->id, 70, 'sale:c', $at('2026-11-12')); // dibatalkan: tidak pernah terutang
        Ledger::payment($c->id, 120, 'pay:1', $at('2026-11-15'));        // melunasi a (100) dan 20 dari b

        $d = fn (string $day) => Ledger::overdue($c->id, $at($day));
        $this->assertSame(0, $d('2026-11-17'), 'jatuh tempo hari itu belum menunggak');
        $this->assertSame(30, $d('2026-11-18'));
        $this->assertSame(30, $d('2026-12-31'));
        $this->assertSame(30, Ledger::balance($c->id));
    }

    public function test_an_approval_can_also_cover_a_sale_to_an_overdue_customer(): void
    {
        $this->sell('old', 30000, qty: 2, at: '2026-11-20T03:00:00.000Z');
        $token = $this->approval(amount: 20000);

        $r = $this->sell('new', 10000, qty: 1, over: ['credit_approval_token' => $token]);

        $this->assertSame([], $this->flags($r));
    }

    public function test_both_problems_are_reported_together(): void
    {
        $this->sell('old', 90000, qty: 6, at: '2026-11-20T03:00:00.000Z');

        $r = $this->sell('new', 30000, qty: 2);

        $this->assertEqualsCanonicalizing(['credit_over_limit', 'customer_overdue'], $this->flags($r));
    }

    // ---- void dan retur

    private function voidSale(string $saleId, string $opId): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $approval = $this->withToken($this->cashierToken)->postJson('/api/approvals', ['username' => 'manajer', 'pin' => '654321', 'purpose' => 'void', 'sale_id' => $saleId])->assertOk()->json('token');

        return $this->op($opId, 'sale_void', ['sale_id' => $saleId, 'shift_id' => 'open', 'created_at' => now()->toIso8601String(), 'cashier_id' => $this->cashier->id,
            'device_code' => $this->device->code, 'reason' => 'salah input', 'approval_token' => $approval]);
    }

    public function test_voiding_a_kasbon_sale_cancels_the_debt_exactly_once(): void
    {
        $this->sell('s1', 30000);
        $this->assertSame(30000, $this->balance());

        $this->assertSame('acknowledged', $this->verdict($this->voidSale('s1', 'v1')));
        $this->assertSame(0, $this->balance());
        $this->assertSame('duplicate', $this->verdict($this->voidSale('s1', 'v1')));
        $this->assertSame(0, $this->balance());
        $this->assertSame(1, LedgerTransaction::where('type', 'charge_void')->count());
        $this->assertSame([], Ledger::drift());
    }

    public function test_voiding_a_sale_without_kasbon_leaves_the_ledger_alone(): void
    {
        $this->sell('s1', 0);
        $this->voidSale('s1', 'v1');

        $this->assertSame(0, LedgerTransaction::count());
    }

    private function returnOp(string $id, string $saleId, int $qty, int $amount, array $refunds): TestResponse
    {
        return $this->op($id, 'return', [
            'shift_id' => 'open', 'sale_id' => $saleId, 'return_no' => sprintf('RTN-%s-20261209-%04d', $this->device->code, ++$this->n), 'created_at' => '2026-12-09T03:30:00.000Z',
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'total' => $amount,
            'lines' => [['line_index' => 0, 'qty' => $qty, 'amount' => $amount, 'condition' => 'resellable']], 'refunds' => $refunds,
        ]);
    }

    public function test_returning_kasbon_goods_refunds_by_reducing_the_debt_up_to_what_was_paid_by_kasbon(): void
    {
        $this->sell('s1', 20000, qty: 2); // total 30000: tunai 10000 + kasbon 20000

        $this->assertSame('acknowledged', $this->verdict($this->returnOp('r1', 's1', 1, 15000, [['method' => 'kasbon', 'amount' => 15000]])));
        $this->assertSame(5000, $this->balance());
        $this->assertSame('duplicate', $this->verdict($this->returnOp('r1', 's1', 1, 15000, [['method' => 'kasbon', 'amount' => 15000]])));
        $this->assertSame(5000, $this->balance());

        $tooMuch = $this->returnOp('r2', 's1', 1, 15000, [['method' => 'kasbon', 'amount' => 15000]]); // sisa kasbon 5000
        $this->assertSame('rejected', $this->verdict($tooMuch));
        $this->assertSame(5000, $this->balance());
        $this->assertSame('acknowledged', $this->verdict($this->returnOp('r3', 's1', 1, 15000, [['method' => 'kasbon', 'amount' => 5000], ['method' => 'cash', 'amount' => 10000]])));
        $this->assertSame(0, $this->balance());
        $this->assertSame([], Ledger::drift());
    }

    public function test_a_kasbon_refund_is_rejected_for_a_sale_that_had_no_kasbon(): void
    {
        $this->sell('s1', 0);

        $this->assertSame('rejected', $this->verdict($this->returnOp('r1', 's1', 1, 15000, [['method' => 'kasbon', 'amount' => 15000]])));
    }

    public function test_the_sale_lookup_reports_kasbon_paid_and_refunded(): void
    {
        $this->sell('s1', 20000, qty: 2);
        $this->returnOp('r1', 's1', 1, 15000, [['method' => 'kasbon', 'amount' => 15000]]);
        $receipt = Sale::sole()->receipt_no;

        $this->app['auth']->forgetGuards();
        $r = $this->withToken($this->cashierToken)->getJson('/api/sales/lookup?receipt_no='.$receipt)->assertOk();

        $this->assertSame(20000, $r->json('paid.kasbon'));
        $this->assertSame(15000, $r->json('refunded.kasbon'));
    }

    // ---- API pelanggan

    public function test_only_the_owner_sets_credit_limits_and_due_days(): void
    {
        $this->app['auth']->forgetGuards();
        [, $manager] = $this->signIn(Role::Manager, 'mgr');
        [, $owner] = $this->signIn(Role::Owner, 'own');

        $this->app['auth']->forgetGuards();
        $this->withToken($manager)->patchJson("/api/customers/{$this->sari->id}", ['credit_limit' => 9999999])->assertForbidden();
        $this->withToken($manager)->patchJson("/api/customers/{$this->sari->id}", ['due_days' => 30])->assertForbidden();
        $this->withToken($manager)->patchJson("/api/customers/{$this->sari->id}", ['notes' => 'ok'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($owner)->patchJson("/api/customers/{$this->sari->id}", ['credit_limit' => 250000, 'due_days' => 30])->assertOk()
            ->assertJsonPath('credit_limit', 250000)->assertJsonPath('due_days', 30);
        $this->withToken($owner)->patchJson("/api/customers/{$this->sari->id}", ['credit_limit' => -1])->assertStatus(422);
        $this->withToken($owner)->patchJson("/api/customers/{$this->sari->id}", ['due_days' => 0])->assertStatus(422);
        $this->assertSame(1, AuditLog::where('action', 'customer.credit_terms_changed')->count());
    }

    public function test_the_customer_list_shows_available_credit_overdue_and_blocked_and_changes_reach_incremental_sync(): void
    {
        $this->sell('old', 30000, qty: 2, at: '2026-11-20T03:00:00.000Z');
        $this->travelTo('2026-12-09 05:00:00');
        $since = now()->toIso8601String();
        $this->travelTo('2026-12-09 06:00:00');
        Ledger::payment($this->sari->id, 10000, 'pay:1', now());

        $this->app['auth']->forgetGuards();
        $row = $this->withToken($this->cashierToken)->getJson('/api/customers')->assertOk()->json('data.0');
        $this->assertSame(20000, $row['balance']);
        $this->assertSame(80000, $row['available']);
        $this->assertSame(20000, $row['overdue']);
        $this->assertTrue($row['blocked']);
        $this->assertSame('2026-11-27', $row['oldest_due'], 'perangkat menilai menunggak dari tanggal ini dengan jamnya sendiri');

        $changed = $this->withToken($this->cashierToken)->getJson('/api/customers?updated_since='.urlencode($since))->assertOk()->json('data');
        $this->assertCount(1, $changed);
        $this->withToken($this->cashierToken)->getJson('/api/customers?updated_since='.urlencode(now()->addMinute()->toIso8601String()))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_oldest_due_is_empty_without_debt_and_follows_the_oldest_unpaid_one(): void
    {
        $this->app['auth']->forgetGuards();
        $this->assertNull($this->withToken($this->cashierToken)->getJson('/api/customers')->json('data.0.oldest_due'));

        $this->sell('a', 15000, qty: 1, at: '2026-12-02T03:00:00.000Z'); // jatuh tempo 9 Des
        $this->sell('b', 15000, qty: 1, at: '2026-12-08T03:00:00.000Z'); // jatuh tempo 15 Des
        $this->app['auth']->forgetGuards();
        $this->assertSame('2026-12-09', $this->withToken($this->cashierToken)->getJson('/api/customers')->json('data.0.oldest_due'));

        Ledger::payment($this->sari->id, 15000, 'pay:1', now());
        $this->app['auth']->forgetGuards();
        $this->assertSame('2026-12-15', $this->withToken($this->cashierToken)->getJson('/api/customers')->json('data.0.oldest_due'));
    }

    public function test_the_default_due_days_setting_is_respected(): void
    {
        Setting::updateOrCreate(['key' => 'credit_default_due_days'], ['value' => 3]);

        $this->sell('s1', 10000);

        $this->assertSame('2026-12-12', LedgerTransaction::where('type', 'charge')->sole()->due_date->toDateString());
    }
}
