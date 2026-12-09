<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Setting;
use App\Support\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

/** Umur piutang dihitung dari JATUH TEMPO (bukan tanggal penjualan), atas utang terbuka setelah pembayaran dialokasikan ke yang tertua. */
class ReceivablesTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private const TODAY = '2026-12-31';

    private array $tokens = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::TODAY.' 03:00:00');
        foreach ([Role::Owner, Role::Manager, Role::Cashier, Role::StockClerk] as $role) {
            [, $this->tokens[$role->value]] = $this->signIn($role);
        }
        Setting::updateOrCreate(['key' => 'shop_name'], ['value' => 'Toko Bu Tini']);
    }

    private function as(string $role): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokens[$role]);
    }

    private function customer(string $name, ?string $phone = '628111222333'): Customer
    {
        return Customer::create(['name' => $name, 'phone' => $phone]);
    }

    /** Utang `$amount` yang jatuh tempo `$daysOverdue` hari sebelum hari ini (negatif = belum jatuh tempo). */
    private function owe(Customer $c, int $amount, int $daysOverdue): void
    {
        $due = CarbonImmutable::parse(self::TODAY)->subDays($daysOverdue);
        Ledger::charge($c->id, $amount, 'sale:r'.++$this->n, $due->subDays(7)->setTime(3, 0), dueDate: $due->toDateString());
    }

    private function report(string $query = '', string $role = 'owner'): TestResponse
    {
        return $this->as($role)->getJson('/api/receivables'.$query);
    }

    private function row(array $report, Customer $c): ?array
    {
        return collect($report['customers'])->firstWhere('customer_id', $c->id);
    }

    // ---- bucket

    public function test_the_bucket_boundaries_are_exact(): void
    {
        $cases = [
            ['belum jatuh tempo', -3, 'current'],
            ['jatuh tempo hari ini', 0, 'current'],
            ['telat 1 hari', 1, 'd1_7'],
            ['telat 7 hari', 7, 'd1_7'],
            ['telat 8 hari', 8, 'd8_30'],
            ['telat 30 hari', 30, 'd8_30'],
            ['telat 31 hari', 31, 'd31_plus'],
            ['telat 400 hari', 400, 'd31_plus'],
        ];
        foreach ($cases as [$name, $days, $bucket]) {
            $c = $this->customer($name, null);
            $this->owe($c, 10000, $days);
            $row = $this->row($this->report()->assertOk()->json(), $c);

            $expected = ['current' => 0, 'd1_7' => 0, 'd8_30' => 0, 'd31_plus' => 0];
            $expected[$bucket] = 10000;
            $this->assertSame($expected, $row['buckets'], $name);
        }
    }

    public function test_the_overview_adds_up_to_the_total_owed(): void
    {
        $a = $this->customer('A', null);
        $b = $this->customer('B', null);
        $this->owe($a, 10000, -5);
        $this->owe($a, 20000, 3);
        $this->owe($b, 30000, 20);
        $this->owe($b, 40000, 60);

        $r = $this->report()->assertOk()->json();

        $this->assertSame(['current' => 10000, 'd1_7' => 20000, 'd8_30' => 30000, 'd31_plus' => 40000], $r['totals']['buckets']);
        $this->assertSame(100000, $r['totals']['receivable']);
        $this->assertSame(90000, $r['totals']['overdue']);
        $this->assertSame(array_sum($r['totals']['buckets']), $r['totals']['receivable']);
        $this->assertSame(2, $r['totals']['customers']);
    }

    public function test_payments_clear_the_oldest_debt_first_so_only_what_remains_is_aged(): void
    {
        $c = $this->customer('Bayar', null);
        $this->owe($c, 30000, 40); // tertua, >30
        $this->owe($c, 20000, 10); // 8-30
        $this->owe($c, 15000, 2);  // 1-7
        Ledger::payment($c->id, 40000, 'pay:1', now());

        $row = $this->row($this->report()->json(), $c);

        $this->assertSame(['current' => 0, 'd1_7' => 15000, 'd8_30' => 10000, 'd31_plus' => 0], $row['buckets']);
        $this->assertSame(25000, $row['balance']);
        $this->assertSame(10, $row['days_overdue'], 'telat dihitung dari utang tertua yang MASIH terbuka');
    }

    public function test_voided_debts_and_store_credit_are_not_receivables(): void
    {
        $voided = $this->customer('Batal', null);
        $this->owe($voided, 50000, 40);
        Ledger::reverseCharge($voided->id, 50000, 'sale:r'.$this->n, now());
        $credit = $this->customer('Kredit', null);
        Ledger::payment($credit->id, 7000, 'pay:c', now());
        $debtor = $this->customer('Utang', null);
        $this->owe($debtor, 12000, 1);

        $r = $this->report()->json();

        $this->assertNull($this->row($r, $voided));
        $this->assertNull($this->row($r, $credit));
        $this->assertSame(12000, $r['totals']['receivable']);
        $this->assertSame(7000, $r['totals']['store_credit'], 'kewajiban toko dilaporkan terpisah, tidak mengurangi piutang');
    }

    public function test_customers_are_sorted_by_overdue_amount_and_inactive_debtors_are_still_listed(): void
    {
        $small = $this->customer('Kecil', null);
        $big = $this->customer('Besar', null);
        $fine = $this->customer('Lancar', null);
        $this->owe($small, 5000, 3);
        $this->owe($big, 90000, 45);
        $this->owe($fine, 99000, -2);
        $big->forceFill(['is_active' => false])->save();

        $names = array_column($this->report()->json('customers'), 'name');

        $this->assertSame(['Besar', 'Kecil', 'Lancar'], $names);
    }

    public function test_as_of_moves_the_buckets_and_must_be_a_valid_date(): void
    {
        $c = $this->customer('Waktu', null);
        $this->owe($c, 10000, 0); // jatuh tempo 31 Des

        $today = $this->row($this->report()->json(), $c);
        $this->assertSame(10000, $today['buckets']['current']);

        $later = $this->row($this->report('?as_of=2027-01-15')->json(), $c); // 15 hari setelahnya
        $this->assertSame(10000, $later['buckets']['d8_30']);
        $this->assertSame(15, $later['days_overdue']);

        $this->report('?as_of=bukan-tanggal')->assertStatus(422);
    }

    // ---- pengingat WhatsApp

    public function test_an_overdue_customer_gets_a_ready_message_and_a_whatsapp_link(): void
    {
        $c = $this->customer('Bu Sari', '628123456789');
        $this->owe($c, 25000, 12);
        $this->owe($c, 10000, 2);

        $row = $this->row($this->report()->json(), $c);

        $this->assertSame(35000, $row['overdue']);
        $this->assertStringContainsString('Bu Sari', $row['message']);
        $this->assertStringContainsString('Rp 35.000', $row['message']);
        $this->assertStringContainsString('Toko Bu Tini', $row['message']);
        $this->assertStringContainsString('19/12/2026', $row['message'], 'jatuh tempo tertua (12 hari sebelum 31 Des)');
        $this->assertFalse($row['phone_missing']);
        $this->assertSame('https://wa.me/628123456789?text='.rawurlencode($row['message']), $row['whatsapp_url']);
    }

    public function test_a_customer_without_a_phone_is_marked_not_silently_skipped(): void
    {
        $c = $this->customer('Tanpa Telepon', null);
        $this->owe($c, 25000, 12);

        $r = $this->report()->json();
        $row = $this->row($r, $c);

        $this->assertTrue($row['phone_missing']);
        $this->assertNull($row['whatsapp_url']);
        $this->assertNotNull($row['message'], 'pesan tetap disediakan agar bisa disalin');
        $this->assertSame(1, $r['totals']['overdue_without_phone']);
    }

    public function test_customers_who_are_not_overdue_get_no_reminder(): void
    {
        $c = $this->customer('Lancar', '628123456780');
        $this->owe($c, 25000, -3);

        $row = $this->row($this->report()->json(), $c);

        $this->assertNull($row['message']);
        $this->assertNull($row['whatsapp_url']);
        $this->assertFalse($row['phone_missing'], 'tidak ada yang perlu diingatkan, jadi telepon kosong bukan masalah');

        $noPhone = $this->customer('Lancar Tanpa Telepon', null);
        $this->owe($noPhone, 5000, -3);
        $r = $this->report()->json();
        $this->assertFalse($this->row($r, $noPhone)['phone_missing']);
        $this->assertSame(0, $r['totals']['overdue_without_phone']);
    }

    public function test_the_owner_can_customise_the_message_and_it_is_validated(): void
    {
        $c = $this->customer('Pak Budi', '628123456781');
        $this->owe($c, 8000, 9);

        $this->as('owner')->putJson('/api/settings', ['reminder_template' => 'Yth {nama}, tagihan {jumlah} dari {toko} jatuh tempo {jatuh_tempo}. {tidak_dikenal}'])->assertOk();
        $msg = $this->row($this->report()->json(), $c)['message'];

        $this->assertSame('Yth Pak Budi, tagihan Rp 8.000 dari Toko Bu Tini jatuh tempo 22/12/2026. {tidak_dikenal}', $msg);
        $this->as('owner')->putJson('/api/settings', ['reminder_template' => str_repeat('x', 501)])->assertStatus(422);
        $this->as('manager')->putJson('/api/settings', ['reminder_template' => 'x'])->assertForbidden();
    }

    // ---- tandai terkirim

    public function test_marking_a_reminder_as_sent_is_recorded_and_visible_in_the_report(): void
    {
        $c = $this->customer('Bu Sari', '628123456789');
        $this->owe($c, 25000, 12);

        $this->as('manager')->postJson("/api/customers/{$c->id}/reminders")->assertOk();

        $row = $this->row($this->report()->json(), $c);
        $this->assertSame('2026-12-31', substr($row['last_reminded_at'], 0, 10));
        $log = AuditLog::where('action', 'customer.reminded')->sole();
        $this->assertSame(25000, $log->meta['overdue']);
        $this->as('cashier')->postJson("/api/customers/{$c->id}/reminders")->assertForbidden();
    }

    public function test_only_customers_with_overdue_debt_can_be_marked_reminded(): void
    {
        $fine = $this->customer('Lancar', '628123456780');
        $this->owe($fine, 1000, -1);
        $none = $this->customer('Tanpa Utang', '628123456782');

        $this->as('owner')->postJson("/api/customers/{$fine->id}/reminders")->assertStatus(422);
        $this->as('owner')->postJson("/api/customers/{$none->id}/reminders")->assertStatus(422);
        $this->assertSame(0, AuditLog::where('action', 'customer.reminded')->count());
    }

    // ---- hak akses dan invarian

    public function test_only_owner_and_manager_see_receivables(): void
    {
        $this->report('', 'owner')->assertOk();
        $this->report('', 'manager')->assertOk();
        $this->report('', 'cashier')->assertForbidden();
        $this->report('', 'stock_clerk')->assertForbidden();
    }

    public function test_over_a_random_history_the_buckets_always_add_up_to_what_customers_owe(): void
    {
        mt_srand(2027);
        $customers = [];
        foreach (range(1, 5) as $i) {
            $customers[] = $this->customer("R$i", null);
        }
        $charges = [];
        for ($i = 0; $i < 300; $i++) {
            $c = $customers[mt_rand(0, 4)];
            $amount = mt_rand(1, 60000);
            $at = CarbonImmutable::parse('2026-10-01 03:00:00')->addHours($i);
            match (mt_rand(0, 3)) {
                0, 1 => Ledger::charge($c->id, $amount, "s$i", $at, dueDate: CarbonImmutable::parse(self::TODAY)->subDays(mt_rand(-10, 90))->toDateString()),
                2 => Ledger::payment($c->id, $amount, "p$i", $at),
                3 => Ledger::writeOff($c->id, $amount, "w$i", $at),
            };
        }

        $r = $this->report()->json();

        $debt = (int) Customer::where('balance', '>', 0)->sum('balance');
        $this->assertSame($debt, $r['totals']['receivable']);
        $this->assertSame($debt, array_sum($r['totals']['buckets']));
        foreach ($r['customers'] as $row) {
            $this->assertSame($row['balance'], array_sum($row['buckets']), "pelanggan {$row['customer_id']}");
        }
        $this->assertSame((int) Customer::where('balance', '<', 0)->sum('balance') * -1, $r['totals']['store_credit']);
    }
}
