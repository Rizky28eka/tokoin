<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class SyncSalesTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Item $mie;

    private Unit $karton;

    protected function setUp(): void
    {
        parent::setUp();
        $pcs = Unit::create(['name' => 'pcs']);
        $this->karton = Unit::create(['name' => 'karton']);
        $this->mie = Item::create(['code' => 'M', 'name' => 'Mie Goreng', 'base_unit_id' => $pcs->id, 'price' => 3500, 'cost' => 2800]);
        $this->mie->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 40, 'price' => 130000]);
    }

    /** Masuk sebagai kasir dan membuka shift 'shift-1' (dikirim lewat sinkron, seperti perangkat sungguhan). */
    private function sellerWithShift(): array
    {
        [$user, $token] = $this->signIn(Role::Cashier);
        $this->withToken($token)->postJson('/api/sync', ['operations' => [[
            'id' => 'open-1', 'type' => 'shift_open',
            'payload' => ['opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 100000, 'cashier_id' => $user->id, 'device_code' => $this->device->code],
        ]]])->assertJsonPath('results.0.status', 'acknowledged');

        return [$user, $token];
    }

    /** Penjualan yang sah dari perangkat K-code; $override menimpa field tingkat atas. */
    private function sale(int $cashierId, string $receipt = 'TKN-A1-20261209-0001', array $override = []): array
    {
        $sale = array_merge([
            'shift_id' => 'open-1',
            'receipt_no' => $receipt,
            'created_at' => '2026-12-09T03:00:00.000Z',
            'cashier_id' => $cashierId,
            'device_code' => 'A1',
            'customer_group_id' => null,
            'subtotal' => 7000, 'line_discounts' => 0, 'cart_discount' => 0, 'rounding' => 0, 'total' => 7000,
            'lines' => [[
                'itemId' => $this->mie->id, 'name' => 'Mie Goreng', 'unitId' => $this->mie->base_unit_id,
                'qty' => 2, 'baseQty' => 2, 'unitPrice' => 3500, 'listPrice' => 3500,
                'subtotal' => 7000, 'discount' => 0, 'total' => 7000,
            ]],
        ], $override);

        // Bawaan: dibayar tunai pas sebesar total, kecuali tes menentukan pembayarannya sendiri.
        $sale['payments'] ??= [['method' => 'cash', 'amount' => $sale['total'], 'tendered' => $sale['total'], 'change' => 0]];

        return $sale;
    }

    private function push(string $token, array ...$ops): TestResponse
    {
        $operations = array_map(fn ($o) => ['id' => $o[0], 'type' => 'sale', 'payload' => $o[1]], $ops);

        return $this->withToken($token)->postJson('/api/sync', ['operations' => $operations]);
    }

    public function test_valid_sale_is_acknowledged_and_stored_with_lines(): void
    {
        [$user, $token] = $this->sellerWithShift();

        $this->push($token, ['op-1', $this->sale($user->id)])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'acknowledged')
            ->assertJsonPath('results.0.receipt_no', 'TKN-A1-20261209-0001');

        $sale = Sale::with('lines')->firstOrFail();
        $this->assertSame(7000, $sale->total);
        $this->assertSame($user->id, $sale->user_id);
        $this->assertSame($this->device->id, $sale->device_id);
        $this->assertCount(1, $sale->lines);
        $this->assertSame(2, $sale->lines[0]->base_qty);
    }

    public function test_sending_the_same_operation_twice_records_one_sale(): void
    {
        [$user, $token] = $this->sellerWithShift();
        $payload = $this->sale($user->id);

        $this->push($token, ['op-1', $payload])->assertJsonPath('results.0.status', 'acknowledged');
        $this->push($token, ['op-1', $payload])->assertJsonPath('results.0.status', 'duplicate')
            ->assertJsonPath('results.0.receipt_no', 'TKN-A1-20261209-0001');
        $this->push($token, ['op-1', $payload], ['op-1', $payload])->assertJsonPath('results.1.status', 'duplicate');

        $this->assertSame(1, Sale::count());
        $this->assertDatabaseCount('sale_lines', 1);
    }

    public function test_duplicate_does_not_overwrite_the_stored_sale_even_if_payload_differs(): void
    {
        [$user, $token] = $this->sellerWithShift();
        $this->push($token, ['op-1', $this->sale($user->id)]);

        $tampered = $this->sale($user->id, 'TKN-A1-20261209-0001', ['total' => 1, 'subtotal' => 1]);
        $this->push($token, ['op-1', $tampered])->assertJsonPath('results.0.status', 'duplicate');

        $this->assertSame(7000, Sale::firstOrFail()->total);
    }

    public function test_receipt_number_already_used_by_another_operation_is_rejected(): void
    {
        [$user, $token] = $this->sellerWithShift();
        $this->push($token, ['op-1', $this->sale($user->id)]);

        $this->push($token, ['op-2', $this->sale($user->id)])
            ->assertJsonPath('results.0.status', 'rejected');

        $this->assertSame(1, Sale::count());
    }

    public function test_one_bad_operation_does_not_block_the_good_ones(): void
    {
        [$user, $token] = $this->sellerWithShift();
        $bad = $this->sale($user->id, 'TKN-A1-20261209-0002', ['total' => 6000]);

        $res = $this->push($token,
            ['op-1', $this->sale($user->id)],
            ['op-2', $bad],
            ['op-3', $this->sale($user->id, 'TKN-A1-20261209-0003')],
        )->assertOk();

        $this->assertSame(['acknowledged', 'rejected', 'acknowledged'], collect($res->json('results'))->pluck('status')->all());
        $this->assertSame(2, Sale::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'sync.rejected']);
    }

    public function test_tampered_amounts_are_rejected(): void
    {
        [$user, $token] = $this->sellerWithShift();

        $cases = [
            'total diperkecil' => ['total' => 100],
            'subtotal tidak cocok baris' => ['subtotal' => 9999, 'total' => 9999],
            'diskon baris tidak cocok' => ['line_discounts' => 500, 'total' => 6500],
            'diskon keranjang melebihi sisa' => ['cart_discount' => 99999, 'total' => 0],
            'pembulatan tak wajar (diskon terselubung)' => ['rounding' => -400, 'total' => 6600],
            'pembulatan di luar batas Rp 500' => ['rounding' => 251, 'total' => 7251],
        ];
        $i = 0;
        foreach ($cases as $label => $override) {
            $receipt = sprintf('TKN-A1-20261209-%04d', ++$i);
            $this->push($token, ["op-$i", $this->sale($user->id, $receipt, $override)])
                ->assertJsonPath('results.0.status', 'rejected', $label);
        }
        $this->assertSame(0, Sale::count());
    }

    public function test_normal_rounding_is_accepted(): void
    {
        [$user, $token] = $this->sellerWithShift();

        $this->push($token, ['op-1', $this->sale($user->id, 'TKN-A1-20261209-0001', ['rounding' => 250, 'total' => 7250])])
            ->assertJsonPath('results.0.status', 'acknowledged');
        $this->push($token, ['op-2', $this->sale($user->id, 'TKN-A1-20261209-0002', ['rounding' => -50, 'total' => 6950])])
            ->assertJsonPath('results.0.status', 'acknowledged');
    }

    public function test_line_level_tampering_is_rejected(): void
    {
        [$user, $token] = $this->sellerWithShift();
        $line = $this->sale($user->id)['lines'][0];

        $bad = [
            'subtotal salah' => array_merge($line, ['subtotal' => 100, 'total' => 100]),
            'baseQty tidak sesuai konversi' => array_merge($line, ['unitId' => $this->karton->id, 'qty' => 1, 'baseQty' => 1, 'unitPrice' => 130000, 'subtotal' => 130000, 'total' => 130000]),
            'diskon lebih dari subtotal' => array_merge($line, ['discount' => 8000, 'total' => 0]),
            'satuan tak dikenal untuk barang' => array_merge($line, ['unitId' => Unit::create(['name' => 'dus'])->id]),
            'harga pecahan' => array_merge($line, ['unitPrice' => 3500.5]),
        ];
        $i = 0;
        foreach ($bad as $label => $l) {
            $payload = $this->sale($user->id, sprintf('TKN-A1-20261209-%04d', ++$i), ['lines' => [$l]]);
            $this->push($token, ["op-$i", $payload])->assertJsonPath('results.0.status', 'rejected', $label);
        }
        $this->assertSame(0, Sale::count());
    }

    public function test_valid_conversion_sale_with_carton_is_accepted(): void
    {
        [$user, $token] = $this->sellerWithShift();
        $line = [
            'itemId' => $this->mie->id, 'name' => 'Mie Goreng', 'unitId' => $this->karton->id,
            'qty' => 2, 'baseQty' => 80, 'unitPrice' => 130000, 'listPrice' => 130000,
            'subtotal' => 260000, 'discount' => 0, 'total' => 260000,
        ];
        $payload = $this->sale($user->id, 'TKN-A1-20261209-0001', ['lines' => [$line], 'subtotal' => 260000, 'total' => 260000]);

        $this->push($token, ['op-1', $payload])->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertSame(80, Sale::firstOrFail()->lines()->first()->base_qty);
    }

    public function test_cashier_cannot_post_a_sale_as_someone_else(): void
    {
        [, $token] = $this->sellerWithShift();
        $other = User::factory()->role(Role::Manager)->create();

        $this->push($token, ['op-1', $this->sale($other->id)])->assertJsonPath('results.0.status', 'rejected');
        $this->assertSame(0, Sale::count());
    }

    public function test_receipt_from_another_device_code_is_rejected(): void
    {
        [$user, $token] = $this->sellerWithShift();

        $this->push($token, ['op-1', $this->sale($user->id, 'TKN-B2-20261209-0001', ['device_code' => 'B2'])])
            ->assertJsonPath('results.0.status', 'rejected');
        $this->push($token, ['op-2', $this->sale($user->id, 'TKN-B2-20261209-0002')])
            ->assertJsonPath('results.0.status', 'rejected');
        $this->assertSame(0, Sale::count());
    }

    public function test_unknown_item_is_rejected(): void
    {
        [$user, $token] = $this->sellerWithShift();
        $payload = $this->sale($user->id);
        $payload['lines'][0]['itemId'] = 99999;

        $this->push($token, ['op-1', $payload])->assertJsonPath('results.0.status', 'rejected');
    }

    public function test_discount_over_the_role_limit_is_accepted_but_flagged_for_review(): void
    {
        [$user, $token] = $this->sellerWithShift();
        Setting::create(['key' => 'discount_limit_percent', 'value' => ['cashier' => 5, 'manager' => 20]]);
        $payload = $this->sale($user->id, 'TKN-A1-20261209-0001', ['cart_discount' => 1400, 'total' => 5600]); // 20% > 5%

        $this->push($token, ['op-1', $payload])
            ->assertJsonPath('results.0.status', 'acknowledged')
            ->assertJsonPath('results.0.flags.0', 'discount_over_limit');

        $this->assertSame(['discount_over_limit'], Sale::firstOrFail()->flags);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sale.flagged']);
    }

    public function test_discount_within_the_limit_is_not_flagged(): void
    {
        [$user, $token] = $this->sellerWithShift();
        $payload = $this->sale($user->id, 'TKN-A1-20261209-0001', ['cart_discount' => 350, 'total' => 6650]); // 5%

        $this->push($token, ['op-1', $payload])->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertNull(Sale::firstOrFail()->flags);
    }

    public function test_stock_clerk_cannot_sync_sales_and_revoked_device_is_refused(): void
    {
        [, $clerk] = $this->signIn(Role::StockClerk);
        $this->push($clerk, ['op-1', []])->assertForbidden();
        $this->app['auth']->forgetGuards();

        [$user, $token] = $this->sellerWithShift();
        $this->device->forceFill(['revoked_at' => now()])->save();
        $this->push($token, ['op-1', $this->sale($user->id)])->assertUnauthorized();
        $this->assertSame(0, Sale::count());
    }

    public function test_batch_size_and_shape_are_validated(): void
    {
        [$user, $token] = $this->sellerWithShift();

        $this->withToken($token)->postJson('/api/sync', ['operations' => []])->assertStatus(422);
        $this->withToken($token)->postJson('/api/sync', ['operations' => [['id' => 'x', 'type' => 'refund', 'payload' => []]]])->assertStatus(422);

        $many = array_fill(0, 101, ['id' => 'x', 'type' => 'sale', 'payload' => $this->sale($user->id)]);
        $this->withToken($token)->postJson('/api/sync', ['operations' => $many])->assertStatus(422);
    }

    /** Fixture yang sama dipakai tes klien: bila bentuk payload klien berubah, salah satu tes ini gagal. */
    public function test_payload_from_the_shared_contract_fixture_is_accepted(): void
    {
        $fx = json_decode(file_get_contents(base_path('../docs/contract/sale-sync.json')), true);
        $this->registerDevice('K1');
        [$user, $token] = $this->signIn(Role::Cashier);
        $this->withToken($token)->postJson('/api/sync', ['operations' => [[
            'id' => $fx['payload']['shift_id'], 'type' => 'shift_open',
            'payload' => ['opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 100000, 'cashier_id' => $user->id, 'device_code' => 'K1'],
        ]]])->assertJsonPath('results.0.status', 'acknowledged');

        $payload = $fx['payload'];
        $payload['cashier_id'] = $user->id;
        $payload['lines'][0]['itemId'] = $this->mie->id;
        $payload['lines'][0]['unitId'] = $this->mie->base_unit_id;

        $this->push($token, ['fixture-sale-1', $payload])->assertJsonPath('results.0.status', 'acknowledged');
        $this->push($token, ['fixture-sale-1', $payload])->assertJsonPath('results.0.status', 'duplicate');
        $this->assertSame($fx['payload']['total'], Sale::firstOrFail()->total);
    }

    /** Fixture kasbon yang sama dipakai tes klien: pelanggan, kasbon, dan token persetujuan sampai ke server dengan bentuk yang sama. */
    public function test_kasbon_payload_from_the_shared_contract_fixture_is_accepted_and_charged(): void
    {
        $fx = json_decode(file_get_contents(base_path('../docs/contract/kasbon-sync.json')), true);
        $this->registerDevice('K1');
        [$user, $token] = $this->signIn(Role::Cashier);
        $customer = Customer::create(['name' => 'Bu Sari']);
        $customer->forceFill(['credit_limit' => 100000])->save();
        $this->assertSame($fx['payload']['customer_id'], $customer->id, 'fixture mengandaikan pelanggan id 1');
        $this->withToken($token)->postJson('/api/sync', ['operations' => [[
            'id' => $fx['payload']['shift_id'], 'type' => 'shift_open',
            'payload' => ['opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 100000, 'cashier_id' => $user->id, 'device_code' => 'K1'],
        ]]])->assertJsonPath('results.0.status', 'acknowledged');

        $payload = $fx['payload'];
        $payload['cashier_id'] = $user->id;
        $payload['lines'][0]['itemId'] = $this->mie->id;
        $payload['lines'][0]['unitId'] = $this->mie->base_unit_id;

        $r = $this->push($token, ['fixture-kasbon-1', $payload]);

        $r->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertSame([], $r->json('results.0.flags') ?? [], 'dalam batas dan token tak dipakai');
        $this->assertSame(30000, (int) $customer->fresh()->balance);
        $this->assertSame($customer->id, (int) Sale::firstOrFail()->customer_id);
    }

    private function pay(string $token, int $uid, array $payments, int $n = 1, array $extra = []): string
    {
        $payload = $this->sale($uid, sprintf('TKN-A1-20261209-%04d', $n), ['payments' => $payments] + $extra);

        return $this->push($token, ["op-$n", $payload])->json('results.0.status');
    }

    public function test_payment_variants_are_stored_and_cash_in_drawer_is_the_applied_amount(): void
    {
        [$user, $token] = $this->sellerWithShift();

        $this->assertSame('acknowledged', $this->pay($token, $user->id, [
            ['method' => 'qris', 'amount' => 2000],
            ['method' => 'cash', 'amount' => 5000, 'tendered' => 10000, 'change' => 5000],
        ], 1));
        $this->assertSame('acknowledged', $this->pay($token, $user->id, [['method' => 'qris', 'amount' => 7000]], 2));

        $this->assertSame(2, SalePayment::where('method', 'qris')->count());
        $cash = SalePayment::where('method', 'cash')->first();
        $this->assertSame([5000, 10000, 5000], [$cash->amount, $cash->tendered, $cash->change]);
        $this->assertSame(5000, (int) SalePayment::where('method', 'cash')->sum('amount'));
    }

    public function test_underpaid_overpaid_or_unpaid_sale_is_rejected(): void
    {
        [$user, $token] = $this->sellerWithShift();

        $this->assertSame('rejected', $this->pay($token, $user->id, [], 1)); // belum dibayar
        $this->assertSame('rejected', $this->pay($token, $user->id, [['method' => 'qris', 'amount' => 6000]], 2)); // kurang
        $this->assertSame('rejected', $this->pay($token, $user->id, [['method' => 'qris', 'amount' => 8000]], 3)); // lebih
        $this->assertSame(0, Sale::count());
    }

    public function test_inconsistent_cash_and_qris_records_are_rejected(): void
    {
        [$user, $token] = $this->sellerWithShift();

        $bad = [
            'kembalian salah' => [['method' => 'cash', 'amount' => 7000, 'tendered' => 10000, 'change' => 2000]],
            'diterima kurang dari dihitung' => [['method' => 'cash', 'amount' => 7000, 'tendered' => 5000, 'change' => 0]],
            'tunai tanpa diterima' => [['method' => 'cash', 'amount' => 7000]],
            'QRIS dengan kembalian' => [['method' => 'qris', 'amount' => 7000, 'tendered' => 8000, 'change' => 1000]],
            'metode asing (kasbon belum ada)' => [['method' => 'kasbon', 'amount' => 7000]],
            'jumlah nol' => [['method' => 'qris', 'amount' => 0], ['method' => 'cash', 'amount' => 7000, 'tendered' => 7000, 'change' => 0]],
            'pecahan' => [['method' => 'qris', 'amount' => 7000.5]],
        ];
        $i = 0;
        foreach ($bad as $label => $payments) {
            $this->assertSame('rejected', $this->pay($token, $user->id, $payments, ++$i), $label);
        }
        $this->assertSame(0, Sale::count());
        $this->assertDatabaseCount('sale_payments', 0);
    }

    public function test_free_sale_needs_no_payment(): void
    {
        [$user, $token] = $this->sellerWithShift();
        $line = $this->sale($user->id)['lines'][0];
        $line = array_merge($line, ['discount' => 7000, 'total' => 0]);

        $this->assertSame('acknowledged', $this->pay($token, $user->id, [], 1, [
            'lines' => [$line], 'line_discounts' => 7000, 'total' => 0,
        ]));
    }
}
