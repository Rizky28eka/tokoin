<?php

namespace Tests\Feature;

use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

/**
 * Setiap endpoint dicoba oleh setiap peran. Peran yang tidak berhak harus 403 dari server;
 * peran yang berhak tidak boleh 401/403. Tambahkan baris di sini setiap menambah endpoint.
 */
class RoleMatrixTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private const ALL = [Role::Owner, Role::Manager, Role::Cashier, Role::StockClerk];

    private const SELLERS = [Role::Owner, Role::Manager, Role::Cashier];

    private const OWNER_MANAGER = [Role::Owner, Role::Manager];

    private const STOCK_ROLES = [Role::Owner, Role::Manager, Role::StockClerk];

    private const OWNER_ONLY = [Role::Owner];

    /** @return array<string, array{0: string, 1: string, 2: array, 3: list<Role>}> */
    public static function endpoints(): array
    {
        return [
            'GET me' => ['GET', '/api/me', [], self::ALL],
            'GET settings' => ['GET', '/api/settings', [], self::ALL],
            'PUT settings' => ['PUT', '/api/settings', ['shop_name' => 'Toko Bu Tini'], self::OWNER_ONLY],
            'GET users' => ['GET', '/api/users', [], self::OWNER_ONLY],
            'POST users' => ['POST', '/api/users', ['name' => 'Budi', 'username' => 'budi', 'pin' => '1234', 'role' => 'cashier'], self::OWNER_ONLY],
            'PATCH users' => ['PATCH', '/api/users/1', ['name' => 'Baru'], self::OWNER_ONLY],
            'GET devices' => ['GET', '/api/devices', [], self::OWNER_ONLY],
            'POST devices' => ['POST', '/api/devices', ['name' => 'HP', 'code' => 'Z9'], self::OWNER_ONLY],
            'POST devices revoke' => ['POST', '/api/devices/999/revoke', [], self::OWNER_ONLY],
            'POST sync' => ['POST', '/api/sync', [], self::SELLERS],
            'GET shifts' => ['GET', '/api/shifts', [], self::OWNER_MANAGER],
            'GET shift' => ['GET', '/api/shifts/999', [], self::OWNER_MANAGER],
            'POST approvals' => ['POST', '/api/approvals', [], self::SELLERS],
            'GET sales lookup' => ['GET', '/api/sales/lookup?receipt_no=X', [], self::SELLERS],
            'POST stock adjustments' => ['POST', '/api/stock/adjustments', [], self::STOCK_ROLES],
            'GET stock movements' => ['GET', '/api/stock/999/movements', [], self::STOCK_ROLES],
            'GET suppliers' => ['GET', '/api/suppliers', [], self::STOCK_ROLES],
            'POST suppliers' => ['POST', '/api/suppliers', ['name' => 'PT Maju'], self::OWNER_MANAGER],
            'POST purchases' => ['POST', '/api/purchases', [], self::STOCK_ROLES],
            'GET purchases' => ['GET', '/api/purchases', [], self::OWNER_MANAGER],
            'GET purchase' => ['GET', '/api/purchases/999', [], self::OWNER_MANAGER],
            'GET batches' => ['GET', '/api/batches', [], self::STOCK_ROLES],
            'POST batch write-off' => ['POST', '/api/batches/999/write-off', ['client_id' => 'x'], self::STOCK_ROLES],
            'GET stocktakes' => ['GET', '/api/stocktakes', [], self::STOCK_ROLES],
            'POST stocktakes' => ['POST', '/api/stocktakes', ['client_id' => 'x', 'label' => 'Rak'], self::STOCK_ROLES],
            'GET stocktake' => ['GET', '/api/stocktakes/999', [], self::STOCK_ROLES],
            'PUT stocktake counts' => ['PUT', '/api/stocktakes/999/counts', [], self::STOCK_ROLES],
            'POST stocktake submit' => ['POST', '/api/stocktakes/999/submit', [], self::STOCK_ROLES],
            'POST stocktake approve' => ['POST', '/api/stocktakes/999/approve', [], self::OWNER_ONLY],
            'POST stocktake reject' => ['POST', '/api/stocktakes/999/reject', [], self::OWNER_ONLY],
            'GET purchase suggestions' => ['GET', '/api/purchase-suggestions', [], self::STOCK_ROLES],
            'GET stock flags' => ['GET', '/api/stock-flags', [], self::STOCK_ROLES],
            'POST stock flag review' => ['POST', '/api/stock-flags/999/review', ['note' => 'x'], self::OWNER_MANAGER],
            'GET customers' => ['GET', '/api/customers', [], self::SELLERS],
            'POST customers' => ['POST', '/api/customers', ['name' => 'Bu Sari'], self::OWNER_MANAGER],
            'PATCH customers' => ['PATCH', '/api/customers/999', ['name' => 'x'], self::OWNER_MANAGER],
            'POST customer opening balance' => ['POST', '/api/customers/999/opening-balance', ['amount' => 1000], self::OWNER_ONLY],
            'GET customer ledger' => ['GET', '/api/customers/999/ledger', [], self::OWNER_MANAGER],
            'POST customer payments' => ['POST', '/api/customers/999/payments', ['client_id' => 'x', 'amount' => 1000, 'method' => 'qris'], self::SELLERS],
            'POST customer write-offs' => ['POST', '/api/customers/999/write-offs', ['client_id' => 'x', 'amount' => 1000, 'reason' => 'x'], self::OWNER_ONLY],
            'POST customer credit refunds' => ['POST', '/api/customers/999/credit-refunds', ['client_id' => 'x', 'amount' => 1000], self::OWNER_MANAGER],
            'GET customer open items' => ['GET', '/api/customers/999/open-items', [], self::SELLERS],
            'GET receivables' => ['GET', '/api/receivables', [], self::OWNER_MANAGER],
            'POST customer reminders' => ['POST', '/api/customers/999/reminders', [], self::OWNER_MANAGER],
            'PATCH suppliers' => ['PATCH', '/api/suppliers/999', ['terms_days' => 7], self::OWNER_MANAGER],
            'GET payables' => ['GET', '/api/payables', [], self::STOCK_ROLES],
            'GET supplier open invoices' => ['GET', '/api/suppliers/999/open-invoices', [], self::STOCK_ROLES],
            'POST supplier payments' => ['POST', '/api/suppliers/999/payments', ['client_id' => 'x', 'amount' => 1000, 'method' => 'transfer'], self::OWNER_MANAGER],
            'GET supplier ledger' => ['GET', '/api/suppliers/999/ledger', [], self::OWNER_MANAGER],
            'POST purchase returns' => ['POST', '/api/purchases/999/returns', [], self::OWNER_MANAGER],
            'GET orders' => ['GET', '/api/orders', [], self::OWNER_MANAGER],
            'GET order' => ['GET', '/api/orders/999', [], self::OWNER_MANAGER],
            'POST order confirm' => ['POST', '/api/orders/999/confirm', [], self::OWNER_MANAGER],
            'POST order ready' => ['POST', '/api/orders/999/ready', [], self::OWNER_MANAGER],
            'POST order cancel' => ['POST', '/api/orders/999/cancel', ['reason' => 'batal ya'], self::OWNER_MANAGER],
            'GET items' => ['GET', '/api/items', [], self::ALL],
            'GET units' => ['GET', '/api/units', [], self::ALL],
            'POST items' => ['POST', '/api/items', [], self::OWNER_ONLY],
            'POST items import' => ['POST', '/api/items/import', [], self::OWNER_ONLY],
            'PATCH items' => ['PATCH', '/api/items/999', [], self::OWNER_ONLY],
            'POST categories' => ['POST', '/api/categories', ['name' => 'Minuman'], self::OWNER_ONLY],
            'GET delivery zones' => ['GET', '/api/delivery-zones', [], self::OWNER_ONLY],
            'POST delivery zones' => ['POST', '/api/delivery-zones', [], self::OWNER_ONLY],
            'PATCH delivery zones' => ['PATCH', '/api/delivery-zones/999', [], self::OWNER_ONLY],
            'GET promos' => ['GET', '/api/promos', [], self::SELLERS],
            'POST promos' => ['POST', '/api/promos', [], self::OWNER_ONLY],
            'PATCH promos' => ['PATCH', '/api/promos/999', [], self::OWNER_ONLY],
            'GET report sales' => ['GET', '/api/reports/sales?from=2026-12-01&to=2026-12-02', [], self::OWNER_MANAGER],
            'GET report items' => ['GET', '/api/reports/items?from=2026-12-01&to=2026-12-02', [], self::OWNER_MANAGER],
            'GET report cashiers' => ['GET', '/api/reports/cashiers?from=2026-12-01&to=2026-12-02', [], self::OWNER_MANAGER],
            'GET report dead stock' => ['GET', '/api/reports/dead-stock', [], self::OWNER_MANAGER],
            'GET report overview' => ['GET', '/api/reports/overview', [], self::OWNER_MANAGER],
            'GET report day summary' => ['GET', '/api/reports/day-summary', [], self::OWNER_ONLY],
            'GET report stock value' => ['GET', '/api/reports/stock-value', [], self::OWNER_ONLY],
            'GET audit-logs' => ['GET', '/api/audit-logs', [], self::OWNER_ONLY],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_each_role_gets_the_right_answer(string $method, string $uri, array $payload, array $allowed): void
    {
        foreach (self::ALL as $role) {
            [, $token] = $this->signIn($role, $role->value);

            $status = $this->withToken($token)->json($method, $uri, $payload)->getStatusCode();

            if (in_array($role, $allowed, true)) {
                $this->assertNotContains($status, [401, 403], "{$role->value} seharusnya boleh {$method} {$uri}, dapat {$status}");
            } else {
                $this->assertSame(403, $status, "{$role->value} seharusnya ditolak {$method} {$uri}, dapat {$status}");
            }

            $this->app['auth']->forgetGuards();
        }
    }

    #[DataProvider('endpoints')]
    public function test_no_token_means_401(string $method, string $uri, array $payload, array $allowed): void
    {
        $this->json($method, $uri, $payload)->assertUnauthorized();
    }
}
