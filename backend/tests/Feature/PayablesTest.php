<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Item;
use App\Models\LedgerTransaction;
use App\Models\PurchaseInvoice;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Unit;
use App\Support\BatchLedger;
use App\Support\Ledger;
use App\Support\Payables;
use App\Support\StockLedger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

/** Utang ke pemasok: faktur penerimaan menimbulkan utang, dibayar sebagian, dikurangi retur ke pemasok. Utang positif = toko berutang. */
class PayablesTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private const TODAY = '2026-12-31';

    private Unit $pcs;

    private Supplier $maju;

    private Item $mie;

    private array $tokens = [];

    private array $users = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::TODAY.' 03:00:00');
        $this->registerDevice('K1');
        $this->pcs = Unit::create(['name' => 'pcs']);
        $this->maju = Supplier::create(['name' => 'PT Maju', 'lead_time_days' => 3]);
        $this->mie = $this->item('M', 'Mie');
        foreach ([Role::Owner, Role::Manager, Role::Cashier, Role::StockClerk] as $role) {
            [$this->users[$role->value], $this->tokens[$role->value]] = $this->signIn($role);
        }
    }

    private function item(string $code, string $name, bool $tracked = false): Item
    {
        $i = Item::create(['code' => $code, 'name' => $name, 'base_unit_id' => $this->pcs->id, 'price' => 5000, 'cost' => 1000]);
        if ($tracked) {
            $i->forceFill(['tracks_expiry' => true])->save();
        }

        return $i->fresh();
    }

    private function as(string $role): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokens[$role]);
    }

    private function openShift(string $role = 'owner', int $float = 100000): Shift
    {
        return Shift::create([
            'client_id' => 'sh-'.$role.'-'.++$this->n, 'user_id' => $this->users[$role]->id, 'device_id' => $this->device->id,
            'opened_at' => now()->subHour(), 'opening_float' => $float,
        ]);
    }

    /** Terima barang lewat API (menimbulkan utang). Mengembalikan id faktur. */
    private function receive(int $qty, int $total, array $over = [], ?Item $item = null, ?Supplier $supplier = null, array $line = []): TestResponse
    {
        $n = ++$this->n;

        return $this->as('owner')->postJson('/api/purchases', array_merge([
            'client_id' => "rcv-$n", 'supplier_id' => ($supplier ?? $this->maju)->id, 'invoice_no' => "INV-$n", 'invoice_date' => self::TODAY,
            'invoice_total' => $total, 'lines' => [array_merge(['item_id' => ($item ?? $this->mie)->id, 'unit_id' => $this->pcs->id, 'qty' => $qty, 'line_total' => $total], $line)],
        ], $over));
    }

    /** Utang langsung ke buku besar dengan jatuh tempo `$daysOverdue` hari sebelum hari ini. */
    private function owe(Supplier $s, int $amount, int $daysOverdue): void
    {
        $due = CarbonImmutable::parse(self::TODAY)->subDays($daysOverdue);
        Payables::invoice($s->id, $amount, 'purchase:t'.++$this->n, $due->subDays(14)->setTime(3, 0), $due->toDateString());
    }

    private function balance(?Supplier $s = null): int
    {
        return (int) ($s ?? $this->maju)->fresh()->balance;
    }

    private function pay(int $amount, array $over = [], ?Supplier $s = null, string $role = 'owner'): TestResponse
    {
        return $this->as($role)->postJson('/api/suppliers/'.($s ?? $this->maju)->id.'/payments', $over + ['client_id' => 'sp-'.++$this->n, 'amount' => $amount, 'method' => 'transfer']);
    }

    // ---- faktur menimbulkan utang

    public function test_receiving_goods_creates_a_payable_with_a_due_date_from_the_supplier_terms(): void
    {
        $this->maju->forceFill(['terms_days' => 10])->save();

        $id = $this->receive(10, 50000)->assertCreated()->json('id');

        $this->assertSame(50000, $this->balance());
        $tx = LedgerTransaction::where('type', 'purchase_invoice')->sole();
        $this->assertSame("purchase:$id", $tx->ref);
        $this->assertSame('2027-01-10', $tx->due_date->toDateString());
        $this->assertSame([], Ledger::supplierDrift());
        $this->assertSame([], Ledger::unbalanced());
    }

    public function test_the_default_terms_come_from_settings_when_the_supplier_has_none(): void
    {
        $this->receive(10, 50000)->assertCreated();
        $this->assertSame('2027-01-14', LedgerTransaction::where('type', 'purchase_invoice')->sole()->due_date->toDateString(), '14 hari bawaan');

        Setting::updateOrCreate(['key' => 'supplier_default_terms_days'], ['value' => 30]);
        $other = Supplier::create(['name' => 'CV Lain']);
        $this->receive(5, 20000, [], null, $other)->assertCreated();
        $this->assertSame('2027-01-30', LedgerTransaction::where('type', 'purchase_invoice')->latest('id')->first()->due_date->toDateString());
    }

    public function test_replaying_a_receipt_or_a_rejected_one_never_creates_debt(): void
    {
        $this->receive(10, 50000, ['client_id' => 'same', 'invoice_no' => 'INV-X'])->assertCreated();
        $this->receive(10, 50000, ['client_id' => 'same', 'invoice_no' => 'INV-X'])->assertOk();
        $this->receive(10, 99999, ['invoice_total' => 1])->assertStatus(422); // total tidak cocok

        $this->assertSame(50000, $this->balance());
        $this->assertSame(1, LedgerTransaction::where('type', 'purchase_invoice')->count());
    }

    // ---- pembayaran

    public function test_a_transfer_payment_reduces_the_debt_and_does_not_touch_the_drawer(): void
    {
        $this->receive(10, 50000)->assertCreated();
        $shift = $this->openShift();

        $r = $this->pay(20000)->assertCreated();

        $this->assertSame(30000, $this->balance());
        $this->assertSame(20000, $r->json('applied'));
        $this->assertSame(100000, $shift->expectedCash());
        $this->assertSame('transfer', LedgerTransaction::where('type', 'supplier_payment')->sole()->method);
        $this->assertSame(1, AuditLog::where('action', 'supplier.payment')->count());
        $this->assertSame([], Ledger::supplierDrift());
        $this->assertSame([], Ledger::unbalanced());
    }

    public function test_a_cash_payment_comes_out_of_the_drawer_of_the_payers_open_shift(): void
    {
        $this->receive(10, 50000)->assertCreated();
        $this->pay(20000, ['method' => 'cash'])->assertStatus(422); // belum ada shift
        $this->assertSame(50000, $this->balance());

        $shift = $this->openShift('owner', 100000);
        $this->pay(20000, ['method' => 'cash'])->assertCreated();

        $this->assertSame(80000, $shift->expectedCash(), 'uang keluar dari laci');
        $this->assertSame(30000, $this->balance());
    }

    public function test_only_owner_and_manager_pay_suppliers(): void
    {
        $this->receive(10, 50000)->assertCreated();

        $this->pay(1000, [], null, 'cashier')->assertForbidden();
        $this->pay(1000, [], null, 'stock_clerk')->assertForbidden();
        $this->pay(1000, [], null, 'manager')->assertCreated();
        $this->assertSame(49000, $this->balance());
    }

    public function test_a_payment_is_idempotent_by_client_id(): void
    {
        $this->receive(10, 50000)->assertCreated();

        $this->pay(20000, ['client_id' => 'same'])->assertCreated();
        $this->pay(20000, ['client_id' => 'same'])->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame(30000, $this->balance());
    }

    public function test_paying_more_than_owed_needs_the_explicit_prepayment_flag(): void
    {
        $this->receive(10, 30000)->assertCreated();

        $r = $this->pay(50000)->assertStatus(422);
        $this->assertStringContainsString('30000', $r->json('message'));
        $this->assertSame(30000, $this->balance());

        $ok = $this->pay(50000, ['keep_prepayment' => true])->assertCreated();
        $this->assertSame(30000, $ok->json('applied'));
        $this->assertSame(20000, $ok->json('prepaid_added'));
        $this->assertSame(-20000, $this->balance(), 'toko membayar di muka: pemasok berutang barang');
    }

    public function test_payment_input_is_validated(): void
    {
        $this->receive(10, 30000)->assertCreated();

        foreach ([0, -5] as $amount) {
            $this->pay($amount)->assertStatus(422);
        }
        $this->pay(1000, ['amount' => 10.5])->assertStatus(422);
        $this->pay(1000, ['method' => 'kartu'])->assertStatus(422);
        $this->pay(1000, ['client_id' => 'pakai spasi'])->assertStatus(422);
        $this->assertSame(30000, $this->balance());
    }

    public function test_payments_clear_the_oldest_invoice_first_and_the_open_list_shows_what_remains(): void
    {
        $this->owe($this->maju, 30000, 40);
        $this->owe($this->maju, 20000, 5);
        $this->owe($this->maju, 15000, -3);
        $this->pay(35000)->assertCreated();

        $r = $this->as('stock_clerk')->getJson("/api/suppliers/{$this->maju->id}/open-invoices")->assertOk();

        $this->assertSame(30000, $r->json('balance'));
        $this->assertSame([15000, 15000], array_column($r->json('items'), 'open'));
        $this->assertSame(0, $r->json('prepaid'));
        $this->as('cashier')->getJson("/api/suppliers/{$this->maju->id}/open-invoices")->assertForbidden();
    }

    // ---- retur ke pemasok

    private function returnLines(int $invoiceId, array $lines, array $over = [], string $role = 'owner'): TestResponse
    {
        return $this->as($role)->postJson("/api/purchases/$invoiceId/returns", $over + [
            'client_id' => 'ret-'.++$this->n, 'reason' => 'barang rusak dari pemasok', 'lines' => $lines,
        ]);
    }

    private function lineOf(int $invoiceId): int
    {
        return (int) PurchaseInvoice::findOrFail($invoiceId)->lines()->firstOrFail()->id;
    }

    public function test_returning_goods_reduces_the_debt_and_the_stock(): void
    {
        $id = $this->receive(3, 100)->assertCreated()->json('id');
        $line = $this->lineOf($id);
        $this->assertSame(3, (int) $this->mie->fresh()->stock_qty);

        $r = $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 1]])->assertCreated();

        $this->assertSame(33, $r->json('total'));
        $this->assertSame(67, $this->balance());
        $this->assertSame(2, (int) $this->mie->fresh()->stock_qty);
        $this->assertSame(-1, StockMovement::where('type', 'purchase_return')->sole()->quantity);
        $this->assertSame(1, AuditLog::where('action', 'purchase.returned')->count());
        $this->assertSame([], StockLedger::drift());
        $this->assertSame([], Ledger::supplierDrift());
    }

    public function test_return_amounts_use_cumulative_rounding_so_returning_everything_equals_the_invoice_exactly(): void
    {
        $id = $this->receive(3, 100)->assertCreated()->json('id');
        $line = $this->lineOf($id);

        $amounts = [];
        foreach ([1, 1, 1] as $i) {
            $amounts[] = $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 1]])->assertCreated()->json('total');
        }

        $this->assertSame([33, 33, 34], $amounts);
        $this->assertSame(0, $this->balance());
    }

    public function test_one_cannot_return_more_than_was_received_or_more_than_is_in_stock(): void
    {
        $id = $this->receive(3, 100)->assertCreated()->json('id');
        $line = $this->lineOf($id);

        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 4]])->assertStatus(422);
        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 2]])->assertCreated();
        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 2]])->assertStatus(422); // tinggal 1 yang bisa diretur

        StockLedger::post($this->mie->id, -1, 'sale', 'sale_line:9', now()); // stok tinggal 0
        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 1]])->assertStatus(422);

        $this->assertSame(0, (int) $this->mie->fresh()->stock_qty);
    }

    public function test_one_cannot_return_more_than_was_received_even_when_the_shop_has_plenty_of_stock(): void
    {
        StockLedger::post($this->mie->id, 500, 'adjustment', 'seed:plenty', now()->subYear()); // stok jauh lebih banyak dari yang diterima
        $id = $this->receive(3, 100)->assertCreated()->json('id');
        $line = $this->lineOf($id);

        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 4]])->assertStatus(422);
        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 3]])->assertCreated();
        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 1]])->assertStatus(422); // sudah habis diretur

        $this->assertSame(500, (int) $this->mie->fresh()->stock_qty);
        $this->assertSame(0, $this->balance());
    }

    public function test_a_return_is_idempotent_and_needs_a_reason_and_a_line_of_that_invoice(): void
    {
        $id = $this->receive(3, 100)->assertCreated()->json('id');
        $other = $this->receive(3, 100)->assertCreated()->json('id');
        $line = $this->lineOf($id);

        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 1]], ['client_id' => 'same'])->assertCreated();
        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 1]], ['client_id' => 'same'])->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(5, (int) $this->mie->fresh()->stock_qty, 'dua penerimaan 3 lalu retur 1, hanya satu kali berkurang');

        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 1]], ['reason' => ''])->assertStatus(422);
        $this->returnLines($id, [['purchase_line_id' => $this->lineOf($other), 'qty' => 1]])->assertStatus(422); // baris faktur lain
        $this->returnLines($id, [])->assertStatus(422);
        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 0]])->assertStatus(422);
        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 1]], [], 'cashier')->assertForbidden();
        $this->returnLines($id, [['purchase_line_id' => $line, 'qty' => 1]], [], 'stock_clerk')->assertForbidden();
    }

    public function test_returning_goods_of_an_already_paid_invoice_leaves_the_supplier_owing_credit(): void
    {
        $id = $this->receive(10, 100000)->assertCreated()->json('id');
        $this->pay(100000)->assertCreated();
        $this->assertSame(0, $this->balance());

        $this->returnLines($id, [['purchase_line_id' => $this->lineOf($id), 'qty' => 4]])->assertCreated();

        $this->assertSame(-40000, $this->balance());
        $this->assertSame([], Payables::openInvoices($this->maju->id));
    }

    public function test_a_return_reduces_its_own_invoice_not_the_oldest_one(): void
    {
        $this->owe($this->maju, 30000, 40);
        $id = $this->receive(10, 100000)->assertCreated()->json('id');

        $this->returnLines($id, [['purchase_line_id' => $this->lineOf($id), 'qty' => 5]])->assertCreated();

        $open = Payables::openInvoices($this->maju->id);
        $this->assertSame([30000, 50000], array_column($open, 'open'), 'faktur tertua tetap utuh; yang diretur berkurang');
    }

    public function test_returning_batch_goods_takes_them_out_of_that_batch(): void
    {
        $milk = $this->item('S', 'Susu', tracked: true);
        $expiry = CarbonImmutable::parse(self::TODAY)->addDays(60)->toDateString();
        $id = $this->receive(10, 40000, [], $milk, null, ['expiry_date' => $expiry, 'batch_no' => 'L1'])->assertCreated()->json('id');
        $batch = Batch::sole();
        $this->assertSame(10, BatchLedger::remaining($batch->id));

        $this->returnLines($id, [['purchase_line_id' => $this->lineOf($id), 'qty' => 4]])->assertCreated();

        $this->assertSame(6, BatchLedger::remaining($batch->id));
        $this->assertSame(6, (int) $milk->fresh()->stock_qty);
    }

    // ---- pengaturan pemasok

    public function test_owner_and_manager_set_payment_terms_and_they_are_validated(): void
    {
        $this->as('manager')->patchJson("/api/suppliers/{$this->maju->id}", ['terms_days' => 21])->assertOk()->assertJsonPath('terms_days', 21);
        $this->as('owner')->postJson('/api/suppliers', ['name' => 'Baru', 'terms_days' => 7])->assertCreated()->assertJsonPath('terms_days', 7);
        $this->as('owner')->patchJson("/api/suppliers/{$this->maju->id}", ['terms_days' => 400])->assertStatus(422);
        $this->as('owner')->patchJson("/api/suppliers/{$this->maju->id}", ['terms_days' => -1])->assertStatus(422);
        $this->as('owner')->patchJson("/api/suppliers/{$this->maju->id}", ['terms_days' => null])->assertOk()->assertJsonPath('terms_days', null);
        $this->as('cashier')->patchJson("/api/suppliers/{$this->maju->id}", ['terms_days' => 3])->assertForbidden();
        $this->as('stock_clerk')->patchJson("/api/suppliers/{$this->maju->id}", ['terms_days' => 3])->assertForbidden();
    }

    // ---- umur utang

    public function test_the_ageing_boundaries_are_exact(): void
    {
        $cases = [[-3, 'current'], [0, 'current'], [1, 'd1_7'], [7, 'd1_7'], [8, 'd8_30'], [30, 'd8_30'], [31, 'd31_plus']];
        foreach ($cases as [$days, $bucket]) {
            $s = Supplier::create(['name' => "S$days"]);
            $this->owe($s, 10000, $days);
            $row = collect($this->as('owner')->getJson('/api/payables')->assertOk()->json('suppliers'))->firstWhere('supplier_id', $s->id);

            $expected = ['current' => 0, 'd1_7' => 0, 'd8_30' => 0, 'd31_plus' => 0];
            $expected[$bucket] = 10000;
            $this->assertSame($expected, $row['buckets'], "telat $days hari");
        }
    }

    public function test_the_overview_adds_up_and_reports_prepayments_separately_and_clerks_may_read_it(): void
    {
        $a = Supplier::create(['name' => 'A']);
        $b = Supplier::create(['name' => 'B']);
        $c = Supplier::create(['name' => 'C']);
        $this->owe($a, 10000, -5);
        $this->owe($a, 20000, 3);
        $this->owe($b, 30000, 20);
        $this->owe($b, 40000, 60);
        Payables::payment($c->id, 7000, 'sp:x', now(), 'transfer', null); // bayar di muka

        $r = $this->as('stock_clerk')->getJson('/api/payables')->assertOk()->json();

        $this->assertSame(['current' => 10000, 'd1_7' => 20000, 'd8_30' => 30000, 'd31_plus' => 40000], $r['totals']['buckets']);
        $this->assertSame(100000, $r['totals']['payable']);
        $this->assertSame(90000, $r['totals']['overdue']);
        $this->assertSame(7000, $r['totals']['prepaid']);
        $this->assertSame(['B', 'A'], array_column($r['suppliers'], 'name'), 'paling banyak menunggak dulu; pemasok bersaldo di muka tidak termasuk');
        $this->as('cashier')->getJson('/api/payables')->assertForbidden();
    }

    public function test_as_of_moves_the_buckets_and_must_be_a_valid_date(): void
    {
        $this->owe($this->maju, 10000, 0);

        $later = collect($this->as('owner')->getJson('/api/payables?as_of=2027-01-15')->json('suppliers'))->firstWhere('supplier_id', $this->maju->id);
        $this->assertSame(10000, $later['buckets']['d8_30']);
        $this->assertSame(15, $later['days_overdue']);
        $this->as('owner')->getJson('/api/payables?as_of=bukan-tanggal')->assertStatus(422);
    }

    // ---- rekening koran dan invarian

    public function test_the_statement_explains_the_balance_with_a_running_total(): void
    {
        $id = $this->receive(10, 100000)->assertCreated()->json('id');
        $this->pay(30000)->assertCreated();
        $this->returnLines($id, [['purchase_line_id' => $this->lineOf($id), 'qty' => 2]])->assertCreated();

        $r = $this->as('manager')->getJson("/api/suppliers/{$this->maju->id}/ledger")->assertOk();

        $this->assertSame(['purchase_invoice', 'supplier_payment', 'purchase_return'], array_column($r->json('rows'), 'type'));
        $this->assertSame([100000, 70000, 50000], array_column($r->json('rows'), 'balance'));
        $this->assertSame(50000, $r->json('balance'));
        $this->assertTrue($r->json('explained'));
        $this->as('stock_clerk')->getJson("/api/suppliers/{$this->maju->id}/ledger")->assertForbidden();
    }

    public function test_ledger_check_also_catches_a_tampered_supplier_balance(): void
    {
        $this->receive(10, 50000)->assertCreated();
        $this->artisan('tokoin:ledger-check')->assertExitCode(0);

        DB::table('suppliers')->where('id', $this->maju->id)->update(['balance' => 1]);

        $this->artisan('tokoin:ledger-check')->expectsOutputToContain("Pemasok {$this->maju->id}")->assertExitCode(1);
    }

    public function test_open_debt_always_equals_the_positive_part_of_the_balance_over_random_histories(): void
    {
        mt_srand(555);
        $s = Supplier::create(['name' => 'Acak']);
        $t = CarbonImmutable::parse('2026-11-01 03:00:00');
        $invoices = [];
        for ($i = 0; $i < 400; $i++) {
            $amount = mt_rand(1, 90000);
            $at = $t->addMinutes($i);
            switch (mt_rand(0, 3)) {
                case 0:
                case 1:
                    $id = $i + 1000;
                    Payables::invoice($s->id, $amount, "purchase:$id", $at, $at->addDays(mt_rand(1, 30))->toDateString());
                    $invoices[$id] = $amount;
                    break;
                case 2:
                    Payables::payment($s->id, $amount, "sp:$i", $at, 'transfer', null);
                    break;
                case 3:
                    if ($invoices) {
                        $id = array_keys($invoices)[mt_rand(0, count($invoices) - 1)];
                        Payables::purchaseReturn($s->id, $id, min($amount, $invoices[$id]), "$id:$i", $at);
                    }
                    break;
            }
            $balance = Payables::balance($s->id);
            $open = array_sum(array_column(Payables::openInvoices($s->id), 'open'));
            $this->assertSame(max(0, $balance), $open, "langkah $i");
        }

        $this->assertSame([], Ledger::unbalanced());
        $this->assertSame([], Ledger::supplierDrift());
        $this->assertSame(Payables::balance($s->id), (int) $s->fresh()->balance);
    }
}
