<?php

namespace Tests\Feature\Console;

use App\Models\Customer;
use App\Models\LedgerTransaction;
use App\Support\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LedgerCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_clean_ledger_passes(): void
    {
        $c = Customer::create(['name' => 'Bu Sari']);
        Ledger::charge($c->id, 10000, 'sale:1', now());
        Ledger::payment($c->id, 4000, 'pay:1', now());

        $this->artisan('tokoin:ledger-check')->expectsOutputToContain('konsisten')->assertExitCode(0);
    }

    public function test_a_tampered_balance_fails_and_names_the_customer(): void
    {
        $c = Customer::create(['name' => 'Bu Sari']);
        Ledger::charge($c->id, 10000, 'sale:1', now());
        DB::table('customers')->where('id', $c->id)->update(['balance' => 1]);

        $this->artisan('tokoin:ledger-check')->expectsOutputToContain("Pelanggan {$c->id}")->assertExitCode(1);
    }

    public function test_an_unbalanced_transaction_fails(): void
    {
        $c = Customer::create(['name' => 'Bu Sari']);
        Ledger::charge($c->id, 10000, 'sale:1', now());
        $tx = LedgerTransaction::first();
        DB::table('ledger_entries')->insert(['ledger_transaction_id' => $tx->id, 'account' => Ledger::CASH, 'customer_id' => null, 'debit' => 5, 'credit' => 0]);

        $this->artisan('tokoin:ledger-check')->expectsOutputToContain("Transaksi {$tx->id}")->assertExitCode(1);
    }
}
