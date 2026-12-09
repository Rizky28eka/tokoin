<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\LedgerTransaction;
use App\Models\Shift;
use App\Support\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

/** Pembayaran utang, penghapusan piutang, dan pengembalian kredit toko. Semua lewat buku besar; tunai ikut laci shift. */
class DebtPaymentTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Customer $sari;

    private array $tokens = [];

    private array $users = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-09 03:00:00');
        $this->registerDevice('K1');
        foreach ([Role::Owner, Role::Manager, Role::Cashier, Role::StockClerk] as $role) {
            [$this->users[$role->value], $this->tokens[$role->value]] = $this->signIn(Role::from($role->value));
        }
        $this->sari = Customer::create(['name' => 'Bu Sari']);
        $this->sari->forceFill(['credit_limit' => 100000])->save();
    }

    private function as(string $role): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokens[$role]);
    }

    /** Buka shift di server untuk pengguna dengan peran tertentu. */
    private function openShift(string $role = 'cashier', int $float = 100000): Shift
    {
        return Shift::create([
            'client_id' => 'sh-'.$role.'-'.++$this->n, 'user_id' => $this->users[$role]->id, 'device_id' => $this->device->id,
            'opened_at' => now()->subHour(), 'opening_float' => $float,
        ]);
    }

    private function debt(int $amount, string $at = '2026-12-01', ?string $due = null, ?Customer $c = null): void
    {
        $c ??= $this->sari;
        Ledger::charge($c->id, $amount, 'sale:t'.++$this->n, CarbonImmutable::parse($at.' 03:00:00'), dueDate: $due ?? CarbonImmutable::parse($at)->addDays(7)->toDateString());
    }

    private function pay(int $amount, array $over = [], string $role = 'cashier', ?Customer $c = null): TestResponse
    {
        return $this->as($role)->postJson('/api/customers/'.($c ?? $this->sari)->id.'/payments', $over + ['client_id' => 'pay-'.++$this->n, 'amount' => $amount, 'method' => 'cash']);
    }

    private function balance(?Customer $c = null): int
    {
        return (int) ($c ?? $this->sari)->fresh()->balance;
    }

    // ---- pembayaran

    public function test_a_cash_payment_reduces_the_debt_and_goes_into_the_drawer_of_the_receivers_open_shift(): void
    {
        $this->debt(50000);
        $shift = $this->openShift();

        $r = $this->pay(20000)->assertCreated();

        $this->assertSame(30000, $this->balance());
        $this->assertSame(20000, $r->json('applied'));
        $this->assertSame(0, $r->json('store_credit_added'));
        $tx = LedgerTransaction::where('type', 'payment')->sole();
        $this->assertSame($shift->id, (int) $tx->shift_id);
        $this->assertSame('cash', $tx->method);
        $this->assertSame(100000 + 20000, $shift->expectedCash(), 'uang masuk laci');
        $report = $this->as('owner')->getJson("/api/shifts/{$shift->id}")->assertOk();
        $this->assertSame(20000, $report->json('debt_cash'), 'laporan shift menjelaskan asal tambahan kas');
        $this->assertSame(0, $report->json('cash_in'), 'bukan cash_movements: rekonsiliasi shift dari perangkat tidak terpengaruh');
        $this->assertSame([], Ledger::drift());
        $this->assertSame([], Ledger::unbalanced());
        $this->assertSame(1, AuditLog::where('action', 'customer.payment')->count());
    }

    public function test_a_qris_payment_needs_no_shift_and_does_not_touch_the_drawer(): void
    {
        $this->debt(50000);

        $this->pay(20000, ['method' => 'qris'])->assertCreated();

        $this->assertSame(30000, $this->balance());
        $tx = LedgerTransaction::where('type', 'payment')->sole();
        $this->assertNull($tx->shift_id);
        $this->assertSame('qris', $tx->method);
        $shift = $this->openShift();
        $this->assertSame(100000, $shift->expectedCash());
    }

    public function test_a_qris_payment_made_while_a_shift_is_open_still_leaves_the_drawer_alone(): void
    {
        $this->debt(50000);
        $shift = $this->openShift();

        $this->pay(20000, ['method' => 'qris'])->assertCreated();

        $this->assertSame(100000, $shift->expectedCash());
        $this->assertSame(0, $shift->debtCash());
    }

    public function test_each_shift_only_counts_the_debt_payments_it_received(): void
    {
        $this->debt(100000);
        $cashier = $this->openShift('cashier', 50000);
        $manager = $this->openShift('manager', 20000);

        $this->pay(30000, [], 'cashier')->assertCreated();
        $this->pay(5000, [], 'manager')->assertCreated();

        $this->assertSame(50000 + 30000, $cashier->expectedCash());
        $this->assertSame(20000 + 5000, $manager->expectedCash());
        $this->assertSame(65000, $this->balance());
    }

    public function test_cash_without_an_open_shift_is_refused_for_every_role_and_nothing_is_posted(): void
    {
        $this->debt(50000);

        foreach (['cashier', 'manager', 'owner'] as $role) {
            $this->pay(1000, [], $role)->assertStatus(422);
        }
        $this->assertSame(50000, $this->balance());
        $this->assertSame(0, LedgerTransaction::where('type', 'payment')->count());
    }

    public function test_a_closed_shift_does_not_count_as_open(): void
    {
        $this->debt(50000);
        $shift = $this->openShift();
        $shift->forceFill(['closed_at' => now()])->save();

        $this->pay(1000)->assertStatus(422);
    }

    public function test_retrying_the_same_client_id_never_pays_twice(): void
    {
        $this->debt(50000);
        $this->openShift();

        $this->pay(20000, ['client_id' => 'same'])->assertCreated();
        $again = $this->pay(20000, ['client_id' => 'same'])->assertOk();

        $this->assertTrue($again->json('duplicate'));
        $this->assertSame(30000, $this->balance());
        $this->assertSame(1, LedgerTransaction::where('type', 'payment')->count());
    }

    public function test_partial_payments_clear_the_oldest_debt_first_and_decide_who_is_overdue(): void
    {
        $this->debt(30000, '2026-11-20'); // jatuh tempo 27 Nov (menunggak)
        $this->debt(15000, '2026-12-08'); // jatuh tempo 15 Des
        $this->openShift();
        $overdue = fn () => Ledger::overdue($this->sari->id, now());

        $this->assertSame(30000, $overdue());
        $this->pay(20000)->assertCreated();
        $this->assertSame(10000, $overdue(), 'tertua baru terbayar sebagian');
        $this->pay(10000)->assertCreated();
        $this->assertSame(0, $overdue());
        $this->assertSame(15000, $this->balance());
    }

    public function test_paying_more_than_is_owed_is_refused_unless_the_extra_is_explicitly_kept_as_store_credit(): void
    {
        $this->debt(30000);
        $this->openShift();

        $r = $this->pay(50000)->assertStatus(422);
        $this->assertStringContainsString('30000', $r->json('message'));
        $this->assertSame(30000, $this->balance());

        $ok = $this->pay(50000, ['keep_credit' => true])->assertCreated();
        $this->assertSame(30000, $ok->json('applied'));
        $this->assertSame(20000, $ok->json('store_credit_added'));
        $this->assertSame(-20000, $this->balance());
        $this->assertSame(20000, $this->as('cashier')->getJson('/api/customers')->json('data.0.store_credit'));
    }

    public function test_paying_when_nothing_is_owed_needs_the_explicit_store_credit_flag_too(): void
    {
        $this->openShift();

        $this->pay(5000)->assertStatus(422);
        $this->pay(5000, ['keep_credit' => true])->assertCreated();

        $this->assertSame(-5000, $this->balance());
    }

    public function test_store_credit_is_used_automatically_by_the_next_kasbon_and_by_the_limit(): void
    {
        $this->sari->forceFill(['credit_limit' => 30000])->save();
        $this->openShift();
        $this->pay(50000, ['keep_credit' => true])->assertCreated(); // saldo -50000

        Ledger::charge($this->sari->id, 70000, 'sale:big', now());

        $this->assertSame(20000, $this->balance());
        $this->assertSame(10000, $this->as('cashier')->getJson('/api/customers')->json('data.0.available'));
    }

    public function test_payment_input_is_validated(): void
    {
        $this->debt(50000);
        $this->openShift();

        foreach ([0, -5] as $amount) {
            $this->pay($amount)->assertStatus(422);
        }
        $this->pay(1000, ['amount' => 10.5])->assertStatus(422);
        $this->pay(1000, ['method' => 'kartu'])->assertStatus(422);
        $this->pay(1000, ['client_id' => 'pakai spasi'])->assertStatus(422);
        $this->pay(1000, ['client_id' => null])->assertStatus(422);
        $this->assertSame(50000, $this->balance());
    }

    // ---- penghapusan piutang

    public function test_only_the_owner_can_write_off_and_needs_a_reason_and_cannot_exceed_the_debt(): void
    {
        $this->debt(50000);
        $wo = fn (array $o, string $role = 'owner') => $this->as($role)->postJson("/api/customers/{$this->sari->id}/write-offs", $o + ['client_id' => 'wo-'.++$this->n]);

        $wo(['amount' => 10000, 'reason' => 'pelanggan pindah'], 'manager')->assertForbidden();
        $wo(['amount' => 10000, 'reason' => 'x'], 'cashier')->assertForbidden();
        $wo(['amount' => 10000])->assertStatus(422);
        $wo(['amount' => 10000, 'reason' => ''])->assertStatus(422);
        $wo(['amount' => 50001, 'reason' => 'terlalu besar'])->assertStatus(422);
        $this->assertSame(50000, $this->balance());

        $wo(['amount' => 20000, 'reason' => 'pelanggan pindah kota'])->assertCreated()->assertJsonPath('balance', 30000);
        $this->assertSame(30000, $this->balance());
        $log = AuditLog::where('action', 'customer.write_off')->sole();
        $this->assertSame('pelanggan pindah kota', $log->reason);
        $this->assertSame(20000, $log->meta['amount']);
        $this->assertSame([], Ledger::drift());
    }

    public function test_a_write_off_is_idempotent_and_cannot_touch_store_credit(): void
    {
        $this->debt(50000);
        $body = ['client_id' => 'wo-1', 'amount' => 20000, 'reason' => 'pindah'];

        $this->as('owner')->postJson("/api/customers/{$this->sari->id}/write-offs", $body)->assertCreated();
        $this->as('owner')->postJson("/api/customers/{$this->sari->id}/write-offs", $body)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(30000, $this->balance());

        $credit = Customer::create(['name' => 'Kredit']);
        Ledger::payment($credit->id, 5000, 'pay:x', now());
        $this->as('owner')->postJson("/api/customers/{$credit->id}/write-offs", ['client_id' => 'wo-2', 'amount' => 1000, 'reason' => 'x'])->assertStatus(422);
    }

    // ---- kredit toko dikembalikan

    public function test_store_credit_can_be_refunded_in_cash_up_to_the_credit_and_comes_out_of_the_drawer(): void
    {
        $this->openShift('manager');
        $this->pay(30000, ['keep_credit' => true], 'manager')->assertCreated(); // saldo -30000, laci +30000
        $shift = Shift::where('user_id', $this->users['manager']->id)->sole();
        $this->assertSame(130000, $shift->expectedCash());
        $refund = fn (int $a, ?string $id = null, string $role = 'manager') => $this->as($role)->postJson("/api/customers/{$this->sari->id}/credit-refunds", ['client_id' => $id ?? 'cr-'.++$this->n, 'amount' => $a]);

        $refund(30001)->assertStatus(422);
        $refund(10000, 'cr-fixed')->assertCreated()->assertJsonPath('balance', -20000);
        $refund(10000, 'cr-fixed')->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame(-20000, $this->balance());
        $this->assertSame(120000, $shift->expectedCash());
        $this->assertSame([], Ledger::drift());
        $this->assertSame([], Ledger::unbalanced());
        $this->assertSame(1, AuditLog::where('action', 'customer.credit_refund')->count());
    }

    public function test_a_credit_refund_needs_store_credit_an_open_shift_and_manager_or_owner(): void
    {
        $this->debt(10000);
        $refund = fn (string $role) => $this->as($role)->postJson("/api/customers/{$this->sari->id}/credit-refunds", ['client_id' => 'cr-'.++$this->n, 'amount' => 1000]);

        $refund('manager')->assertStatus(422); // tidak ada kredit toko
        $this->openShift('cashier');
        $refund('cashier')->assertForbidden();
        $refund('stock_clerk')->assertForbidden();

        $other = Customer::create(['name' => 'Berkredit']);
        Ledger::payment($other->id, 5000, 'pay:y', now());
        $this->as('manager')->postJson("/api/customers/{$other->id}/credit-refunds", ['client_id' => 'z', 'amount' => 1000])->assertStatus(422); // manajer belum membuka shift
    }

    // ---- utang terbuka

    public function test_open_items_list_debts_oldest_first_with_what_remains_and_the_store_credit(): void
    {
        $this->debt(30000, '2026-11-20');
        $this->debt(15000, '2026-12-08');
        Ledger::payment($this->sari->id, 35000, 'pay:p', now());

        $r = $this->as('cashier')->getJson("/api/customers/{$this->sari->id}/open-items")->assertOk();

        $this->assertSame(10000, $r->json('balance'));
        $this->assertSame(0, $r->json('store_credit'));
        $this->assertSame([['due_date' => '2026-12-15', 'open' => 10000]], array_map(fn ($i) => ['due_date' => $i['due_date'], 'open' => $i['open']], $r->json('items')));
        $this->as('stock_clerk')->getJson("/api/customers/{$this->sari->id}/open-items")->assertForbidden();
    }

    public function test_a_refund_of_store_credit_is_not_treated_as_a_new_debt(): void
    {
        Ledger::payment($this->sari->id, 30000, 'pay:p', now()); // kredit 30000
        Ledger::refundCredit($this->sari->id, 10000, 'cr:1', now());
        $this->assertSame(-20000, $this->balance());
        $this->assertSame([], Ledger::openItems($this->sari->id));

        $this->debt(25000);
        $items = Ledger::openItems($this->sari->id);
        $this->assertSame(5000, $items[0]['open'], 'kredit 20000 melunasi sebagian utang baru');
    }

    public function test_the_ledger_refuses_to_refund_more_store_credit_than_exists(): void
    {
        Ledger::payment($this->sari->id, 5000, 'pay:1', now());

        $this->expectException(\InvalidArgumentException::class);
        try {
            Ledger::refundCredit($this->sari->id, 5001, 'cr:1', now());
        } finally {
            $this->assertSame(-5000, $this->balance());
            $this->assertSame(0, LedgerTransaction::where('type', 'credit_refund')->count());
        }
    }

    public function test_open_debt_always_equals_the_positive_part_of_the_balance_over_random_histories(): void
    {
        mt_srand(77);
        $c = Customer::create(['name' => 'Acak']);
        $t = CarbonImmutable::parse('2026-11-01 03:00:00');
        $charges = []; // ref => jumlah, yang belum dibatalkan
        for ($i = 0; $i < 400; $i++) {
            $amount = mt_rand(1, 90000);
            $at = $t->addMinutes($i);
            switch (mt_rand(0, 6)) {
                case 0:
                case 1:
                    Ledger::charge($c->id, $amount, "s$i", $at, dueDate: $at->addDays(mt_rand(1, 30))->toDateString());
                    $charges["s$i"] = $amount;
                    break;
                case 2:
                    Ledger::payment($c->id, $amount, "p$i", $at);
                    break;
                case 3:
                    Ledger::writeOff($c->id, $amount, "w$i", $at);
                    break;
                case 4:
                    Ledger::returnCredit($c->id, $amount, "r$i", $at);
                    break;
                case 5:
                    $credit = max(0, -Ledger::balance($c->id)); // hanya kredit yang ada yang bisa dikembalikan
                    if ($credit > 0) {
                        Ledger::refundCredit($c->id, min($amount, $credit), "f$i", $at);
                    }
                    break;
                case 6:
                    if ($charges) {
                        $ref = array_keys($charges)[mt_rand(0, count($charges) - 1)];
                        Ledger::reverseCharge($c->id, $charges[$ref], $ref, $at);
                        unset($charges[$ref]);
                    }
                    break;
            }

            $balance = Ledger::balance($c->id);
            $open = array_sum(array_column(Ledger::openItems($c->id), 'open'));
            $this->assertSame(max(0, $balance), $open, "langkah $i: utang terbuka harus sama dengan bagian positif saldo");
            foreach (Ledger::openItems($c->id) as $item) {
                $this->assertGreaterThan(0, $item['open']);
            }
        }

        $this->assertSame([], Ledger::unbalanced());
        $this->assertSame([], Ledger::drift());
        $this->assertSame(Ledger::balance($c->id), (int) $c->fresh()->balance);
    }
}
