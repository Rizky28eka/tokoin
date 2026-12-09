<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Support\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class CustomerTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([Role::Owner, Role::Manager, Role::Cashier, Role::StockClerk] as $role) {
            [, $this->tokens[$role->value]] = $this->signIn($role);
        }
    }

    private function as(string $role): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokens[$role]);
    }

    private function make(string $name = 'Bu Sari', ?string $phone = '628123456789'): int
    {
        return (int) $this->as('owner')->postJson('/api/customers', ['name' => $name, 'phone' => $phone])->assertCreated()->json('id');
    }

    public function test_owner_and_manager_create_customers_and_it_is_audited(): void
    {
        $id = $this->make();
        $this->as('manager')->postJson('/api/customers', ['name' => 'Pak Budi'])->assertCreated();

        $c = Customer::find($id);
        $this->assertSame(0, (int) $c->balance);
        $this->assertTrue($c->is_active);
        $this->assertSame(2, AuditLog::where('action', 'customer.created')->count());
    }

    public function test_input_is_validated_and_phone_numbers_are_unique(): void
    {
        $this->make('A', '628111111111');

        $this->as('owner')->postJson('/api/customers', ['name' => 'B', 'phone' => '628111111111'])->assertStatus(422);
        $this->as('owner')->postJson('/api/customers', ['name' => 'B', 'phone' => '08123'])->assertStatus(422);
        $this->as('owner')->postJson('/api/customers', ['name' => ''])->assertStatus(422);
        $this->as('owner')->postJson('/api/customers', ['name' => str_repeat('x', 101)])->assertStatus(422);
        $this->as('owner')->postJson('/api/customers', ['name' => 'Tanpa Telepon'])->assertCreated();
        $this->as('owner')->postJson('/api/customers', ['name' => 'Tanpa Telepon Juga'])->assertCreated();
        $this->assertSame(3, Customer::count());
    }

    public function test_sellers_see_customers_with_their_balance_and_stock_clerks_do_not(): void
    {
        $id = $this->make();
        Ledger::charge($id, 25000, 'sale:1', now());

        $this->as('cashier')->getJson('/api/customers')->assertOk()->assertJsonPath('data.0.balance', 25000)->assertJsonPath('data.0.name', 'Bu Sari');
        $this->as('stock_clerk')->getJson('/api/customers')->assertForbidden();
        $this->as('cashier')->postJson('/api/customers', ['name' => 'X'])->assertForbidden();
    }

    public function test_a_customer_can_be_edited_but_the_balance_cannot(): void
    {
        $id = $this->make();

        $this->as('manager')->patchJson("/api/customers/$id", ['name' => 'Bu Sari Wati', 'notes' => 'langganan'])->assertOk()->assertJsonPath('name', 'Bu Sari Wati');
        $this->as('owner')->patchJson("/api/customers/$id", ['balance' => 999999])->assertOk();

        $this->assertSame(0, (int) Customer::find($id)->balance, 'saldo hanya berubah lewat buku besar');
    }

    public function test_a_customer_with_a_balance_cannot_be_deactivated(): void
    {
        $id = $this->make();
        Ledger::charge($id, 5000, 'sale:1', now());

        $this->as('owner')->patchJson("/api/customers/$id", ['is_active' => false])->assertStatus(422);
        Ledger::payment($id, 5000, 'pay:1', now());
        $this->as('owner')->patchJson("/api/customers/$id", ['is_active' => false])->assertOk();
        $this->assertFalse(Customer::find($id)->is_active);
    }

    public function test_opening_balance_is_owner_only_once_and_positive(): void
    {
        $id = $this->make();

        $this->as('manager')->postJson("/api/customers/$id/opening-balance", ['amount' => 100000])->assertForbidden();
        $this->as('owner')->postJson("/api/customers/$id/opening-balance", ['amount' => 0])->assertStatus(422);
        $this->as('owner')->postJson("/api/customers/$id/opening-balance", ['amount' => -5])->assertStatus(422);
        $this->as('owner')->postJson("/api/customers/$id/opening-balance", ['amount' => 1.5])->assertStatus(422);
        $this->as('owner')->postJson("/api/customers/$id/opening-balance", ['amount' => 100000, 'note' => 'buku catatan lama'])->assertCreated()->assertJsonPath('balance', 100000);
        $this->as('owner')->postJson("/api/customers/$id/opening-balance", ['amount' => 5000])->assertStatus(422);

        $this->assertSame(100000, (int) Customer::find($id)->balance);
        $log = AuditLog::where('action', 'customer.opening_balance')->sole();
        $this->assertSame(100000, $log->meta['amount']);
    }

    public function test_the_statement_is_for_owner_and_manager_and_explains_the_balance(): void
    {
        $id = $this->make();
        Ledger::opening($id, 100000, "open:$id", now()->subDays(2));
        Ledger::charge($id, 30000, 'sale:1', now()->subDay());
        Ledger::payment($id, 40000, 'pay:1', now());

        $r = $this->as('manager')->getJson("/api/customers/$id/ledger")->assertOk();

        $this->assertSame([100000, 130000, 90000], array_column($r->json('rows'), 'balance'));
        $this->assertSame(90000, $r->json('balance'));
        $this->assertTrue($r->json('explained'));
        $this->as('cashier')->getJson("/api/customers/$id/ledger")->assertForbidden();
    }
}
