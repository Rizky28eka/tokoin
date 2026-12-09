<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Item;
use App\Models\SaleReturn;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\Unit;
use App\Models\User;
use App\Support\Refund;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class ReturnSyncTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private User $cashier;

    private string $token;

    private int $mieId;

    private int $tehId;

    private int $unitId;

    /** Struk asli: Mie 3 x 2.000 = 6.000 dan Teh 1 x 4.000 = 4.000; total 10.000 dibayar tunai 5.000 + QRIS 5.000. */
    protected function setUp(): void
    {
        parent::setUp();
        $pcs = Unit::create(['name' => 'pcs']);
        $this->unitId = $pcs->id;
        $this->mieId = Item::create(['code' => 'M', 'name' => 'Mie', 'base_unit_id' => $pcs->id, 'price' => 2000, 'cost' => 1500])->id;
        $this->tehId = Item::create(['code' => 'T', 'name' => 'Teh', 'base_unit_id' => $pcs->id, 'price' => 4000, 'cost' => 3000])->id;
        [$this->cashier, $this->token] = $this->signIn(Role::Cashier);

        $this->sync('open', 'shift_open', ['opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 100000, 'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code]);
        $this->sale();
    }

    private function sync(string $id, string $type, array $payload): TestResponse
    {
        return $this->withToken($this->token)->postJson('/api/sync', ['operations' => [['id' => $id, 'type' => $type, 'payload' => $payload]]]);
    }

    private function sale(array $o = []): void
    {
        $payload = array_merge([
            'shift_id' => 'open', 'receipt_no' => 'TKN-'.$this->device->code.'-20261209-0001', 'created_at' => '2026-12-09T03:00:00.000Z',
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'customer_group_id' => null,
            'subtotal' => 10000, 'line_discounts' => 0, 'cart_discount' => 0, 'rounding' => 0, 'total' => 10000,
            'payments' => [['method' => 'cash', 'amount' => 5000, 'tendered' => 5000, 'change' => 0], ['method' => 'qris', 'amount' => 5000]],
            'lines' => [
                ['itemId' => $this->mieId, 'name' => 'Mie', 'unitId' => $this->unitId, 'qty' => 3, 'baseQty' => 3, 'unitPrice' => 2000, 'listPrice' => 2000, 'subtotal' => 6000, 'discount' => 0, 'total' => 6000],
                ['itemId' => $this->tehId, 'name' => 'Teh', 'unitId' => $this->unitId, 'qty' => 1, 'baseQty' => 1, 'unitPrice' => 4000, 'listPrice' => 4000, 'subtotal' => 4000, 'discount' => 0, 'total' => 4000],
            ],
        ], $o);
        $this->sync('sale-1', 'sale', $payload)->assertJsonPath('results.0.status', 'acknowledged');
    }

    private function outcome(TestResponse $r): string
    {
        return $r->json('results.0.status');
    }

    /** Retur sah bawaan: 1 Mie (refund 2.000) tunai. */
    private function ret(string $id = 'r1', array $o = [], string $saleId = 'sale-1'): TestResponse
    {
        static $n = 0;
        $payload = array_merge([
            'shift_id' => 'open', 'sale_id' => $saleId, 'return_no' => sprintf('RTN-%s-20261210-%04d', $this->device->code, ++$n),
            'created_at' => '2026-12-10T03:00:00.000Z', 'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code,
            'total' => 2000,
            'lines' => [['line_index' => 0, 'qty' => 1, 'amount' => 2000, 'condition' => 'resellable']],
            'refunds' => [['method' => 'cash', 'amount' => 2000]],
        ], $o);

        return $this->sync($id, 'return', $payload);
    }

    // ---- dasar

    public function test_valid_return_is_acknowledged_stored_and_duplicate_is_ignored(): void
    {
        $this->assertSame('acknowledged', $this->outcome($this->ret('r1')));
        $this->assertSame('duplicate', $this->outcome($this->ret('r1')));

        $this->assertSame(1, SaleReturn::count());
        $r = SaleReturn::with(['lines', 'refunds'])->first();
        $this->assertSame(2000, $r->total);
        $this->assertSame('resellable', $r->lines[0]->condition);
        $this->assertSame([['cash', 2000]], $r->refunds->map(fn ($x) => [$x->method, $x->amount])->all());
    }

    public function test_cash_refund_reduces_the_drawer_of_the_shift_that_processed_it(): void
    {
        $shift = Shift::firstOrFail();
        $before = $shift->expectedCash(); // 100.000 + tunai 5.000
        $this->assertSame(105000, $before);

        $this->ret('r1');
        $this->assertSame(103000, Shift::firstOrFail()->expectedCash());
        $this->assertSame(2000, Shift::firstOrFail()->cashRefunds());
    }

    public function test_qris_refund_does_not_touch_the_drawer(): void
    {
        $this->ret('r1', ['refunds' => [['method' => 'qris', 'amount' => 2000]]]);
        $this->assertSame(105000, Shift::firstOrFail()->expectedCash());
    }

    // ---- nilai dan jumlah

    public function test_server_checks_refund_amounts_it_does_not_trust_the_device(): void
    {
        $bad = [
            'nilai baris palsu' => ['lines' => [['line_index' => 0, 'qty' => 1, 'amount' => 6000, 'condition' => 'resellable']], 'total' => 6000, 'refunds' => [['method' => 'cash', 'amount' => 6000]]],
            'total tidak sama jumlah baris' => ['total' => 2500, 'refunds' => [['method' => 'cash', 'amount' => 2500]]],
            'dana kembali tidak sama total' => ['refunds' => [['method' => 'cash', 'amount' => 1000]]],
            'dana kembali kelebihan' => ['refunds' => [['method' => 'cash', 'amount' => 2000], ['method' => 'qris', 'amount' => 500]]],
        ];
        foreach ($bad as $label => $o) {
            $this->assertSame('rejected', $this->outcome($this->ret(uniqid(), $o)), $label);
        }
        $this->assertSame(0, SaleReturn::count());
    }

    public function test_quantity_cannot_exceed_what_was_bought_minus_what_was_already_returned(): void
    {
        $this->assertSame('rejected', $this->outcome($this->ret('r0', ['total' => 8000, 'lines' => [['line_index' => 0, 'qty' => 4, 'amount' => 8000, 'condition' => 'resellable']], 'refunds' => [['method' => 'cash', 'amount' => 8000]]])), 'melebihi pembelian');

        $this->assertSame('acknowledged', $this->outcome($this->ret('r1', ['total' => 4000, 'lines' => [['line_index' => 0, 'qty' => 2, 'amount' => 4000, 'condition' => 'resellable']], 'refunds' => [['method' => 'cash', 'amount' => 4000]]])));
        $this->assertSame('rejected', $this->outcome($this->ret('r2', ['total' => 4000, 'lines' => [['line_index' => 0, 'qty' => 2, 'amount' => 4000, 'condition' => 'resellable']], 'refunds' => [['method' => 'cash', 'amount' => 4000]]])), 'sisa hanya 1');
        $this->assertSame('acknowledged', $this->outcome($this->ret('r3', ['refunds' => [['method' => 'qris', 'amount' => 2000]]])), 'sisa 1 masih boleh (tunai sudah hampir habis, lewat QRIS)');
        $this->assertSame('rejected', $this->outcome($this->ret('r4', ['refunds' => [['method' => 'qris', 'amount' => 2000]]])), 'sudah habis');
        $this->assertSame(2, SaleReturn::count());
    }

    public function test_return_line_rules(): void
    {
        $bad = [
            'baris struk tidak ada' => ['lines' => [['line_index' => 9, 'qty' => 1, 'amount' => 2000, 'condition' => 'resellable']]],
            'jumlah nol' => ['lines' => [['line_index' => 0, 'qty' => 0, 'amount' => 0, 'condition' => 'resellable']], 'total' => 0],
            'kondisi tidak dikenal' => ['lines' => [['line_index' => 0, 'qty' => 1, 'amount' => 2000, 'condition' => 'hilang']]],
            'tanpa baris' => ['lines' => []],
            'baris sama dua kali' => ['total' => 4000, 'lines' => [
                ['line_index' => 0, 'qty' => 1, 'amount' => 2000, 'condition' => 'resellable'],
                ['line_index' => 0, 'qty' => 1, 'amount' => 2000, 'condition' => 'damaged'],
            ], 'refunds' => [['method' => 'cash', 'amount' => 4000]]],
            'jumlah pecahan' => ['lines' => [['line_index' => 0, 'qty' => 1.5, 'amount' => 2000, 'condition' => 'resellable']]],
        ];
        foreach ($bad as $label => $o) {
            $this->assertSame('rejected', $this->outcome($this->ret(uniqid(), $o)), $label);
        }
        $this->assertSame(0, SaleReturn::count());
    }

    public function test_full_return_in_pieces_refunds_exactly_the_receipt_total_including_cart_discount_and_rounding(): void
    {
        // struk kedua: 2 baris 3.333 + 3.334, diskon keranjang 100, pembulatan +50 => total 6.617+50 = 6.617? hitung: 6667 − 100 + 50 = 6617
        $this->sync('sale-2', 'sale', [
            'shift_id' => 'open', 'receipt_no' => 'TKN-'.$this->device->code.'-20261209-0002', 'created_at' => '2026-12-09T04:00:00.000Z',
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'customer_group_id' => null,
            'subtotal' => 6667, 'line_discounts' => 0, 'cart_discount' => 100, 'rounding' => 50, 'total' => 6617,
            'payments' => [['method' => 'cash', 'amount' => 6617, 'tendered' => 6617, 'change' => 0]],
            'lines' => [
                ['itemId' => $this->mieId, 'name' => 'Mie', 'unitId' => $this->unitId, 'qty' => 3, 'baseQty' => 3, 'unitPrice' => 1111, 'listPrice' => 1111, 'subtotal' => 3333, 'discount' => 0, 'total' => 3333],
                ['itemId' => $this->tehId, 'name' => 'Teh', 'unitId' => $this->unitId, 'qty' => 2, 'baseQty' => 2, 'unitPrice' => 1667, 'listPrice' => 1667, 'subtotal' => 3334, 'discount' => 0, 'total' => 3334],
            ],
        ])->assertJsonPath('results.0.status', 'acknowledged');

        $alloc = Refund::allocate([3333, 3334], 6617);
        $this->assertSame(6617, array_sum($alloc));

        $sum = 0;
        foreach ([[0, 1], [1, 1], [0, 2], [1, 1]] as $k => [$line, $qty]) {
            $qtyLine = $line === 0 ? 3 : 2;
            static $done = [0, 0];
            $amount = Refund::amount($alloc[$line], $qtyLine, $done[$line], $qty);
            $done[$line] += $qty;
            $sum += $amount;
            $this->assertSame('acknowledged', $this->outcome($this->ret("p$k", [
                'total' => $amount, 'lines' => [['line_index' => $line, 'qty' => $qty, 'amount' => $amount, 'condition' => 'resellable']],
                'refunds' => [['method' => 'cash', 'amount' => $amount]],
            ], 'sale-2')), "langkah $k");
        }
        $this->assertSame(6617, $sum, 'retur penuh bertahap = total struk persis');
    }

    // ---- metode pengembalian

    public function test_refund_must_go_through_the_methods_that_were_paid_within_their_amounts(): void
    {
        // dibayar tunai 5.000 dan QRIS 5.000
        $big = ['total' => 6000, 'lines' => [['line_index' => 0, 'qty' => 3, 'amount' => 6000, 'condition' => 'resellable']]];
        $this->assertSame('rejected', $this->outcome($this->ret('a', $big + ['refunds' => [['method' => 'cash', 'amount' => 6000]]])), 'tunai melebihi 5.000');
        $this->assertSame('rejected', $this->outcome($this->ret('b', $big + ['refunds' => [['method' => 'qris', 'amount' => 6000]]])), 'QRIS melebihi 5.000');
        $this->assertSame('acknowledged', $this->outcome($this->ret('c', $big + ['refunds' => [['method' => 'cash', 'amount' => 3000], ['method' => 'qris', 'amount' => 3000]]])), 'terpisah dalam batas');
    }

    public function test_refund_through_a_method_the_sale_never_used_is_rejected(): void
    {
        $this->sync('sale-3', 'sale', [
            'shift_id' => 'open', 'receipt_no' => 'TKN-'.$this->device->code.'-20261209-0003', 'created_at' => '2026-12-09T05:00:00.000Z',
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'customer_group_id' => null,
            'subtotal' => 4000, 'line_discounts' => 0, 'cart_discount' => 0, 'rounding' => 0, 'total' => 4000,
            'payments' => [['method' => 'cash', 'amount' => 4000, 'tendered' => 4000, 'change' => 0]],
            'lines' => [['itemId' => $this->tehId, 'name' => 'Teh', 'unitId' => $this->unitId, 'qty' => 1, 'baseQty' => 1, 'unitPrice' => 4000, 'listPrice' => 4000, 'subtotal' => 4000, 'discount' => 0, 'total' => 4000]],
        ])->assertJsonPath('results.0.status', 'acknowledged');

        $o = ['total' => 4000, 'lines' => [['line_index' => 0, 'qty' => 1, 'amount' => 4000, 'condition' => 'damaged']], 'refunds' => [['method' => 'qris', 'amount' => 4000]]];
        $this->assertSame('rejected', $this->outcome($this->ret('q', $o, 'sale-3')));
    }

    public function test_method_caps_are_shared_across_several_returns_of_the_same_receipt(): void
    {
        $three = fn (int $q) => ['total' => 2000 * $q, 'lines' => [['line_index' => 0, 'qty' => $q, 'amount' => 2000 * $q, 'condition' => 'resellable']]];
        $this->assertSame('acknowledged', $this->outcome($this->ret('a', $three(2) + ['refunds' => [['method' => 'cash', 'amount' => 4000]]])));
        // tunai tersisa 1.000 saja
        $this->assertSame('rejected', $this->outcome($this->ret('b', $three(1) + ['refunds' => [['method' => 'cash', 'amount' => 2000]]])));
        $this->assertSame('acknowledged', $this->outcome($this->ret('c', $three(1) + ['refunds' => [['method' => 'cash', 'amount' => 1000], ['method' => 'qris', 'amount' => 1000]]])));
    }

    // ---- batas waktu

    public function test_return_window(): void
    {
        // struk 9 Des 03:00; batas bawaan 7 hari
        $this->assertSame('acknowledged', $this->outcome($this->ret('ok', ['created_at' => '2026-12-16T03:00:00.000Z'])), 'tepat 7 hari');
        $this->assertSame('rejected', $this->outcome($this->ret('late', ['created_at' => '2026-12-16T03:00:01.000Z'])), 'lewat sedikit');
        $this->assertSame('rejected', $this->outcome($this->ret('early', ['created_at' => '2026-12-09T02:59:00.000Z'])), 'sebelum penjualan');
    }

    public function test_return_window_follows_the_setting_and_zero_disables_returns(): void
    {
        Setting::create(['key' => 'return_window_days', 'value' => 30]);
        $this->assertSame('acknowledged', $this->outcome($this->ret('ok', ['created_at' => '2026-12-30T03:00:00.000Z'])));

        Setting::where('key', 'return_window_days')->update(['value' => json_encode(0)]);
        $this->assertSame('rejected', $this->outcome($this->ret('no', ['created_at' => '2026-12-09T03:00:01.000Z'])));
    }

    // ---- urutan tiba dan identitas

    public function test_unknown_sale_or_shift_is_retry_then_works_after_it_arrives(): void
    {
        $this->assertSame('retry', $this->outcome($this->ret('r1', [], 'sale-belum-tiba')));
        $this->assertSame('retry', $this->outcome($this->ret('r2', ['shift_id' => 'shift-belum-tiba'])));
        $this->assertSame(0, SaleReturn::count());
        $this->assertSame('acknowledged', $this->outcome($this->ret('r1')));
    }

    public function test_identity_rules(): void
    {
        $other = User::factory()->role(Role::Manager)->create();
        $this->assertSame('rejected', $this->outcome($this->ret('a', ['cashier_id' => $other->id])), 'kasir lain');
        $this->assertSame('rejected', $this->outcome($this->ret('b', ['device_code' => 'ZZ'])), 'perangkat lain');
        $this->assertSame('rejected', $this->outcome($this->ret('c', ['return_no' => 'RTN-ZZ-20261210-0001'])), 'nomor perangkat lain');
        $this->assertSame('rejected', $this->outcome($this->ret('d', ['return_no' => 'TKN-A1-20261210-0001'])), 'bukan nomor retur');
        $this->assertSame('rejected', $this->outcome($this->ret('e', ['created_at' => '2026-12-09T01:00:00.000Z'])), 'sebelum shift dibuka');
        $this->assertSame(0, SaleReturn::count());
    }

    public function test_return_number_must_be_unique(): void
    {
        $this->assertSame('acknowledged', $this->outcome($this->ret('a', ['return_no' => 'RTN-'.$this->device->code.'-20261210-0099'])));
        $this->assertSame('rejected', $this->outcome($this->ret('b', ['return_no' => 'RTN-'.$this->device->code.'-20261210-0099'])));
    }

    public function test_return_cannot_be_processed_in_a_closed_shift(): void
    {
        $this->sync('close', 'shift_close', ['shift_id' => 'open', 'closed_at' => '2026-12-09T10:00:00.000Z', 'counted_cash' => 105000, 'sales_count' => 1, 'movements_count' => 0, 'returns_count' => 0, 'voids_count' => 0, 'cashier_id' => $this->cashier->id]);
        $this->assertSame('rejected', $this->outcome($this->ret('a', ['created_at' => '2026-12-10T03:00:00.000Z'])), 'shift sudah tutup pada waktu itu');
    }

    // ---- pencarian struk dan laporan

    public function test_lookup_returns_lines_with_returned_quantities_and_method_balances_without_costs(): void
    {
        $this->ret('r1', ['refunds' => [['method' => 'cash', 'amount' => 2000]]]);

        $r = $this->withToken($this->token)->getJson('/api/sales/lookup?receipt_no=TKN-'.$this->device->code.'-20261209-0001')->assertOk();

        $this->assertSame('sale-1', $r->json('id'));
        $this->assertSame(10000, $r->json('total'));
        $this->assertSame(7, $r->json('window_days'));
        $this->assertSame([1, 0], array_column($r->json('lines'), 'returned_qty'));
        $this->assertSame(['cash' => 5000, 'qris' => 5000, 'kasbon' => 0], $r->json('paid'));
        $this->assertSame(['cash' => 2000, 'qris' => 0, 'kasbon' => 0], $r->json('refunded'));
        $this->assertStringNotContainsString('cost', $r->getContent());
    }

    public function test_lookup_unknown_receipt_is_404_with_a_clear_message(): void
    {
        $this->withToken($this->token)->getJson('/api/sales/lookup?receipt_no=TKN-ZZ-20260101-0001')->assertNotFound()
            ->assertJsonPath('message', 'Struk tidak ditemukan di server. Mungkin belum tersinkron.');
        $this->withToken($this->token)->getJson('/api/sales/lookup')->assertStatus(422);
    }

    public function test_shift_report_shows_cash_refunds_and_variance_includes_them(): void
    {
        $this->ret('r1');
        $this->sync('close', 'shift_close', ['shift_id' => 'open', 'closed_at' => '2026-12-10T10:00:00.000Z', 'counted_cash' => 103000, 'sales_count' => 1, 'movements_count' => 0, 'returns_count' => 0, 'voids_count' => 0, 'cashier_id' => $this->cashier->id]);
        $this->app['auth']->forgetGuards();

        [, $owner] = $this->signIn(Role::Owner, 'pemilik');
        $row = $this->withToken($owner)->getJson('/api/shifts')->assertOk()->json('data.0');
        $this->assertSame(2000, $row['cash_refunds']);
        $this->assertSame(103000, $row['expected_cash']);
        $this->assertSame(0, $row['variance']);
    }

    public function test_shift_is_not_reconciled_until_the_returns_it_claims_have_arrived(): void
    {
        // perangkat menutup shift dengan klaim 1 retur yang belum tiba (offline)
        $this->sync('close', 'shift_close', ['shift_id' => 'open', 'closed_at' => '2026-12-11T10:00:00.000Z', 'counted_cash' => 103000, 'sales_count' => 1, 'movements_count' => 0, 'returns_count' => 1, 'voids_count' => 0, 'cashier_id' => $this->cashier->id])
            ->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertFalse(Shift::firstOrFail()->reconciled());
        // sementara tampak kurang 2.000: refund 2.000 yang sudah keluar dari laci belum tercatat di server
        $this->assertSame(-2000, Shift::firstOrFail()->variance());

        $this->assertSame('acknowledged', $this->outcome($this->ret('late-return')));
        $shift = Shift::firstOrFail();
        $this->assertTrue($shift->reconciled());
        $this->assertSame(0, $shift->variance());
    }
}
