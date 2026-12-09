<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\BatchAllocation;
use App\Models\Item;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Support\BatchLedger;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

/** Penjualan di tes ini bertanggal 2026-12-09 (lihat sell()); tanggal kedaluwarsa tetap agar tidak bergantung jam mesin. */
class BatchTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Unit $pcs;

    private Unit $karton;

    private Item $susu;

    private User $cashier;

    private string $token;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pcs = Unit::create(['name' => 'pcs']);
        $this->karton = Unit::create(['name' => 'karton']);
        $this->susu = $this->tracked('S', 'Susu', 6000, 4000);
        $this->susu->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 12, 'price' => 70000]);
        [$this->cashier, $this->token] = $this->signIn(Role::Cashier);
        $this->sync('open', 'shift_open', ['opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 0, 'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code]);
    }

    private function tracked(string $code, string $name, int $price, int $cost): Item
    {
        $i = Item::create(['code' => $code, 'name' => $name, 'base_unit_id' => $this->pcs->id, 'price' => $price, 'cost' => $cost]);
        $i->forceFill(['tracks_expiry' => true])->save();

        return $i->fresh();
    }

    /** Batch dengan stok sungguhan (buku besar stok ikut naik) tanpa lewat faktur. */
    private function batch(Item $item, string $expiry, int $qty, string $no = ''): Batch
    {
        $b = BatchLedger::receive($item->id, $no, $expiry, $qty, 'seed:'.++$this->n, now()->subYear());
        StockLedger::post($item->id, $qty, 'adjustment', 'seedstock:'.$this->n, now()->subYear());

        return $b;
    }

    private function left(Batch $b): int
    {
        return BatchLedger::remaining($b->id);
    }

    private function sync(string $id, string $type, array $payload): TestResponse
    {
        return $this->withToken($this->token)->postJson('/api/sync', ['operations' => [['id' => $id, 'type' => $type, 'payload' => $payload]]]);
    }

    private function sell(string $id, int $qty, ?Unit $unit = null, ?Item $item = null): TestResponse
    {
        $item ??= $this->susu;
        $unit ??= $this->pcs;
        $factor = $unit->id === $this->karton->id ? 12 : 1;
        $price = $unit->id === $this->karton->id ? 70000 : $item->price;

        return $this->sync($id, 'sale', [
            'shift_id' => 'open', 'receipt_no' => sprintf('TKN-%s-20261209-%04d', $this->device->code, ++$this->n), 'created_at' => '2026-12-09T03:00:00.000Z',
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'customer_group_id' => null,
            'subtotal' => $price * $qty, 'line_discounts' => 0, 'cart_discount' => 0, 'rounding' => 0, 'total' => $price * $qty,
            'payments' => [['method' => 'cash', 'amount' => $price * $qty, 'tendered' => $price * $qty, 'change' => 0]],
            'lines' => [['itemId' => $item->id, 'name' => $item->name, 'unitId' => $unit->id, 'qty' => $qty, 'baseQty' => $qty * $factor,
                'unitPrice' => $price, 'listPrice' => $price, 'subtotal' => $price * $qty, 'discount' => 0, 'total' => $price * $qty]],
        ]);
    }

    private function verdict(TestResponse $r): string
    {
        return $r->json('results.0.status');
    }

    // ---- FEFO pada penjualan

    public function test_a_sale_takes_from_the_batch_that_expires_first(): void
    {
        $late = $this->batch($this->susu, '2027-02-01', 10, 'L');
        $soon = $this->batch($this->susu, '2026-12-20', 10, 'S'); // dibuat belakangan, tetapi kedaluwarsa lebih dulu

        $this->assertSame('acknowledged', $this->verdict($this->sell('s1', 12)));

        $this->assertSame(0, $this->left($soon));
        $this->assertSame(8, $this->left($late));
    }

    public function test_a_sale_in_cartons_allocates_base_units(): void
    {
        $a = $this->batch($this->susu, '2026-12-20', 30);

        $this->sell('s1', 2, $this->karton); // 24 pcs

        $this->assertSame(6, $this->left($a));
    }

    public function test_an_expired_batch_is_never_allocated_but_the_day_of_expiry_is_still_sellable(): void
    {
        $expired = $this->batch($this->susu, '2026-12-08', 10, 'X');
        $today = $this->batch($this->susu, '2026-12-09', 5, 'T');
        $later = $this->batch($this->susu, '2026-12-30', 10, 'L');

        $this->sell('s1', 8);

        $this->assertSame(10, $this->left($expired), 'batch kedaluwarsa tidak disentuh');
        $this->assertSame(0, $this->left($today));
        $this->assertSame(7, $this->left($later));
    }

    public function test_overselling_past_the_good_batches_is_accepted_but_flagged_when_expired_stock_exists(): void
    {
        $this->batch($this->susu, '2026-12-08', 10, 'X');
        $good = $this->batch($this->susu, '2026-12-30', 3, 'G');

        $this->assertSame('acknowledged', $this->verdict($this->sell('s1', 5)), 'barang sudah keluar dari toko: tidak ditolak');

        $this->assertSame(0, $this->left($good));
        $log = AuditLog::where('action', 'sale.sold_from_expired')->sole();
        $this->assertSame($this->susu->id, $log->meta['item_id']);
        $this->assertSame(2, $log->meta['qty']);
        $this->assertSame($this->cashier->id, (int) $log->user_id);
        $this->assertSame([], StockLedger::drift());
    }

    public function test_overselling_without_any_expired_stock_is_not_flagged(): void
    {
        $this->batch($this->susu, '2026-12-30', 3);

        $this->sell('s1', 5);

        $this->assertSame(0, AuditLog::where('action', 'sale.sold_from_expired')->count());
    }

    public function test_items_that_do_not_track_expiry_are_untouched_by_batches(): void
    {
        $plain = Item::create(['code' => 'P', 'name' => 'Pulpen', 'base_unit_id' => $this->pcs->id, 'price' => 2000, 'cost' => 1000]);

        $this->assertSame('acknowledged', $this->verdict($this->sell('s1', 3, $this->pcs, $plain)));

        $this->assertSame(0, BatchAllocation::count());
    }

    public function test_replaying_a_sale_never_allocates_twice(): void
    {
        $b = $this->batch($this->susu, '2026-12-20', 10);

        $this->sell('s1', 4);
        $this->assertSame('duplicate', $this->verdict($this->sell('s1', 4)));

        $this->assertSame(6, $this->left($b));
    }

    public function test_a_batch_never_goes_negative_over_many_sales(): void
    {
        $a = $this->batch($this->susu, '2026-12-20', 7);
        $b = $this->batch($this->susu, '2026-12-25', 5);
        mt_srand(11);
        for ($i = 0; $i < 12; $i++) {
            $this->sell("r$i", mt_rand(1, 3));
        }

        $this->assertGreaterThanOrEqual(0, $this->left($a));
        $this->assertGreaterThanOrEqual(0, $this->left($b));
        $this->assertSame(0, $this->left($a) + $this->left($b), 'semua stok batch terpakai, sisanya tanpa batch');
        $this->assertSame([], StockLedger::drift());
    }

    // ---- void dan retur

    private function voidSale(string $saleId, string $opId): TestResponse
    {
        User::where('username', 'manajer')->exists() || User::factory()->role(Role::Manager)->create(['username' => 'manajer', 'pin' => '654321']);
        $approval = $this->withToken($this->token)->postJson('/api/approvals', ['username' => 'manajer', 'pin' => '654321', 'purpose' => 'void', 'sale_id' => $saleId])->json('token');

        return $this->sync($opId, 'sale_void', ['sale_id' => $saleId, 'shift_id' => 'open', 'created_at' => now()->toIso8601String(), 'cashier_id' => $this->cashier->id,
            'device_code' => $this->device->code, 'reason' => 'salah input', 'approval_token' => $approval]);
    }

    public function test_a_void_puts_the_goods_back_into_the_batches_they_came_from_exactly_once(): void
    {
        $soon = $this->batch($this->susu, '2026-12-20', 4);
        $late = $this->batch($this->susu, '2027-02-01', 10);
        $this->sell('s1', 6); // 4 dari soon, 2 dari late

        $this->assertSame('acknowledged', $this->verdict($this->voidSale('s1', 'v1')));
        $this->assertSame(4, $this->left($soon));
        $this->assertSame(10, $this->left($late));

        $this->assertSame('duplicate', $this->verdict($this->voidSale('s1', 'v1')));
        $this->assertSame(4, $this->left($soon));
        $this->assertSame(10, $this->left($late));
    }

    public function test_a_void_restores_only_what_was_actually_taken_from_batches(): void
    {
        $b = $this->batch($this->susu, '2026-12-20', 3);
        $this->sell('s1', 5); // 3 dari batch, 2 tanpa batch

        $this->voidSale('s1', 'v1');

        $this->assertSame(3, $this->left($b), 'tidak melebihi yang diambil dari batch');
    }

    public function test_a_resellable_return_goes_back_to_its_batch_and_a_damaged_one_does_not(): void
    {
        $b = $this->batch($this->susu, '2026-12-20', 10);
        $this->sell('s1', 4); // sisa 6

        $this->sync('r1', 'return', [
            'shift_id' => 'open', 'sale_id' => 's1', 'return_no' => 'RTN-A1-20261210-0001', 'created_at' => '2026-12-10T03:00:00.000Z',
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'total' => 12000,
            'lines' => [['line_index' => 0, 'qty' => 2, 'amount' => 12000, 'condition' => 'resellable']], 'refunds' => [['method' => 'cash', 'amount' => 12000]],
        ])->assertOk();
        $this->assertSame(8, $this->left($b));

        $this->sync('r2', 'return', [
            'shift_id' => 'open', 'sale_id' => 's1', 'return_no' => 'RTN-A1-20261210-0002', 'created_at' => '2026-12-10T03:05:00.000Z',
            'cashier_id' => $this->cashier->id, 'device_code' => $this->device->code, 'total' => 6000,
            'lines' => [['line_index' => 0, 'qty' => 1, 'amount' => 6000, 'condition' => 'damaged']], 'refunds' => [['method' => 'cash', 'amount' => 6000]],
        ])->assertOk();
        $this->assertSame(8, $this->left($b), 'barang rusak tidak kembali ke batch');
    }

    // ---- penerimaan

    private function receive(array $line, array $over = []): TestResponse
    {
        $supplier = Supplier::firstOrCreate(['name' => 'PT Susu']);
        $n = ++$this->n;
        $total = $line['line_total'] ?? 40000;
        unset($line['line_total']);

        return $this->withToken($this->owner())->postJson('/api/purchases', array_merge([
            'client_id' => "rcv-$n", 'supplier_id' => $supplier->id, 'invoice_no' => "INV-$n", 'invoice_date' => now()->toDateString(),
            'invoice_total' => $total, 'lines' => [array_merge(['item_id' => $this->susu->id, 'unit_id' => $this->pcs->id, 'qty' => 10, 'line_total' => $total], $line)],
        ], $over));
    }

    private ?string $ownerToken = null;

    private function owner(): string
    {
        if ($this->ownerToken === null) {
            [, $this->ownerToken] = $this->signIn(Role::Owner);
            $this->app['auth']->forgetGuards();
        }

        return $this->ownerToken;
    }

    public function test_receiving_a_tracked_item_creates_a_batch_with_its_expiry(): void
    {
        $expiry = now()->addDays(90)->toDateString();

        $this->receive(['expiry_date' => $expiry, 'batch_no' => 'LOT7', 'unit_id' => $this->karton->id, 'qty' => 2, 'line_total' => 120000])->assertCreated();

        $batch = Batch::sole();
        $this->assertSame('LOT7', $batch->batch_no);
        $this->assertSame($expiry, $batch->expiry_date->toDateString());
        $this->assertSame(24, $this->left($batch)); // 2 karton x 12
        $this->assertSame(24, (int) $this->susu->fresh()->stock_qty);
    }

    public function test_receiving_the_same_batch_again_adds_to_it(): void
    {
        $expiry = now()->addDays(90)->toDateString();
        $this->receive(['expiry_date' => $expiry, 'batch_no' => 'LOT7', 'qty' => 10, 'line_total' => 40000])->assertCreated();
        $this->receive(['expiry_date' => $expiry, 'batch_no' => 'LOT7', 'qty' => 5, 'line_total' => 20000])->assertCreated();
        $this->receive(['expiry_date' => now()->addDays(120)->toDateString(), 'batch_no' => 'LOT7', 'qty' => 3, 'line_total' => 12000])->assertCreated();

        $this->assertSame(2, Batch::count());
        $this->assertSame(15, $this->left(Batch::where('expiry_date', $expiry)->sole()));
    }

    public function test_a_tracked_item_needs_an_expiry_date_and_it_cannot_be_in_the_past(): void
    {
        $this->receive([])->assertStatus(422);
        $this->receive(['expiry_date' => now()->subDay()->toDateString()])->assertStatus(422);

        $this->assertSame(0, Batch::count());
        $this->assertSame(0, (int) $this->susu->fresh()->stock_qty);
    }

    public function test_an_untracked_item_rejects_an_expiry_date(): void
    {
        $plain = Item::create(['code' => 'P', 'name' => 'Pulpen', 'base_unit_id' => $this->pcs->id, 'price' => 2000, 'cost' => 1000]);

        $this->receive(['item_id' => $plain->id, 'expiry_date' => now()->addDays(9)->toDateString()])->assertStatus(422);
        $this->receive(['item_id' => $plain->id])->assertCreated();
        $this->assertSame(0, Batch::count());
    }

    public function test_a_replayed_receipt_does_not_double_the_batch(): void
    {
        $over = ['client_id' => 'same', 'invoice_no' => 'INV-S'];
        $line = ['expiry_date' => now()->addDays(90)->toDateString()];
        $this->receive($line, $over)->assertCreated();
        $this->receive($line, $over)->assertOk();

        $this->assertSame(10, $this->left(Batch::sole()));
    }

    // ---- daftar dan pemusnahan

    public function test_the_lists_separate_expired_expiring_and_fine_batches_and_hide_empty_ones(): void
    {
        $this->travelTo('2026-12-09 08:00:00');
        $this->batch($this->susu, '2026-12-01', 5, 'X'); // kedaluwarsa
        $this->batch($this->susu, '2026-12-20', 4, 'E'); // dalam 30 hari
        $this->batch($this->susu, '2027-06-01', 9, 'F'); // aman
        $empty = $this->batch($this->susu, '2026-12-02', 2, 'Z');
        BatchLedger::post($empty->id, -2, 'adjust', 'x', now());
        $owner = $this->owner();

        $ids = fn (string $s) => collect($this->withToken($owner)->getJson("/api/batches?status=$s")->assertOk()->json('data'))->pluck('batch_no')->all();

        $this->assertSame(['X'], $ids('expired'));
        $this->assertSame(['E'], $ids('expiring'));
        $this->assertSame(['F'], $ids('ok'));
        $row = $this->withToken($owner)->getJson('/api/batches?status=expired')->json('data.0');
        $this->assertSame(5, $row['qty']);
        $this->assertSame(20000, $row['loss_value']); // 5 x biaya 4000
        $this->assertSame(-8, $row['days_left']);
    }

    public function test_write_off_removes_an_expired_batch_from_stock_and_is_audited_and_idempotent(): void
    {
        $this->travelTo('2026-12-09 08:00:00');
        $b = $this->batch($this->susu, '2026-12-01', 5, 'X');
        $this->batch($this->susu, '2027-06-01', 9, 'F');
        $owner = $this->owner();

        $this->withToken($owner)->postJson("/api/batches/{$b->id}/write-off", ['client_id' => 'wo-1', 'note' => 'dibuang'])->assertCreated();
        $this->withToken($owner)->postJson("/api/batches/{$b->id}/write-off", ['client_id' => 'wo-1'])->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame(0, $this->left($b));
        $this->assertSame(9, (int) $this->susu->fresh()->stock_qty);
        $this->assertSame([], StockLedger::drift());
        $log = AuditLog::where('action', 'batch.written_off')->sole();
        $this->assertSame(5, $log->meta['qty']);
        $this->withToken($owner)->postJson("/api/batches/{$b->id}/write-off", ['client_id' => 'wo-2'])->assertStatus(422); // sudah kosong
    }

    public function test_only_expired_batches_can_be_written_off(): void
    {
        $this->travelTo('2026-12-09 08:00:00');
        $fine = $this->batch($this->susu, '2027-06-01', 9, 'F');

        $this->withToken($this->owner())->postJson("/api/batches/{$fine->id}/write-off", ['client_id' => 'wo-1'])->assertStatus(422);
        $this->assertSame(9, $this->left($fine));
    }

    public function test_a_stock_clerk_can_write_off_but_does_not_see_loss_values(): void
    {
        $this->travelTo('2026-12-09 08:00:00');
        $b = $this->batch($this->susu, '2026-12-01', 5, 'X');
        $this->app['auth']->forgetGuards();
        [, $clerk] = $this->signIn(Role::StockClerk);

        $this->assertArrayNotHasKey('loss_value', $this->withToken($clerk)->getJson('/api/batches?status=expired')->assertOk()->json('data.0'));
        $this->withToken($clerk)->postJson("/api/batches/{$b->id}/write-off", ['client_id' => 'wo-1'])->assertCreated();
    }

    // ---- item dan sinkron

    public function test_tracks_expiry_is_set_by_owner_and_items_expose_their_batches_without_costs_to_cashiers(): void
    {
        $plain = Item::create(['code' => 'P', 'name' => 'Pulpen', 'base_unit_id' => $this->pcs->id, 'price' => 2000, 'cost' => 1000]);
        $untracked = Item::create(['code' => 'U', 'name' => 'Buku', 'base_unit_id' => $this->pcs->id, 'price' => 3000, 'cost' => 1000]);
        $this->batch($this->susu, '2026-12-20', 4, 'E');
        $this->batch($this->susu, '2027-06-01', 9, 'F');

        $this->withToken($this->owner())->patchJson("/api/items/{$plain->id}", ['tracks_expiry' => true])->assertOk()->assertJsonPath('tracks_expiry', true);

        $this->app['auth']->forgetGuards();
        $items = collect($this->withToken($this->token)->getJson('/api/items')->assertOk()->json('items'))->keyBy('id');
        $this->assertTrue($items[$this->susu->id]['tracks_expiry']);
        $this->assertEquals([['expiry_date' => '2026-12-20', 'qty' => 4], ['expiry_date' => '2027-06-01', 'qty' => 9]], $items[$this->susu->id]['batches']);
        $this->assertSame([], $items[$plain->id]['batches'], 'barang yang baru dilacak belum punya batch');
        $this->assertArrayNotHasKey('batches', $items[$untracked->id], 'barang tanpa kedaluwarsa tidak membawa batch');
        $this->assertFalse($items[$untracked->id]['tracks_expiry']);
    }

    public function test_batch_changes_reach_incremental_sync(): void
    {
        $this->batch($this->susu, '2026-12-20', 4);
        $this->travelTo(now()->addHour());
        $since = now()->toIso8601String();
        $this->travelTo(now()->addHour());

        $this->sell('s1', 1);

        $this->app['auth']->forgetGuards();
        $r = $this->withToken($this->token)->getJson('/api/items?updated_since='.urlencode($since))->assertOk();
        $this->assertSame(3, $r->json('items.0.batches.0.qty'));
    }

    // ---- ketetapan buku besar

    public function test_batch_allocations_are_append_only_and_deduplicated(): void
    {
        $b = $this->batch($this->susu, '2026-12-20', 4);

        $this->assertTrue(BatchLedger::post($b->id, -1, 'sale', 'sale_line:1', now()));
        $this->assertFalse(BatchLedger::post($b->id, -1, 'sale', 'sale_line:1', now()));
        $this->assertSame(3, $this->left($b));

        $this->expectException(LogicException::class);
        BatchAllocation::first()->delete();
    }
}
