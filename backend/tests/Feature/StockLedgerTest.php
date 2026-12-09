<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class StockLedgerTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private User $cashier;

    private string $token;

    private Item $mie;

    private Item $teh;

    private Unit $pcs;

    private Unit $karton;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pcs = Unit::create(['name' => 'pcs']);
        $this->karton = Unit::create(['name' => 'karton']);
        $this->mie = Item::create(['code' => 'M', 'name' => 'Mie', 'base_unit_id' => $this->pcs->id, 'price' => 3500, 'cost' => 2800]);
        $this->mie->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 40, 'price' => 130000]);
        $this->teh = Item::create(['code' => 'T', 'name' => 'Teh', 'base_unit_id' => $this->pcs->id, 'price' => 5000, 'cost' => 4000]);
        [$this->cashier, $this->token] = $this->signIn(Role::Cashier);
        $this->sync('open', 'shift_open', ['opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 0, 'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code]);
    }

    private function sync(string $id, string $type, array $payload, ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)->postJson('/api/sync', ['operations' => [['id' => $id, 'type' => $type, 'payload' => $payload]]]);
    }

    private function stock(Item $i): int
    {
        return (int) $i->fresh()->stock_qty;
    }

    private function stockUp(Item $i, int $qty): void
    {
        StockLedger::post($i->id, $qty, 'adjustment', 'seed:'.$i->id.':'.++$this->n, now()->subYear());
    }

    /** Jual Mie dalam pcs atau karton dan/atau Teh. $lines: [item, unit, qty]. Dibayar tunai pas. */
    private function sell(string $id, array $lines): TestResponse
    {
        $built = [];
        $total = 0;
        foreach ($lines as [$item, $unit, $qty]) {
            $factor = $unit->id === $this->karton->id ? 40 : 1;
            $price = $unit->id === $this->karton->id ? 130000 : $item->price;
            $built[] = ['itemId' => $item->id, 'name' => $item->name, 'unitId' => $unit->id, 'qty' => $qty, 'baseQty' => $qty * $factor,
                'unitPrice' => $price, 'listPrice' => $price, 'subtotal' => $price * $qty, 'discount' => 0, 'total' => $price * $qty];
            $total += $price * $qty;
        }

        return $this->sync($id, 'sale', [
            'shift_id' => 'open', 'receipt_no' => sprintf('TKN-%s-20261209-%04d', $this->device->code, ++$this->n), 'created_at' => '2026-12-09T03:00:00.000Z',
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'customer_group_id' => null,
            'subtotal' => $total, 'line_discounts' => 0, 'cart_discount' => 0, 'rounding' => 0, 'total' => $total,
            'payments' => [['method' => 'cash', 'amount' => $total, 'tendered' => $total, 'change' => 0]], 'lines' => $built,
        ]);
    }

    private function returnLine(string $id, string $saleId, int $lineIndex, int $qty, int $amount, string $condition = 'resellable'): TestResponse
    {
        return $this->sync($id, 'return', [
            'shift_id' => 'open', 'sale_id' => $saleId, 'return_no' => sprintf('RTN-%s-20261210-%04d', $this->device->code, ++$this->n), 'created_at' => '2026-12-10T03:00:00.000Z',
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'total' => $amount,
            'lines' => [['line_index' => $lineIndex, 'qty' => $qty, 'amount' => $amount, 'condition' => $condition]], 'refunds' => [['method' => 'cash', 'amount' => $amount]],
        ]);
    }

    private function verdict(TestResponse $r): string
    {
        return $r->json('results.0.status');
    }

    // ---- penjualan

    public function test_a_sale_takes_base_units_out_of_stock_including_unit_conversion(): void
    {
        $this->stockUp($this->mie, 500);
        $this->sell('s1', [[$this->mie, $this->karton, 2], [$this->teh, $this->pcs, 3]]);

        $this->assertSame(500 - 80, $this->stock($this->mie)); // 2 karton = 80 pcs
        $this->assertSame(-3, $this->stock($this->teh));
        $m = StockMovement::where('type', 'sale')->where('item_id', $this->mie->id)->firstOrFail();
        $this->assertSame(-80, $m->quantity);
        $this->assertSame($this->cashier->id, $m->user_id);
        $this->assertSame($this->device->id, $m->device_id);
        $this->assertSame('2026-12-09 03:00:00', $m->getRawOriginal('occurred_at')); // waktu KEJADIAN
    }

    public function test_replaying_the_same_sale_never_takes_stock_twice(): void
    {
        $this->stockUp($this->teh, 10);
        $this->sell('s1', [[$this->teh, $this->pcs, 4]]);
        $payload = $this->sell('s1', [[$this->teh, $this->pcs, 4]]);

        $this->assertSame('duplicate', $this->verdict($payload));
        $this->assertSame(6, $this->stock($this->teh));
        $this->assertSame(1, StockMovement::where('type', 'sale')->count());
    }

    public function test_a_rejected_sale_moves_no_stock(): void
    {
        $this->stockUp($this->teh, 10);
        $bad = $this->sync('bad', 'sale', ['shift_id' => 'open', 'receipt_no' => 'rusak']);
        $this->assertSame('rejected', $this->verdict($bad));
        $this->assertSame(10, $this->stock($this->teh));
        $this->assertSame(1, StockMovement::count()); // hanya stok awal
    }

    public function test_an_offline_sale_that_oversells_is_accepted_and_stock_goes_negative_but_stays_explained(): void
    {
        $this->stockUp($this->teh, 2);
        $this->assertSame('acknowledged', $this->verdict($this->sell('s1', [[$this->teh, $this->pcs, 5]])));

        $this->assertSame(-3, $this->stock($this->teh));
        $this->assertSame(-3, StockLedger::balance($this->teh->id));
        $this->assertSame([], StockLedger::drift());
    }

    // ---- void

    public function test_voiding_a_sale_puts_the_goods_back_exactly_once(): void
    {
        $this->stockUp($this->mie, 500);
        $this->sell('s1', [[$this->mie, $this->karton, 1]]); // -40
        $this->assertSame(460, $this->stock($this->mie));

        $this->app['auth']->forgetGuards();
        User::factory()->role(Role::Manager)->create(['username' => 'manajer', 'pin' => '654321']);
        [, $token] = [null, $this->token];
        $approval = $this->withToken($token)->postJson('/api/approvals', ['username' => 'manajer', 'pin' => '654321', 'purpose' => 'void', 'sale_id' => 's1'])->json('token');
        $op = ['sale_id' => 's1', 'shift_id' => 'open', 'created_at' => now()->toIso8601String(), 'cashier_id' => $this->cashier->id,
            'device_code' => $this->device->code, 'reason' => 'salah input', 'approval_token' => $approval];

        $this->assertSame('acknowledged', $this->verdict($this->sync('v1', 'sale_void', $op)));
        $this->assertSame(500, $this->stock($this->mie));
        $this->assertSame('duplicate', $this->verdict($this->sync('v1', 'sale_void', $op)));
        $this->assertSame(500, $this->stock($this->mie), 'void yang diulang tidak mengembalikan dua kali');
        $this->assertSame(1, StockMovement::where('type', 'sale_void')->count());
    }

    // ---- retur

    public function test_resellable_return_restocks_in_base_units_of_the_sold_unit(): void
    {
        $this->stockUp($this->mie, 500);
        $this->sell('s1', [[$this->mie, $this->karton, 2]]); // -80 => 420
        $this->assertSame('acknowledged', $this->verdict($this->returnLine('r1', 's1', 0, 1, 130000))); // 1 karton = +40

        $this->assertSame(460, $this->stock($this->mie));
        $this->assertSame(40, StockMovement::where('type', 'return_in')->firstOrFail()->quantity);
    }

    public function test_damaged_return_leaves_net_stock_unchanged_but_keeps_a_trail(): void
    {
        $this->stockUp($this->teh, 10);
        $this->sell('s1', [[$this->teh, $this->pcs, 2]]); // 8
        $this->returnLine('r1', 's1', 0, 1, 5000, 'damaged');

        $this->assertSame(8, $this->stock($this->teh), 'barang rusak tidak menambah stok yang bisa dijual');
        $this->assertEquals(['return_in' => 1, 'damaged_out' => -1], StockMovement::whereIn('type', ['return_in', 'damaged_out'])->pluck('quantity', 'type')->all());
    }

    public function test_a_rejected_return_moves_no_stock(): void
    {
        $this->stockUp($this->teh, 10);
        $this->sell('s1', [[$this->teh, $this->pcs, 1]]);
        $this->assertSame('rejected', $this->verdict($this->returnLine('r1', 's1', 0, 5, 25000))); // lebih dari yang dibeli
        $this->assertSame(9, $this->stock($this->teh));
    }

    // ---- invarian

    public function test_balance_always_equals_the_sum_of_movements_over_a_random_history(): void
    {
        mt_srand(2026);
        $this->stockUp($this->mie, 300);
        $this->stockUp($this->teh, 300);
        $sales = [];

        foreach (range(1, 25) as $i) {
            $roll = mt_rand(1, 10);
            if ($roll <= 6 || ! $sales) {
                $item = mt_rand(0, 1) ? $this->mie : $this->teh;
                $unit = $item->id === $this->mie->id && mt_rand(0, 1) ? $this->karton : $this->pcs;
                $qty = mt_rand(1, 3);
                $this->sell("s$i", [[$item, $unit, $qty]]);
                $sales["s$i"] = [$unit->id === $this->karton->id ? 130000 : $item->price, $qty];
            } elseif ($roll <= 8) {
                $id = array_rand($sales);
                [$unitPrice, $qty] = $sales[$id];
                $this->returnLine("r$i", $id, 0, 1, intdiv($unitPrice * $qty, $qty), mt_rand(0, 1) ? 'resellable' : 'damaged');
            } else {
                $this->withToken($this->token)->postJson('/api/stock/adjustments', [])->assertStatus(403);
            }
        }

        $this->assertSame([], StockLedger::drift());
        foreach ([$this->mie, $this->teh] as $item) {
            $this->assertSame(StockLedger::balance($item->id), $this->stock($item));
        }
        $this->artisan('tokoin:stock-check')->assertSuccessful();
    }

    public function test_stock_check_detects_a_balance_that_was_tampered_with(): void
    {
        $this->stockUp($this->teh, 10);
        Item::whereKey($this->teh->id)->update(['stock_qty' => 99]);

        $this->assertSame([$this->teh->id => ['stored' => 99, 'ledger' => 10]], StockLedger::drift());
        $this->artisan('tokoin:stock-check')->expectsOutputToContain('tersimpan 99, menurut mutasi 10')->assertFailed();
    }

    public function test_the_ledger_is_append_only_and_deduplicates_by_type_and_ref(): void
    {
        $this->assertTrue(StockLedger::post($this->teh->id, 5, 'adjustment', 'x:1', now()));
        $this->assertFalse(StockLedger::post($this->teh->id, 5, 'adjustment', 'x:1', now()), 'sama persis: tidak diposting lagi');
        $this->assertFalse(StockLedger::post($this->teh->id, 0, 'adjustment', 'x:2', now()), 'jumlah nol tidak membuat mutasi');
        $this->assertSame(5, $this->stock($this->teh));

        $m = StockMovement::firstOrFail();
        foreach ([fn () => $m->update(['quantity' => 99]), fn () => $m->delete()] as $try) {
            try {
                $try();
                $this->fail('Seharusnya ditolak.');
            } catch (LogicException) {
                $this->assertSame(5, StockMovement::firstOrFail()->quantity);
            }
        }
    }

    // ---- koreksi manual

    private function adjust(string $token, array $o = []): TestResponse
    {
        return $this->withToken($token)->postJson('/api/stock/adjustments', $o + ['client_id' => 'adj-'.++$this->n, 'item_id' => $this->teh->id, 'quantity' => -2, 'reason' => 'damaged']);
    }

    public function test_stock_clerk_adjusts_with_a_reason_and_it_is_audited_with_before_and_after(): void
    {
        $this->stockUp($this->teh, 10);
        $this->app['auth']->forgetGuards();
        [$clerk, $token] = $this->signIn(Role::StockClerk, 'gudang');

        $this->adjust($token, ['quantity' => -3, 'reason' => 'expired', 'note' => 'kedaluwarsa rak 2'])->assertCreated()->assertJsonPath('stock_qty', 7);

        $log = AuditLog::where('action', 'stock.adjusted')->firstOrFail();
        $this->assertSame($clerk->id, $log->user_id);
        $this->assertSame('expired: kedaluwarsa rak 2', $log->reason);
        $this->assertSame([-3, 10, 7], [$log->meta['delta'], $log->meta['before'], $log->meta['after']]);
        $this->assertSame('expired: kedaluwarsa rak 2', StockMovement::where('type', 'adjustment')->latest('id')->first()->reason);
    }

    public function test_adjustment_is_idempotent_by_client_id(): void
    {
        $this->stockUp($this->teh, 10);
        $this->app['auth']->forgetGuards();
        [, $token] = $this->signIn(Role::Owner, 'pemilik');

        $this->adjust($token, ['client_id' => 'dobel'])->assertCreated();
        $this->adjust($token, ['client_id' => 'dobel'])->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('stock_qty', 8);
        $this->assertSame(8, $this->stock($this->teh));
        $this->assertSame(1, AuditLog::where('action', 'stock.adjusted')->count());
    }

    public function test_reason_must_match_the_direction(): void
    {
        $this->stockUp($this->teh, 10);
        $this->app['auth']->forgetGuards();
        [, $token] = $this->signIn(Role::Owner, 'pemilik');

        $this->adjust($token, ['reason' => 'damaged', 'quantity' => 5])->assertStatus(422);   // rusak tidak menambah
        $this->adjust($token, ['reason' => 'lost', 'quantity' => 5])->assertStatus(422);
        $this->adjust($token, ['reason' => 'found', 'quantity' => -5])->assertStatus(422);    // ditemukan tidak mengurangi
        $this->adjust($token, ['reason' => 'correction', 'quantity' => -1])->assertCreated(); // koreksi bebas arah
        $this->adjust($token, ['reason' => 'correction', 'quantity' => 1])->assertCreated();
        $this->assertSame(10, $this->stock($this->teh));
    }

    public function test_adjustment_input_is_validated(): void
    {
        $this->app['auth']->forgetGuards();
        [, $token] = $this->signIn(Role::Owner, 'pemilik');

        $this->adjust($token, ['quantity' => 0])->assertStatus(422);
        $this->adjust($token, ['quantity' => 1.5])->assertStatus(422);
        $this->adjust($token, ['quantity' => 2000000, 'reason' => 'found'])->assertStatus(422);
        $this->adjust($token, ['reason' => 'dicuri'])->assertStatus(422);
        $this->adjust($token, ['item_id' => 99999])->assertStatus(422);
        $this->adjust($token, ['client_id' => 'pakai spasi!'])->assertStatus(422);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_opening_stock_is_owner_only_and_only_for_items_without_history(): void
    {
        $this->app['auth']->forgetGuards();
        [, $clerk] = $this->signIn(Role::StockClerk, 'gudang');
        $this->adjust($clerk, ['reason' => 'opening', 'quantity' => 50])->assertForbidden();
        $this->app['auth']->forgetGuards();

        [, $owner] = $this->signIn(Role::Owner, 'pemilik');
        $this->adjust($owner, ['reason' => 'opening', 'quantity' => 50])->assertCreated()->assertJsonPath('stock_qty', 50);
        $this->adjust($owner, ['reason' => 'opening', 'quantity' => 50])->assertStatus(422); // sudah ada riwayat
        $this->assertSame(50, $this->stock($this->teh));
    }

    public function test_a_cashier_cannot_adjust_stock(): void
    {
        $this->adjust($this->token)->assertForbidden();
        $this->assertSame(0, StockMovement::count());
    }

    // ---- penjelasan dan tampilan

    public function test_movement_history_explains_the_balance_with_a_running_total(): void
    {
        $this->stockUp($this->teh, 10);
        $this->sell('s1', [[$this->teh, $this->pcs, 3]]);
        $this->returnLine('r1', 's1', 0, 1, 5000);
        $this->app['auth']->forgetGuards();
        [, $owner] = $this->signIn(Role::Owner, 'pemilik');

        $r = $this->withToken($owner)->getJson('/api/stock/'.$this->teh->id.'/movements')->assertOk();

        $this->assertSame(8, $r->json('stock_qty')); // 10 - 3 + 1
        $this->assertTrue($r->json('explained'));
        $this->assertSame(['return_in', 'sale', 'adjustment'], array_column($r->json('movements'), 'type')); // terbaru dulu
        $this->assertSame([8, 7, 10], array_column($r->json('movements'), 'balance'));
        $this->assertCount(1, $this->withToken($owner)->getJson('/api/stock/'.$this->teh->id.'/movements?limit=1')->json('movements'));
    }

    public function test_movement_history_flags_a_balance_that_cannot_be_explained(): void
    {
        $this->stockUp($this->teh, 10);
        Item::whereKey($this->teh->id)->update(['stock_qty' => 3]);
        $this->app['auth']->forgetGuards();
        [, $owner] = $this->signIn(Role::Owner, 'pemilik');
        $this->withToken($owner)->getJson('/api/stock/'.$this->teh->id.'/movements')->assertJsonPath('explained', false);
    }

    public function test_everyone_who_sells_can_see_stock_and_changes_reach_incremental_sync(): void
    {
        $this->stockUp($this->teh, 10);
        $before = now()->subMinute()->toIso8601String();
        $this->sell('s1', [[$this->teh, $this->pcs, 4]]);

        $items = $this->withToken($this->token)->getJson('/api/items?updated_since='.urlencode($before))->assertOk()->json('items');
        $teh = collect($items)->firstWhere('id', $this->teh->id);
        $this->assertSame(6, $teh['stock_qty']); // kasir boleh melihat stok; ikut terbawa sinkron bertahap
        $this->assertArrayNotHasKey('cost', $teh);
    }

    public function test_stock_cannot_be_changed_through_the_item_api(): void
    {
        $this->stockUp($this->teh, 10);
        $this->app['auth']->forgetGuards();
        [, $owner] = $this->signIn(Role::Owner, 'pemilik');
        $this->withToken($owner)->patchJson('/api/items/'.$this->teh->id, ['stock_qty' => 9999, 'name' => 'Teh Baru'])->assertOk();
        $this->assertSame(10, $this->stock($this->teh));
        $this->assertSame('Teh Baru', $this->teh->fresh()->name);
    }
}
