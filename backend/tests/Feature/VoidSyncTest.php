<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Approval;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Item;
use App\Models\Sale;
use App\Models\SaleVoid;
use App\Models\Shift;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class VoidSyncTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private User $cashier;

    private string $token;

    private User $manager;

    private int $itemId;

    private int $unitId;

    /** Kasir membuka shift dan menjual Rp 10.000 (tunai 6.000 + QRIS 4.000). Manajer punya PIN 654321. */
    protected function setUp(): void
    {
        parent::setUp();
        $pcs = Unit::create(['name' => 'pcs']);
        $this->unitId = $pcs->id;
        $this->itemId = Item::create(['code' => 'M', 'name' => 'Mie', 'base_unit_id' => $pcs->id, 'price' => 5000, 'cost' => 3000])->id;
        [$this->cashier, $this->token] = $this->signIn(Role::Cashier);
        $this->manager = User::factory()->role(Role::Manager)->create(['username' => 'manajer', 'pin' => '654321']);

        $this->sync('open', 'shift_open', ['opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 100000, 'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code]);
        $this->sale('sale-1', 1);
    }

    private function sync(string $id, string $type, array $payload, ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)->postJson('/api/sync', ['operations' => [['id' => $id, 'type' => $type, 'payload' => $payload]]]);
    }

    private function sale(string $id, int $n): void
    {
        $this->sync($id, 'sale', [
            'shift_id' => 'open', 'receipt_no' => sprintf('TKN-%s-20261209-%04d', $this->device->code, $n), 'created_at' => '2026-12-09T03:00:00.000Z',
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'customer_group_id' => null,
            'subtotal' => 10000, 'line_discounts' => 0, 'cart_discount' => 0, 'rounding' => 0, 'total' => 10000,
            'payments' => [['method' => 'cash', 'amount' => 6000, 'tendered' => 6000, 'change' => 0], ['method' => 'qris', 'amount' => 4000]],
            'lines' => [['itemId' => $this->itemId, 'name' => 'Mie', 'unitId' => $this->unitId, 'qty' => 2, 'baseQty' => 2, 'unitPrice' => 5000, 'listPrice' => 5000, 'subtotal' => 10000, 'discount' => 0, 'total' => 10000]],
        ])->assertJsonPath('results.0.status', 'acknowledged');
    }

    private function approve(string $saleId = 'sale-1', string $user = 'manajer', string $pin = '654321'): TestResponse
    {
        return $this->withToken($this->token)->postJson('/api/approvals', ['username' => $user, 'pin' => $pin, 'purpose' => 'void', 'sale_id' => $saleId]);
    }

    private function voidOp(string $id, string $approvalToken, array $o = []): TestResponse
    {
        return $this->sync($id, 'sale_void', $o + [
            'sale_id' => 'sale-1', 'shift_id' => 'open', 'created_at' => now()->toIso8601String(), 'cashier_id' => $this->cashier->id,
            'device_code' => $this->device->code, 'reason' => 'salah input', 'approval_token' => $approvalToken,
        ]);
    }

    private function outcome(TestResponse $r): string
    {
        return $r->json('results.0.status');
    }

    // ---- persetujuan PIN

    public function test_manager_pin_yields_a_single_use_token_and_the_pin_is_never_stored_in_it(): void
    {
        $r = $this->approve()->assertOk();
        $this->assertSame(40, strlen($r->json('token')));
        $this->assertSame(300, $r->json('expires_in'));
        $this->assertSame($this->manager->id, $r->json('approver.id'));
        $this->assertDatabaseMissing('approvals', ['token_hash' => $r->json('token')]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'approval.granted', 'user_id' => $this->cashier->id]);
        $this->assertStringNotContainsString('654321', json_encode(Approval::all()->toArray()));
    }

    public function test_wrong_pin_unknown_user_and_non_approver_roles_all_get_the_same_answer(): void
    {
        $answers = [
            $this->approve('sale-1', 'manajer', '000000'),
            $this->approve('sale-1', 'tidak-ada', '654321'),
            $this->approve('sale-1', $this->cashier->username, '123456'), // kasir bukan penyetuju
        ];
        foreach ($answers as $a) {
            $a->assertStatus(422);
        }
        $this->assertCount(1, array_unique(array_map(fn ($a) => $a->json('message'), $answers)));
        $this->assertSame(0, Approval::count());
        $this->assertSame(3, AuditLog::where('action', 'approval.denied')->count());
    }

    public function test_repeated_wrong_pins_close_that_cashiers_attempts_even_for_the_right_pin(): void
    {
        foreach (range(1, 5) as $i) {
            $this->approve('sale-1', 'manajer', '000000')->assertStatus(422);
        }
        $this->approve()->assertStatus(422); // PIN benar pun ditolak untuk kasir ini, jawaban tetap sama
        $this->assertSame(0, Approval::count());
        $this->assertSame('throttled', AuditLog::where('action', 'approval.denied')->orderByDesc('id')->first()->meta['reason']);
    }

    public function test_a_cashier_cannot_lock_a_manager_out_of_login_by_guessing_approval_pins(): void
    {
        foreach (range(1, 12) as $i) {
            $this->approve('sale-1', 'manajer', '000000');
        }

        $this->assertFalse($this->manager->fresh()->isLocked());
        $this->assertSame(0, $this->manager->fresh()->failed_pin_attempts);
        $this->app['auth']->forgetGuards();
        $this->withHeader('X-Device-Key', $this->deviceKey)->postJson('/api/login', ['username' => 'manajer', 'pin' => '654321'])->assertOk();
    }

    public function test_other_cashiers_are_not_blocked_by_one_cashiers_failures(): void
    {
        foreach (range(1, 5) as $i) {
            $this->approve('sale-1', 'manajer', '000000');
        }
        $this->app['auth']->forgetGuards();
        [, $other] = $this->signIn(Role::Cashier, 'kasir-2');
        $this->withToken($other)->postJson('/api/approvals', ['username' => 'manajer', 'pin' => '654321', 'purpose' => 'void', 'sale_id' => 'sale-1'])->assertOk();
    }

    public function test_many_failures_from_many_cashiers_shut_approvals_for_that_approver_and_raise_an_alert(): void
    {
        $this->app['auth']->forgetGuards();
        foreach (range(1, 4) as $n) {
            [, $t] = $this->signIn(Role::Cashier, "kasir-x$n");
            foreach (range(1, 5) as $i) {
                $this->withToken($t)->postJson('/api/approvals', ['username' => 'manajer', 'pin' => '000000', 'purpose' => 'void', 'sale_id' => 'sale-1'])->assertStatus(422);
            }
            $this->app['auth']->forgetGuards();
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'approval.under_attack']);

        // kasir kelima, PIN benar: tetap ditolak selama penyetuju itu ditutup
        [, $t] = $this->signIn(Role::Cashier, 'kasir-x5');
        $this->withToken($t)->postJson('/api/approvals', ['username' => 'manajer', 'pin' => '654321', 'purpose' => 'void', 'sale_id' => 'sale-1'])->assertStatus(422);
        $this->assertSame(0, Approval::count());
    }

    public function test_successful_approval_clears_that_cashiers_failure_count(): void
    {
        foreach (range(1, 4) as $i) {
            $this->approve('sale-1', 'manajer', '000000');
        }
        $this->approve()->assertOk(); // masih di bawah batas, berhasil
        foreach (range(1, 4) as $i) {
            $this->approve('sale-1', 'manajer', '000000'); // hitungan mulai dari nol lagi
        }
        $this->approve()->assertOk();
    }

    public function test_inactive_approver_cannot_approve(): void
    {
        $this->manager->update(['is_active' => false]);
        $this->approve()->assertStatus(422);
    }

    public function test_approval_for_a_sale_the_server_has_not_received_is_refused_with_conflict(): void
    {
        $this->approve('sale-belum-tiba')->assertStatus(409);
        $this->assertSame(0, Approval::count());
    }

    public function test_an_owner_can_approve_too(): void
    {
        User::factory()->role(Role::Owner)->create(['username' => 'pemilik', 'pin' => '246810']);
        $this->approve('sale-1', 'pemilik', '246810')->assertOk();
    }

    // ---- void

    public function test_valid_void_marks_the_sale_void_keeps_the_receipt_and_is_audited_with_who_what_why(): void
    {
        $token = $this->approve()->json('token');

        $r = $this->voidOp('v1', $token, ['reason' => 'pelanggan batal beli']);

        $this->assertSame('acknowledged', $this->outcome($r));
        $sale = Sale::firstOrFail();
        $this->assertSame('void', $sale->status);
        $this->assertSame(1, Sale::count(), 'struk tetap ada, tidak dihapus');
        $void = SaleVoid::firstOrFail();
        $this->assertSame($this->manager->id, $void->approver_id);
        $this->assertSame($this->cashier->id, $void->user_id);

        $log = AuditLog::where('action', 'sale.voided')->firstOrFail();
        $this->assertSame($this->cashier->id, $log->user_id);               // siapa
        $this->assertSame('pelanggan batal beli', $log->reason);            // kenapa
        $this->assertSame($sale->receipt_no, $log->meta['receipt_no']);     // apa
        $this->assertSame(10000, $log->meta['total']);
        $this->assertSame($this->manager->id, $log->meta['approver_id']);   // disetujui siapa
        $this->assertNotNull($log->created_at);                             // kapan
    }

    public function test_void_removes_the_cash_from_the_drawer_expectation(): void
    {
        $this->assertSame(106000, Shift::firstOrFail()->expectedCash()); // 100.000 + tunai 6.000
        $this->voidOp('v1', $this->approve()->json('token'));
        $this->assertSame(100000, Shift::firstOrFail()->expectedCash());
    }

    public function test_token_is_single_use(): void
    {
        $this->sale('sale-2', 2);
        $token = $this->approve()->json('token');
        $this->assertSame('acknowledged', $this->outcome($this->voidOp('v1', $token)));
        $this->assertSame('rejected', $this->outcome($this->voidOp('v2', $token, ['sale_id' => 'sale-2'])), 'token yang sama untuk struk lain');
        $this->assertSame(1, SaleVoid::count());
    }

    public function test_a_token_that_was_already_used_is_rejected_on_its_own_merit(): void
    {
        // Mengisolasi pemeriksaan "sekali pakai": struk belum void dan token cocok, tetapi token sudah terpakai.
        $token = $this->approve()->json('token');
        Approval::query()->update(['used_at' => now()]);

        $r = $this->voidOp('v1', $token);

        $this->assertSame('rejected', $this->outcome($r));
        $this->assertStringContainsString('sudah dipakai', implode(' ', $r->json('results.0.errors')));
        $this->assertSame('completed', Sale::firstOrFail()->status);
    }

    public function test_token_is_bound_to_its_sale(): void
    {
        $this->sale('sale-2', 2);
        $tokenForSale1 = $this->approve('sale-1')->json('token');
        $this->assertSame('rejected', $this->outcome($this->voidOp('v-x', $tokenForSale1, ['sale_id' => 'sale-2'])));
        $this->assertSame(0, SaleVoid::count());
    }

    public function test_token_issued_for_another_device_is_rejected(): void
    {
        $token = $this->approve()->json('token');
        [$other] = Device::register('Perangkat lain', 'Z9');
        Approval::query()->update(['device_id' => $other->id]);

        $r = $this->voidOp('v-x', $token);
        $this->assertSame('rejected', $this->outcome($r));
        $this->assertStringContainsString('perangkat lain', implode(' ', $r->json('results.0.errors')));
        $this->assertSame(0, SaleVoid::count());
    }

    public function test_token_expires_by_event_time_not_by_arrival_time(): void
    {
        $token = $this->approve()->json('token');
        $issued = Approval::firstOrFail()->issued_at;

        // operasi offline bertanggal 4 menit setelah persetujuan: sah walau tiba belakangan
        $this->assertSame('acknowledged', $this->outcome($this->voidOp('v-ok', $token, ['created_at' => $issued->copy()->addMinutes(4)->toIso8601String()])));
    }

    public function test_token_used_after_five_minutes_or_before_it_was_issued_is_rejected(): void
    {
        $token = $this->approve()->json('token');
        $issued = Approval::firstOrFail()->issued_at;

        $this->assertSame('rejected', $this->outcome($this->voidOp('late', $token, ['created_at' => $issued->copy()->addMinutes(5)->addSecond()->toIso8601String()])));
        $this->assertSame('rejected', $this->outcome($this->voidOp('early', $token, ['created_at' => $issued->copy()->subSecond()->toIso8601String()])));
        $this->assertSame(0, SaleVoid::count());
        $this->assertNull(Approval::firstOrFail()->used_at, 'penolakan tidak menghabiskan token');
    }

    public function test_unknown_or_missing_token_is_rejected(): void
    {
        $this->assertSame('rejected', $this->outcome($this->voidOp('a', str_repeat('x', 40))));
        $this->assertSame('rejected', $this->outcome($this->sync('b', 'sale_void', ['sale_id' => 'sale-1', 'shift_id' => 'open', 'created_at' => now()->toIso8601String(), 'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'reason' => 'x'])));
    }

    public function test_reason_is_required(): void
    {
        $token = $this->approve()->json('token');
        $this->assertSame('rejected', $this->outcome($this->voidOp('a', $token, ['reason' => ''])));
        $this->assertSame('rejected', $this->outcome($this->voidOp('b', $token, ['reason' => '   '])));
        $this->assertSame('rejected', $this->outcome($this->voidOp('c', $token, ['reason' => str_repeat('x', 201)])));
        $this->assertSame(0, SaleVoid::count());
    }

    public function test_cannot_void_twice_or_after_a_return(): void
    {
        $this->assertSame('acknowledged', $this->outcome($this->voidOp('v1', $this->approve()->json('token'))));
        $this->assertSame('rejected', $this->outcome($this->voidOp('v2', $this->approve()->json('token'))), 'sudah void');

        $this->sale('sale-3', 3);
        $this->sync('ret', 'return', [
            'shift_id' => 'open', 'sale_id' => 'sale-3', 'return_no' => 'RTN-'.$this->device->code.'-20261209-0001', 'created_at' => '2026-12-09T05:00:00.000Z',
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'total' => 5000,
            'lines' => [['line_index' => 0, 'qty' => 1, 'amount' => 5000, 'condition' => 'resellable']], 'refunds' => [['method' => 'cash', 'amount' => 5000]],
        ])->assertJsonPath('results.0.status', 'acknowledged');
        $tokenSale3 = $this->approve('sale-3')->json('token');
        $this->assertSame('rejected', $this->outcome($this->voidOp('v3', $tokenSale3, ['sale_id' => 'sale-3'])), 'sudah ada retur');
    }

    public function test_a_voided_sale_cannot_be_returned(): void
    {
        $this->voidOp('v1', $this->approve()->json('token'));
        $this->sync('ret', 'return', [
            'shift_id' => 'open', 'sale_id' => 'sale-1', 'return_no' => 'RTN-'.$this->device->code.'-20261209-0001', 'created_at' => '2026-12-09T05:00:00.000Z',
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'total' => 5000,
            'lines' => [['line_index' => 0, 'qty' => 1, 'amount' => 5000, 'condition' => 'resellable']], 'refunds' => [['method' => 'cash', 'amount' => 5000]],
        ])->assertJsonPath('results.0.status', 'rejected');
    }

    public function test_void_after_the_shift_closed_is_rejected_but_before_closing_it_is_accepted_even_if_it_arrives_late(): void
    {
        $this->sync('close', 'shift_close', ['shift_id' => 'open', 'closed_at' => '2026-12-09T10:00:00.000Z', 'counted_cash' => 106000, 'sales_count' => 1, 'movements_count' => 0, 'returns_count' => 0, 'voids_count' => 1, 'cashier_id' => $this->cashier->id]);
        $token = $this->approve()->json('token');

        // kejadian setelah penutupan: ditolak
        $this->assertSame('rejected', $this->outcome($this->voidOp('late', $token, ['created_at' => '2026-12-09T10:00:01.000Z'])));
        // kejadian sebelum penutupan walau tiba sesudahnya: diterima (token dinilai terhadap waktu persetujuan, jadi atur dari situ)
        Approval::query()->update(['issued_at' => '2026-12-09T09:00:00']);
        $this->assertSame('acknowledged', $this->outcome($this->voidOp('inside', $token, ['created_at' => '2026-12-09T09:01:00.000Z'])));
    }

    public function test_void_must_be_processed_in_the_shift_of_the_sale(): void
    {
        $this->sync('close', 'shift_close', ['shift_id' => 'open', 'closed_at' => '2026-12-09T10:00:00.000Z', 'counted_cash' => 106000, 'sales_count' => 1, 'movements_count' => 0, 'returns_count' => 0, 'voids_count' => 0, 'cashier_id' => $this->cashier->id]);
        $this->sync('open2', 'shift_open', ['opened_at' => '2026-12-10T02:00:00.000Z', 'opening_float' => 0, 'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code]);
        $token = $this->approve()->json('token');

        $r = $this->voidOp('v1', $token, ['shift_id' => 'open2', 'created_at' => Approval::firstOrFail()->issued_at->copy()->addMinute()->toIso8601String()]);
        $r->assertJsonPath('results.0.status', 'rejected');
        $this->assertStringContainsString('gunakan retur', $r->json('results.0.errors.0').' '.implode(' ', $r->json('results.0.errors')));
    }

    public function test_unknown_sale_or_shift_is_retry(): void
    {
        $token = $this->approve()->json('token');
        $this->assertSame('retry', $this->outcome($this->voidOp('a', $token, ['sale_id' => 'sale-belum-tiba'])));
        $this->assertSame('retry', $this->outcome($this->voidOp('b', $token, ['shift_id' => 'shift-belum-tiba'])));
    }

    public function test_identity_rules_and_duplicates(): void
    {
        $token = $this->approve()->json('token');
        $this->assertSame('rejected', $this->outcome($this->voidOp('a', $token, ['cashier_id' => $this->manager->id])));
        $this->assertSame('rejected', $this->outcome($this->voidOp('b', $token, ['device_code' => 'ZZ'])));

        $this->assertSame('acknowledged', $this->outcome($this->voidOp('ok', $token)));
        $this->assertSame('duplicate', $this->outcome($this->voidOp('ok', $token)));
        $this->assertSame(1, SaleVoid::count());
    }

    public function test_shift_close_claims_voids_for_reconciliation(): void
    {
        $this->sync('close', 'shift_close', ['shift_id' => 'open', 'closed_at' => now()->addDay()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'counted_cash' => 100000, 'sales_count' => 1, 'movements_count' => 0, 'returns_count' => 0, 'voids_count' => 1, 'cashier_id' => $this->cashier->id]);
        $this->assertFalse(Shift::firstOrFail()->reconciled(), 'void yang diklaim belum tiba');
        $this->assertSame(-6000, Shift::firstOrFail()->variance()); // sementara tampak kurang: tunai void belum dikeluarkan dari harapan

        $token = $this->approve()->json('token');
        $this->assertSame('acknowledged', $this->outcome($this->voidOp('v1', $token)));
        $this->assertTrue(Shift::firstOrFail()->reconciled());
        $this->assertSame(0, Shift::firstOrFail()->variance());
    }

    public function test_lookup_reports_the_void_status(): void
    {
        $this->voidOp('v1', $this->approve()->json('token'));
        $this->withToken($this->token)->getJson('/api/sales/lookup?receipt_no=TKN-'.$this->device->code.'-20261209-0001')
            ->assertOk()->assertJsonPath('status', 'void');
    }

    /** Fixture yang sama dipakai tes klien: bila bentuk payload void klien berubah, salah satu tes ini gagal. */
    public function test_void_payload_from_the_shared_contract_fixture_is_accepted(): void
    {
        $fx = json_decode(file_get_contents(base_path('../docs/contract/void-sync.json')), true);
        $this->sale('fixture-sale-2', 2);

        $token = $this->approve('fixture-sale-2')->json('token');
        Approval::query()->update(['issued_at' => '2026-12-09T04:59:00']); // fixture: void bertanggal 05:00Z

        $payload = $fx['payload'];
        $payload['cashier_id'] = $this->cashier->id;
        $payload['shift_id'] = 'open'; // id shift dan kode perangkat pada tes ini; bentuk payload-lah yang diuji
        $payload['device_code'] = $this->device->code;
        $payload['approval_token'] = $token;

        $this->sync($fx['row']['id'], 'sale_void', $payload)->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertSame('void', Sale::where('client_id', 'fixture-sale-2')->firstOrFail()->status);
    }
}
