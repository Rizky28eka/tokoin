<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Support\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

/**
 * Buku besar berpasangan (debit = kredit) untuk piutang pelanggan. Saldo pelanggan = jumlah (debit - kredit) akun piutangnya;
 * positif = pelanggan berutang ke toko, negatif = toko berutang ke pelanggan.
 */
class LedgerTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function customer(string $name = 'Bu Sari'): Customer
    {
        return Customer::create(['name' => $name]);
    }

    private function at(int $minutes = 0): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-09 08:00:00')->addMinutes($minutes);
    }

    private function ref(): string
    {
        return 'r'.++$this->n;
    }

    private function balance(Customer $c): int
    {
        return (int) $c->fresh()->balance;
    }

    // ---- bentuk transaksi

    public function test_a_charge_makes_the_customer_owe_and_the_transaction_balances(): void
    {
        $c = $this->customer();

        $this->assertTrue(Ledger::charge($c->id, 25000, 'sale:1', $this->at()));

        $this->assertSame(25000, $this->balance($c));
        $tx = LedgerTransaction::sole();
        $this->assertSame('charge', $tx->type);
        $this->assertSame(2, $tx->entries()->count());
        $this->assertSame((int) $tx->entries()->sum('debit'), (int) $tx->entries()->sum('credit'));
        $this->assertSame(25000, (int) LedgerEntry::where('account', Ledger::RECEIVABLE)->where('customer_id', $c->id)->sum('debit'));
    }

    public function test_payments_write_offs_and_opening_balances_move_the_balance_the_right_way(): void
    {
        $c = $this->customer();
        Ledger::opening($c->id, 100000, 'open:'.$c->id, $this->at());
        Ledger::charge($c->id, 30000, 'sale:1', $this->at(1));
        Ledger::payment($c->id, 50000, 'pay:1', $this->at(2));
        Ledger::writeOff($c->id, 20000, 'wo:1', $this->at(3));

        $this->assertSame(100000 + 30000 - 50000 - 20000, $this->balance($c));
        $this->assertSame([], Ledger::unbalanced());
        $this->assertSame([], Ledger::drift());
    }

    public function test_overpaying_leaves_a_negative_balance_the_shop_owes_the_customer(): void
    {
        $c = $this->customer();
        Ledger::charge($c->id, 10000, 'sale:1', $this->at());
        Ledger::payment($c->id, 15000, 'pay:1', $this->at(1));

        $this->assertSame(-5000, $this->balance($c));
    }

    // ---- penolakan

    public function test_an_unbalanced_or_malformed_transaction_is_refused_and_writes_nothing(): void
    {
        $c = $this->customer();
        $bad = [
            'unbalanced' => [['account' => Ledger::RECEIVABLE, 'customer_id' => $c->id, 'debit' => 100], ['account' => Ledger::SALES, 'credit' => 90]],
            'both sides on one line' => [['account' => Ledger::RECEIVABLE, 'customer_id' => $c->id, 'debit' => 100, 'credit' => 100], ['account' => Ledger::SALES, 'credit' => 100, 'debit' => 100]],
            'negative' => [['account' => Ledger::RECEIVABLE, 'customer_id' => $c->id, 'debit' => -100], ['account' => Ledger::SALES, 'credit' => -100]],
            'all zero' => [['account' => Ledger::RECEIVABLE, 'customer_id' => $c->id, 'debit' => 0], ['account' => Ledger::SALES, 'credit' => 0]],
            'receivable without customer' => [['account' => Ledger::RECEIVABLE, 'debit' => 100], ['account' => Ledger::SALES, 'credit' => 100]],
            'customer on a non-receivable account' => [['account' => Ledger::RECEIVABLE, 'customer_id' => $c->id, 'debit' => 100], ['account' => Ledger::SALES, 'customer_id' => $c->id, 'credit' => 100]],
            'unknown account' => [['account' => 'misteri', 'debit' => 100], ['account' => Ledger::SALES, 'credit' => 100]],
            'unknown customer' => [['account' => Ledger::RECEIVABLE, 'customer_id' => 9999, 'debit' => 100], ['account' => Ledger::SALES, 'credit' => 100]],
            'fractional rupiah' => [['account' => Ledger::RECEIVABLE, 'customer_id' => $c->id, 'debit' => 100.5], ['account' => Ledger::SALES, 'credit' => 100.5]],
            'no lines' => [],
            'one line' => [['account' => Ledger::SALES, 'credit' => 100]],
        ];

        foreach ($bad as $name => $lines) {
            try {
                Ledger::post('charge', $this->ref(), $lines, $this->at());
                $this->fail("seharusnya ditolak: $name");
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }

        $this->assertSame(0, LedgerTransaction::count());
        $this->assertSame(0, LedgerEntry::count());
        $this->assertSame(0, $this->balance($c));
    }

    public function test_amounts_must_be_positive_whole_rupiah(): void
    {
        $c = $this->customer();

        foreach ([0, -5] as $amount) {
            try {
                Ledger::charge($c->id, $amount, $this->ref(), $this->at());
                $this->fail('jumlah tidak sah diterima');
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(0, LedgerTransaction::count());
    }

    // ---- idempotensi dan sifat hanya-tambah

    public function test_posting_the_same_type_and_ref_twice_changes_nothing(): void
    {
        $c = $this->customer();

        $this->assertTrue(Ledger::charge($c->id, 10000, 'sale:7', $this->at()));
        $this->assertFalse(Ledger::charge($c->id, 10000, 'sale:7', $this->at(5)));
        $this->assertFalse(Ledger::charge($c->id, 99999, 'sale:7', $this->at(9)), 'jumlah lain pada rujukan yang sama tetap tidak masuk');

        $this->assertSame(10000, $this->balance($c));
        $this->assertSame(1, LedgerTransaction::count());
        $this->assertTrue(Ledger::payment($c->id, 10000, 'sale:7', $this->at(10)), 'jenis lain dengan rujukan sama adalah transaksi lain');
    }

    public function test_entries_and_transactions_are_append_only(): void
    {
        $c = $this->customer();
        Ledger::charge($c->id, 10000, 'sale:1', $this->at());

        foreach ([
            fn () => LedgerEntry::first()->update(['debit' => 1]),
            fn () => LedgerEntry::first()->delete(),
            fn () => LedgerTransaction::first()->update(['note' => 'x']),
            fn () => LedgerTransaction::first()->delete(),
        ] as $mutation) {
            try {
                $mutation();
                $this->fail('buku besar berhasil diubah');
            } catch (LogicException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(10000, $this->balance($c));
    }

    // ---- laporan dan pemeriksaan

    public function test_the_statement_has_a_running_balance_in_event_order_and_is_explained(): void
    {
        $c = $this->customer();
        Ledger::charge($c->id, 30000, 'sale:1', $this->at(10));
        Ledger::payment($c->id, 10000, 'pay:1', $this->at(30));
        Ledger::opening($c->id, 5000, 'open:1', $this->at(0)); // diposting belakangan, tetapi kejadiannya paling awal

        $s = Ledger::statement($c->id);

        $this->assertSame(['opening_balance', 'charge', 'payment'], array_column($s['rows'], 'type'));
        $this->assertSame([5000, 35000, 25000], array_column($s['rows'], 'balance'));
        $this->assertSame(25000, $s['balance']);
        $this->assertTrue($s['explained']);
    }

    public function test_drift_finds_a_tampered_balance_and_unbalanced_finds_a_broken_transaction(): void
    {
        $c = $this->customer();
        Ledger::charge($c->id, 10000, 'sale:1', $this->at());
        $this->assertSame([], Ledger::drift());
        $this->assertSame([], Ledger::unbalanced());

        DB::table('customers')->where('id', $c->id)->update(['balance' => 1]);
        $this->assertSame([$c->id => ['stored' => 1, 'ledger' => 10000]], Ledger::drift());
        DB::table('customers')->where('id', $c->id)->update(['balance' => 10000]);

        $tx = LedgerTransaction::first();
        DB::table('ledger_entries')->insert(['ledger_transaction_id' => $tx->id, 'account' => Ledger::CASH, 'customer_id' => null, 'debit' => 7, 'credit' => 0]);
        $this->assertSame([$tx->id => ['debit' => 10007, 'credit' => 10000]], Ledger::unbalanced());
    }

    public function test_the_trial_balance_of_the_whole_ledger_always_matches(): void
    {
        $a = $this->customer('A');
        $b = $this->customer('B');
        Ledger::charge($a->id, 12345, 's1', $this->at());
        Ledger::payment($b->id, 999, 'p1', $this->at(1));
        Ledger::writeOff($a->id, 45, 'w1', $this->at(2));

        $t = Ledger::trialBalance();

        $this->assertSame($t['debit'], $t['credit']);
        $this->assertGreaterThan(0, $t['debit']);
    }

    // ---- sifat acak

    public function test_over_a_random_history_every_transaction_balances_and_every_balance_is_explained_by_an_independent_model(): void
    {
        mt_srand(4242);
        $customers = [];
        $model = [];
        for ($i = 0; $i < 6; $i++) {
            $c = $this->customer("P$i");
            $customers[] = $c->id;
            $model[$c->id] = 0;
        }

        $applied = 0;
        $clock = 0;
        for ($step = 0; $step < 400; $step++) {
            $id = $customers[mt_rand(0, count($customers) - 1)];
            $amount = mt_rand(1, 500000);
            $kind = ['charge', 'payment', 'writeOff', 'opening'][mt_rand(0, 3)];
            $ref = ($kind === 'opening') ? "open:$id" : "$kind:$step";
            $dupe = mt_rand(0, 9) === 0; // sebagian operasi dikirim dua kali

            $wrote = Ledger::{$kind}($id, $amount, $ref, $this->at($clock += mt_rand(0, 3)));
            if ($wrote) {
                $model[$id] += in_array($kind, ['charge', 'opening'], true) ? $amount : -$amount;
                $applied++;
            }
            if ($dupe) {
                $this->assertFalse(Ledger::{$kind}($id, $amount, $ref, $this->at($clock)), 'pengulangan tidak boleh menulis');
            }
        }

        $this->assertGreaterThan(300, $applied);
        $this->assertSame([], Ledger::unbalanced(), 'tiap transaksi: debit = kredit');
        $this->assertSame([], Ledger::drift(), 'saldo tersimpan = jumlah entri');
        $t = Ledger::trialBalance();
        $this->assertSame($t['debit'], $t['credit']);
        foreach ($model as $id => $expected) {
            $this->assertSame($expected, $this->balance(Customer::find($id)), "saldo pelanggan $id menurut model independen");
            $this->assertSame($expected, Ledger::balance($id));
            $s = Ledger::statement($id);
            $this->assertTrue($s['explained']);
            $this->assertSame($expected, $s['balance']);
        }
        $this->assertSame(array_sum($model), (int) Customer::sum('balance'), 'total piutang = jumlah saldo pelanggan');
    }
}
