<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CashMovement;
use App\Models\Item;
use App\Models\Shift;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class ShiftSyncTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private User $cashier;

    private string $token;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        $pcs = Unit::create(['name' => 'pcs']);
        $this->item = Item::create(['code' => 'M', 'name' => 'Mie', 'base_unit_id' => $pcs->id, 'price' => 3500, 'cost' => 2800]);
        [$this->cashier, $this->token] = $this->signIn(Role::Cashier);
    }

    private function push(string $type, string $id, array $payload, ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)->postJson('/api/sync', ['operations' => [['id' => $id, 'type' => $type, 'payload' => $payload]]]);
    }

    private function resultOf(TestResponse $r): string
    {
        return $r->json('results.0.status');
    }

    private function open(string $id = 's1', array $o = []): string
    {
        return $this->resultOf($this->push('shift_open', $id, $o + [
            'opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 100000,
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code,
        ]));
    }

    private function move(string $id, string $shift, string $type, int|float $amount, string $at = '2026-12-09T03:00:00.000Z', string $reason = 'bayar kurir'): string
    {
        return $this->resultOf($this->push('cash_movement', $id, [
            'shift_id' => $shift, 'type' => $type, 'amount' => $amount, 'reason' => $reason, 'created_at' => $at, 'cashier_id' => $this->cashier->id,
        ]));
    }

    private function close(string $id, string $shift, int $counted, array $o = []): string
    {
        return $this->resultOf($this->push('shift_close', $id, $o + [
            'shift_id' => $shift, 'closed_at' => '2026-12-09T10:00:00.000Z', 'counted_cash' => $counted,
            'sales_count' => 0, 'movements_count' => 0, 'returns_count' => 0, 'voids_count' => 0, 'cashier_id' => $this->cashier->id,
        ]));
    }

    private function sell(string $id, string $shift, array $payments, int $n, string $at = '2026-12-09T04:00:00.000Z', int $total = 7000): string
    {
        return $this->resultOf($this->push('sale', $id, [
            'shift_id' => $shift, 'receipt_no' => sprintf('TKN-%s-20261209-%04d', $this->device->code, $n),
            'created_at' => $at, 'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'customer_group_id' => null,
            'subtotal' => $total, 'line_discounts' => 0, 'cart_discount' => 0, 'rounding' => 0, 'total' => $total,
            'payments' => $payments,
            'lines' => [[
                'itemId' => $this->item->id, 'name' => 'Mie', 'unitId' => $this->item->base_unit_id, 'qty' => 2, 'baseQty' => 2,
                'unitPrice' => $total / 2, 'listPrice' => $total / 2, 'subtotal' => $total, 'discount' => 0, 'total' => $total,
            ]],
        ]));
    }

    private const CASH_10K_FOR_7K = [['method' => 'cash', 'amount' => 7000, 'tendered' => 10000, 'change' => 3000]];

    private const QRIS_7K = [['method' => 'qris', 'amount' => 7000]];

    // ---- buka shift

    public function test_open_is_acknowledged_once_and_duplicate_is_ignored(): void
    {
        $this->assertSame('acknowledged', $this->open());
        $this->assertSame('duplicate', $this->open());
        $this->assertSame(1, Shift::count());
        $this->assertSame(100000, Shift::first()->opening_float);
    }

    public function test_open_rules(): void
    {
        $other = User::factory()->role(Role::Manager)->create();
        $this->assertSame('rejected', $this->open('a', ['cashier_id' => $other->id]), 'kasir lain');
        $this->assertSame('rejected', $this->open('b', ['device_code' => 'ZZ']), 'perangkat lain');
        $this->assertSame('rejected', $this->open('c', ['opening_float' => -1]), 'negatif');
        $this->assertSame('rejected', $this->open('d', ['opening_float' => 100.5]), 'pecahan');
        $this->assertSame(0, Shift::count());

        $this->assertSame('acknowledged', $this->open('e'));
        $this->assertSame('rejected', $this->open('f'), 'sudah punya shift terbuka');
        $this->assertSame(1, Shift::count());
    }

    public function test_a_new_shift_can_open_after_the_previous_one_closed(): void
    {
        $this->open('s1');
        $this->close('x1', 's1', 100000);
        $this->assertSame('acknowledged', $this->open('s2', ['opened_at' => '2026-12-10T02:00:00.000Z']));
    }

    // ---- kas masuk/keluar

    public function test_cash_movements_need_reason_positive_amount_and_valid_type(): void
    {
        $this->open();
        $this->assertSame('acknowledged', $this->move('m1', 's1', 'out', 5000));
        $this->assertSame('rejected', $this->move('m2', 's1', 'out', 5000, reason: ''));
        $this->assertSame('rejected', $this->move('m3', 's1', 'out', 5000, reason: '   '));
        $this->assertSame('rejected', $this->move('m4', 's1', 'out', 0));
        $this->assertSame('rejected', $this->move('m5', 's1', 'sideways', 100));
        $this->assertSame('rejected', $this->move('m6', 's1', 'in', 100.5));
        $this->assertSame(1, CashMovement::count());
        $this->assertSame('duplicate', $this->move('m1', 's1', 'out', 5000));
        $this->assertSame(1, CashMovement::count());
    }

    public function test_movement_before_the_shift_opened_is_rejected(): void
    {
        $this->open();
        $this->assertSame('rejected', $this->move('m1', 's1', 'out', 100, '2026-12-09T01:00:00.000Z'));
    }

    // ---- urutan tiba (offline)

    public function test_operations_for_a_shift_that_has_not_arrived_are_told_to_retry_not_rejected(): void
    {
        $this->assertSame('retry', $this->move('m1', 's1', 'out', 100));
        $this->assertSame('retry', $this->sell('sale1', 's1', self::CASH_10K_FOR_7K, 1));
        $this->assertSame('retry', $this->close('x1', 's1', 0));
        $this->assertSame(0, CashMovement::count());

        $this->open('s1');
        $this->assertSame('acknowledged', $this->move('m1', 's1', 'out', 100));
        $this->assertSame('acknowledged', $this->sell('sale1', 's1', self::CASH_10K_FOR_7K, 1));
    }

    public function test_sale_and_movement_that_happened_inside_the_shift_are_accepted_even_if_they_arrive_after_the_close(): void
    {
        $this->open();
        $this->assertSame('acknowledged', $this->close('x1', 's1', 107000, ['sales_count' => 1, 'movements_count' => 0]));

        $this->assertSame('acknowledged', $this->sell('sale1', 's1', self::CASH_10K_FOR_7K, 1, '2026-12-09T09:00:00.000Z'));
        $this->assertSame(1, Shift::first()->sales()->count());
    }

    public function test_events_dated_after_the_close_are_rejected(): void
    {
        $this->open();
        $this->close('x1', 's1', 100000);

        $this->assertSame('rejected', $this->sell('sale1', 's1', self::CASH_10K_FOR_7K, 1, '2026-12-09T10:00:01.000Z'));
        $this->assertSame('rejected', $this->move('m1', 's1', 'in', 100, '2026-12-09T10:00:01.000Z'));
    }

    public function test_sale_before_the_shift_opened_is_rejected(): void
    {
        $this->open();
        $this->assertSame('rejected', $this->sell('sale1', 's1', self::CASH_10K_FOR_7K, 1, '2026-12-09T01:59:59.000Z'));
    }

    public function test_sale_without_shift_id_is_rejected_by_validation(): void
    {
        $this->open();
        $r = $this->push('sale', 'x', ['receipt_no' => 'TKN-A1-20261209-0001']);
        $this->assertSame('rejected', $this->resultOf($r));
    }

    // ---- tutup shift dan penguncian

    public function test_close_locks_the_shift(): void
    {
        $this->open();
        $this->assertSame('acknowledged', $this->close('x1', 's1', 100000));
        $this->assertSame('duplicate', $this->close('x1', 's1', 100000));
        $this->assertSame('rejected', $this->close('x2', 's1', 5), 'tutup kedua dengan operasi lain');
        $this->assertSame(100000, Shift::first()->counted_cash);
    }

    public function test_one_cashier_cannot_touch_anothers_shift(): void
    {
        $this->open();
        $this->app['auth']->forgetGuards();
        [$other, $otherToken] = $this->signIn(Role::Manager, 'manager2');

        $r = $this->push('cash_movement', 'm1', [
            'shift_id' => 's1', 'type' => 'out', 'amount' => 100, 'reason' => 'x', 'created_at' => '2026-12-09T03:00:00.000Z', 'cashier_id' => $other->id,
        ], $otherToken);
        $this->assertSame('rejected', $this->resultOf($r));

        $r = $this->push('shift_close', 'x1', [
            'shift_id' => 's1', 'closed_at' => '2026-12-09T10:00:00.000Z', 'counted_cash' => 0, 'sales_count' => 0, 'movements_count' => 0, 'returns_count' => 0, 'voids_count' => 0, 'cashier_id' => $other->id,
        ], $otherToken);
        $this->assertSame('rejected', $this->resultOf($r));
        $this->assertFalse(Shift::first()->isClosed());
    }

    // ---- selisih kas

    public function test_expected_cash_and_variance_follow_the_arithmetic(): void
    {
        $this->open();
        $this->sell('sale1', 's1', self::CASH_10K_FOR_7K, 1); // tunai dihitung 7.000 (kembalian 3.000 tidak masuk laci)
        $this->sell('sale2', 's1', self::QRIS_7K, 2);          // QRIS tidak masuk laci
        $this->move('m1', 's1', 'in', 20000, reason: 'tambah modal receh');
        $this->move('m2', 's1', 'out', 5000);
        // diharapkan = 100.000 + 7.000 + 20.000 − 5.000 = 122.000
        $this->close('x1', 's1', 121000, ['sales_count' => 2, 'movements_count' => 2]);

        $shift = Shift::first();
        $this->assertSame(122000, $shift->expectedCash());
        $this->assertSame(-1000, $shift->variance());
        $this->assertTrue($shift->reconciled());
    }

    public function test_variance_is_unknown_while_open_and_zero_when_counted_exactly(): void
    {
        $this->open();
        $this->assertNull(Shift::first()->variance());

        $this->close('x1', 's1', 100000);
        $this->assertSame(0, Shift::first()->variance());
    }

    public function test_variance_updates_when_late_sales_arrive_and_reconciled_flips(): void
    {
        $this->open();
        // perangkat menutup dengan 2 penjualan, tetapi baru satu yang tiba
        $this->sell('sale1', 's1', self::CASH_10K_FOR_7K, 1);
        $this->close('x1', 's1', 114000, ['sales_count' => 2, 'movements_count' => 0]);
        $shift = Shift::first();
        $this->assertFalse($shift->reconciled());
        $this->assertSame(7000, $shift->variance()); // 114.000 − 107.000: tampak lebih karena penjualan ke-2 belum tiba

        $this->sell('sale2', 's1', self::CASH_10K_FOR_7K, 2, '2026-12-09T05:00:00.000Z');
        $shift = Shift::first();
        $this->assertTrue($shift->reconciled());
        $this->assertSame(0, $shift->variance()); // 114.000 − 114.000
    }

    public function test_activity_dated_after_the_close_is_flagged(): void
    {
        $this->open();
        $this->sell('sale1', 's1', self::CASH_10K_FOR_7K, 1, '2026-12-09T11:00:00.000Z'); // tiba sebelum penutupan
        $this->close('x1', 's1', 107000, ['sales_count' => 1]); // ditutup 10:00

        $this->assertSame(['activity_after_close'], Shift::first()->flags);
    }

    public function test_device_times_with_a_timezone_offset_are_normalised_to_utc(): void
    {
        // 09:00 WIB (+07:00) = 02:00 UTC
        $this->assertSame('acknowledged', $this->open('s1', ['opened_at' => '2026-12-09T09:00:00+07:00']));
        $this->assertSame('2026-12-09 02:00:00', Shift::first()->getRawOriginal('opened_at'));

        // 10:00 WIB = 03:00 UTC: di dalam shift
        $this->assertSame('acknowledged', $this->move('m1', 's1', 'out', 100, '2026-12-09T10:00:00+07:00'));
        // 08:59 WIB = 01:59 UTC: sebelum shift dibuka
        $this->assertSame('rejected', $this->move('m2', 's1', 'out', 100, '2026-12-09T08:59:00+07:00'));

        // tutup 17:00 WIB = 10:00 UTC; kejadian 17:01 WIB sesudahnya ditolak
        $this->close('x1', 's1', 99900, ['closed_at' => '2026-12-09T17:00:00+07:00']);
        $this->assertSame('rejected', $this->move('m3', 's1', 'out', 100, '2026-12-09T17:01:00+07:00'));
        $this->assertSame('2026-12-09 10:00:00', Shift::first()->getRawOriginal('closed_at'));
    }

    // ---- laporan

    public function test_owner_and_manager_read_shift_reports_including_variance(): void
    {
        $this->open();
        $this->sell('sale1', 's1', self::CASH_10K_FOR_7K, 1);
        $this->move('m1', 's1', 'out', 5000);
        $this->close('x1', 's1', 100000, ['sales_count' => 1, 'movements_count' => 1]);
        $this->app['auth']->forgetGuards();

        [, $owner] = $this->signIn(Role::Owner, 'pemilik');
        $row = $this->withToken($owner)->getJson('/api/shifts')->assertOk()->json('data.0');
        $this->assertSame(102000, $row['expected_cash']);
        $this->assertSame(-2000, $row['variance']);
        $this->assertSame($this->cashier->name, $row['cashier']);
        $this->assertTrue($row['reconciled']);

        $detail = $this->withToken($owner)->getJson('/api/shifts/'.$row['id'])->assertOk();
        $this->assertSame('bayar kurir', $detail->json('movements.0.reason'));

        $this->withToken($owner)->getJson('/api/shifts?open=1')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($owner)->getJson('/api/shifts?open=0')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_cashier_cannot_read_shift_reports(): void
    {
        $this->open();
        $this->getJson('/api/shifts', ['Authorization' => 'Bearer '.$this->token])->assertForbidden();
        $this->getJson('/api/shifts/1', ['Authorization' => 'Bearer '.$this->token])->assertForbidden();
    }

    /** Fixture yang sama dipakai tes klien: bila bentuk payload klien berubah, salah satu tes ini gagal. */
    public function test_shift_payloads_from_the_shared_contract_fixture_are_accepted_and_reconcile(): void
    {
        $shiftFx = json_decode(file_get_contents(base_path('../docs/contract/shift-sync.json')), true);
        $saleFx = json_decode(file_get_contents(base_path('../docs/contract/sale-sync.json')), true);
        $this->registerDevice('K1');
        [$user, $token] = $this->signIn(Role::Cashier, 'kasir-k1');

        $with = fn (array $p) => array_replace($p, array_intersect_key(['cashier_id' => $user->id], $p));
        $sale = $with($saleFx['payload']);
        $sale['lines'][0]['itemId'] = $this->item->id;
        $sale['lines'][0]['unitId'] = $this->item->base_unit_id;

        $ids = array_keys($shiftFx['payloads']); // buka, kas, retur, tutup
        $ops = [
            ['id' => $ids[0], 'type' => 'shift_open', 'payload' => $with($shiftFx['payloads'][$ids[0]])],
            ['id' => $ids[1], 'type' => 'cash_movement', 'payload' => $with($shiftFx['payloads'][$ids[1]])],
            ['id' => 'fixture-sale-1', 'type' => 'sale', 'payload' => $sale],
            ['id' => $ids[2], 'type' => 'return', 'payload' => $with($shiftFx['payloads'][$ids[2]])],
            ['id' => $ids[3], 'type' => 'shift_close', 'payload' => $with($shiftFx['payloads'][$ids[3]])],
        ];

        $res = $this->withToken($token)->postJson('/api/sync', ['operations' => $ops])->assertOk();
        $this->assertSame(array_fill(0, 5, 'acknowledged'), collect($res->json('results'))->pluck('status')->all());

        $shift = Shift::firstOrFail();
        $this->assertTrue($shift->reconciled());
        // 100.000 + tunai dihitung 10.600 (kembalian bukan bagian laci) − kas keluar 5.000 − refund tunai retur 10.600 = 95.000
        $this->assertSame(95000, $shift->expectedCash());
        $this->assertSame(0, $shift->variance());
    }

    private function loginAgain(): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('X-Device-Key', $this->deviceKey)
            ->postJson('/api/login', ['username' => $this->cashier->username, 'pin' => '123456'])->assertOk();
    }

    public function test_login_returns_the_cashiers_open_shift_with_the_counts_already_received(): void
    {
        $this->cashier->forceFill(['pin' => '123456'])->save();
        $this->open('s1');
        $this->sell('j1', 's1', [['method' => 'cash', 'amount' => 7000, 'tendered' => 7000, 'change' => 0]], 1);
        $this->move('m1', 's1', 'out', 5000);

        $this->assertSame([
            'id' => 's1', 'device_code' => $this->device->code, 'opened_at' => '2026-12-09T02:00:00+00:00', 'opening_float' => 100000,
            'sales_count' => 1, 'movements_count' => 1, 'returns_count' => 0, 'voids_count' => 0,
        ], $this->loginAgain()->json('open_shift'));
    }

    public function test_login_returns_no_open_shift_once_it_is_closed(): void
    {
        $this->cashier->forceFill(['pin' => '123456'])->save();
        $this->open('s1');
        $this->close('c1', 's1', 100000);

        $this->loginAgain()->assertJsonPath('open_shift', null);
    }
}
