<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Support\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class StocktakeTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Unit $pcs;

    private Unit $karton;

    private Item $mie;

    private Item $teh;

    private array $tokens = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pcs = Unit::create(['name' => 'pcs']);
        $this->karton = Unit::create(['name' => 'karton']);
        $this->mie = $this->item('M', 'Mie', 3500, 2800, 777);
        $this->mie->conversions()->create(['unit_id' => $this->karton->id, 'factor' => 40, 'price' => 130000]);
        $this->teh = $this->item('T', 'Teh', 5000, 4000, 100);
        foreach ([Role::Owner, Role::Manager, Role::StockClerk, Role::Cashier] as $role) {
            [, $this->tokens[$role->value]] = $this->signIn($role);
        }
    }

    private function item(string $code, string $name, int $price, int $cost, int $stock): Item
    {
        $i = Item::create(['code' => $code, 'name' => $name, 'base_unit_id' => $this->pcs->id, 'price' => $price, 'cost' => $cost]);
        StockLedger::post($i->id, $stock, 'adjustment', 'seed:'.$i->id, now()->subYear());

        return $i->fresh();
    }

    private function as(string $role): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokens[$role]);
    }

    private function stock(Item $i): int
    {
        return (int) $i->fresh()->stock_qty;
    }

    private function open(string $label = 'Rak A', string $role = 'stock_clerk'): int
    {
        return (int) $this->as($role)->postJson('/api/stocktakes', ['client_id' => 'st-'.++$this->n, 'label' => $label])->assertCreated()->json('id');
    }

    /** @param list<array{0: Item, 1: int, 2?: Unit}> $counts */
    private function tally(int $id, array $counts, string $role = 'stock_clerk'): TestResponse
    {
        return $this->as($role)->putJson("/api/stocktakes/$id/counts", ['counts' => array_map(
            fn ($c) => ['item_id' => $c[0]->id, 'unit_id' => ($c[2] ?? $this->pcs)->id, 'qty' => $c[1]], $counts)]);
    }

    private function submit(int $id, string $role = 'stock_clerk'): TestResponse
    {
        return $this->as($role)->postJson("/api/stocktakes/$id/submit");
    }

    /** Opname lengkap sampai dikirim: Mie dihitung 750 (sistem 777), Teh 100 (sistem 100). */
    private function submitted(): int
    {
        $id = $this->open();
        $this->tally($id, [[$this->mie, 750], [$this->teh, 100]])->assertOk();
        $this->submit($id)->assertOk();

        return $id;
    }

    private function approve(int $id, array $reviews, string $role = 'owner'): TestResponse
    {
        return $this->as($role)->postJson("/api/stocktakes/$id/approve", ['reviews' => $reviews]);
    }

    private function lineId(int $id, Item $i): int
    {
        return (int) collect($this->as('owner')->getJson("/api/stocktakes/$id")->json('lines'))->firstWhere('item_id', $i->id)['line_id'];
    }

    // ---- membuka dan menghitung

    public function test_opening_is_idempotent_by_client_id_and_needs_a_label(): void
    {
        $a = $this->as('stock_clerk')->postJson('/api/stocktakes', ['client_id' => 'same', 'label' => 'Rak A'])->assertCreated()->json('id');
        $b = $this->as('stock_clerk')->postJson('/api/stocktakes', ['client_id' => 'same', 'label' => 'Rak A'])->assertOk()->json('id');

        $this->assertSame($a, $b);
        $this->as('stock_clerk')->postJson('/api/stocktakes', ['client_id' => 'x'])->assertStatus(422);
    }

    public function test_counts_in_several_units_are_summed_in_base_units_and_a_recount_replaces(): void
    {
        $id = $this->open();

        $this->tally($id, [[$this->mie, 2, $this->karton], [$this->mie, 5]])->assertOk(); // 2 karton + 5 pcs
        $this->assertSame(85, (int) $this->as('stock_clerk')->getJson("/api/stocktakes/$id")->json('lines.0.counted_qty'));

        $this->tally($id, [[$this->mie, 60]])->assertOk();
        $lines = $this->as('stock_clerk')->getJson("/api/stocktakes/$id")->json('lines');
        $this->assertCount(1, $lines);
        $this->assertSame(60, (int) $lines[0]['counted_qty']);
    }

    public function test_count_input_is_validated(): void
    {
        $id = $this->open();
        $other = Unit::create(['name' => 'lusin']);

        $this->tally($id, [[$this->mie, -1]])->assertStatus(422);
        $this->tally($id, [[$this->mie, 1, $other]])->assertStatus(422); // bukan satuan barang ini
        $this->as('stock_clerk')->putJson("/api/stocktakes/$id/counts", ['counts' => [['item_id' => 9999, 'unit_id' => $this->pcs->id, 'qty' => 1]]])->assertStatus(422);
        $this->as('stock_clerk')->putJson("/api/stocktakes/$id/counts", ['counts' => []])->assertStatus(422);
        $this->tally($id, [[$this->mie, 0]])->assertOk(); // rak kosong sah dihitung nol
    }

    public function test_the_counter_never_sees_the_system_quantity_or_the_variance(): void
    {
        $id = $this->open();
        $r = $this->tally($id, [[$this->mie, 750]])->assertOk();

        foreach ([$r->getContent(), $this->as('stock_clerk')->getJson("/api/stocktakes/$id")->getContent()] as $body) {
            $this->assertStringNotContainsString('777', $body, 'stok sistem tidak boleh bocor ke penghitung');
            $this->assertStringNotContainsString('expected', $body);
            $this->assertStringNotContainsString('variance', $body);
        }
        $this->submit($id)->assertOk();
        $after = $this->as('stock_clerk')->getJson("/api/stocktakes/$id")->getContent();
        $this->assertStringNotContainsString('777', $after);
        $this->assertStringNotContainsString('variance', $after);
        $this->assertStringNotContainsString('2800', $after);
    }

    public function test_owner_does_not_see_variances_while_counting_is_still_open(): void
    {
        $id = $this->open();
        $this->tally($id, [[$this->mie, 750]])->assertOk();

        $this->assertStringNotContainsString('777', $this->as('owner')->getJson("/api/stocktakes/$id")->getContent());
    }

    public function test_counting_and_submitting_are_closed_once_submitted(): void
    {
        $id = $this->open();
        $this->submit($id)->assertStatus(422); // belum ada hitungan
        $this->tally($id, [[$this->mie, 10]])->assertOk();
        $this->submit($id)->assertOk();

        $this->tally($id, [[$this->mie, 11]])->assertStatus(422);
        $this->submit($id)->assertStatus(422);
    }

    // ---- tinjauan Owner

    public function test_the_review_shows_expected_counted_variance_and_value_to_owner_and_manager_only(): void
    {
        $id = $this->submitted();

        $line = collect($this->as('owner')->getJson("/api/stocktakes/$id")->assertOk()->json('lines'))->firstWhere('item_id', $this->mie->id);
        $this->assertSame(777, $line['expected_qty']);
        $this->assertSame(750, $line['counted_qty']);
        $this->assertSame(-27, $line['variance']);
        $this->assertSame(-27 * 2800, $line['value']);
        $this->assertSame(-27 * 2800, $this->as('manager')->getJson("/api/stocktakes/$id")->json('summary.value'));
    }

    public function test_only_the_owner_can_approve(): void
    {
        $id = $this->submitted();
        $line = $this->lineId($id, $this->mie);

        $this->approve($id, [['line_id' => $line, 'reason' => 'lost']], 'manager')->assertForbidden();
        $this->approve($id, [['line_id' => $line, 'reason' => 'lost']], 'stock_clerk')->assertForbidden();
        $this->approve($id, [['line_id' => $line, 'reason' => 'lost']], 'cashier')->assertForbidden();
        $this->assertSame(777, $this->stock($this->mie));
    }

    public function test_every_variance_needs_a_reason_that_fits_its_direction_and_nothing_is_posted_otherwise(): void
    {
        $id = $this->open();
        $this->tally($id, [[$this->mie, 750], [$this->teh, 110]])->assertOk(); // -27 dan +10
        $this->submit($id)->assertOk();
        $mie = $this->lineId($id, $this->mie);
        $teh = $this->lineId($id, $this->teh);

        $this->approve($id, [['line_id' => $mie, 'reason' => 'lost']])->assertStatus(422); // Teh tanpa alasan
        $this->approve($id, [['line_id' => $mie, 'reason' => 'found'], ['line_id' => $teh, 'reason' => 'found']])->assertStatus(422); // selisih minus tidak "ditemukan"
        $this->approve($id, [['line_id' => $mie, 'reason' => 'lost'], ['line_id' => $teh, 'reason' => 'lost']])->assertStatus(422); // selisih plus tidak "hilang"
        $this->approve($id, [['line_id' => $mie, 'reason' => 'opening'], ['line_id' => $teh, 'reason' => 'found']])->assertStatus(422);
        $this->approve($id, [['line_id' => $mie, 'reason' => 'lost'], ['line_id' => $teh, 'reason' => 'found'], ['line_id' => 99999, 'reason' => 'lost']])->assertStatus(422);

        $this->assertSame(777, $this->stock($this->mie));
        $this->assertSame(100, $this->stock($this->teh));
        $this->assertSame(0, StockMovement::where('type', 'stocktake')->count());
        $this->assertSame('submitted', $this->as('owner')->getJson("/api/stocktakes/$id")->json('status'));
    }

    public function test_a_line_without_variance_needs_no_reason(): void
    {
        $id = $this->submitted();

        $this->approve($id, [['line_id' => $this->lineId($id, $this->mie), 'reason' => 'lost', 'note' => 'rak miring']])->assertOk();

        $this->assertSame(750, $this->stock($this->mie));
        $this->assertSame(100, $this->stock($this->teh));
    }

    public function test_approval_posts_the_variance_through_the_ledger_and_is_audited(): void
    {
        $id = $this->open();
        $this->tally($id, [[$this->mie, 750], [$this->teh, 110]]);
        $this->submit($id);

        $r = $this->approve($id, [
            ['line_id' => $this->lineId($id, $this->mie), 'reason' => 'damaged', 'note' => 'kardus basah'],
            ['line_id' => $this->lineId($id, $this->teh), 'reason' => 'found'],
        ])->assertOk();

        $this->assertSame(750, $this->stock($this->mie));
        $this->assertSame(110, $this->stock($this->teh));
        $this->assertSame([], StockLedger::drift());
        $m = StockMovement::where('type', 'stocktake')->where('item_id', $this->mie->id)->sole();
        $this->assertSame(-27, $m->quantity);
        $this->assertStringContainsString('damaged', $m->reason);
        $this->assertStringContainsString('kardus basah', $m->reason);
        $this->assertStringContainsString('Rak A', $m->reason);
        $this->assertSame(2, $r->json('posted'));
        $log = AuditLog::where('action', 'stocktake.approved')->sole();
        $this->assertSame(10, $log->meta['plus']);
        $this->assertSame(27, $log->meta['minus']);
        $this->assertSame(10 * 4000 - 27 * 2800, $log->meta['value']);
    }

    public function test_approval_applies_the_variance_to_current_stock_so_sales_in_between_are_kept(): void
    {
        $id = $this->submitted(); // Mie: sistem 777 saat dihitung, dihitung 750 => selisih -27
        StockLedger::post($this->mie->id, -5, 'sale', 'sale_line:900', now()); // terjual setelah dihitung

        $this->approve($id, [['line_id' => $this->lineId($id, $this->mie), 'reason' => 'lost']])->assertOk();

        $this->assertSame(777 - 5 - 27, $this->stock($this->mie), 'bukan "set ke 750"');
    }

    public function test_an_approved_stocktake_cannot_be_approved_or_changed_again(): void
    {
        $id = $this->submitted();
        $reviews = [['line_id' => $this->lineId($id, $this->mie), 'reason' => 'lost']];
        $this->approve($id, $reviews)->assertOk();

        $this->approve($id, $reviews)->assertStatus(422);
        $this->tally($id, [[$this->mie, 1]])->assertStatus(422);
        $this->as('owner')->postJson("/api/stocktakes/$id/reject", ['reason' => 'salah'])->assertStatus(422);
        $this->assertSame(750, $this->stock($this->mie), 'tidak diposting dua kali');
        $this->assertSame(1, StockMovement::where('type', 'stocktake')->count());
    }

    public function test_an_open_stocktake_cannot_be_approved(): void
    {
        $id = $this->open();
        $this->tally($id, [[$this->mie, 750]]);

        $this->approve($id, [['line_id' => $this->lineId($id, $this->mie), 'reason' => 'lost']])->assertStatus(422); // alasan sah, tetapi belum dikirim
        $this->assertSame(777, $this->stock($this->mie));
        $this->assertSame(0, StockMovement::where('type', 'stocktake')->count());
    }

    public function test_rejecting_needs_a_reason_changes_no_stock_and_closes_the_stocktake(): void
    {
        $id = $this->submitted();

        $this->as('owner')->postJson("/api/stocktakes/$id/reject", [])->assertStatus(422);
        $this->as('manager')->postJson("/api/stocktakes/$id/reject", ['reason' => 'x'])->assertForbidden();
        $this->as('owner')->postJson("/api/stocktakes/$id/reject", ['reason' => 'hitungan terburu-buru'])->assertOk();

        $this->assertSame(777, $this->stock($this->mie));
        $this->assertSame('rejected', $this->as('owner')->getJson("/api/stocktakes/$id")->json('status'));
        $this->approve($id, [['line_id' => $this->lineId($id, $this->mie), 'reason' => 'lost']])->assertStatus(422);
        $this->assertSame(1, AuditLog::where('action', 'stocktake.rejected')->count());
    }

    public function test_an_item_already_corrected_by_another_stocktake_since_it_was_counted_must_be_recounted(): void
    {
        $this->travelTo('2026-12-09 08:00:00');
        $first = $this->open('Rak A');
        $second = $this->open('Rak B');
        $this->tally($first, [[$this->mie, 750]]);
        $this->tally($second, [[$this->mie, 750]]);
        $this->submit($first);
        $this->submit($second);

        $this->travelTo('2026-12-09 08:30:00');
        $this->approve($first, [['line_id' => $this->lineId($first, $this->mie), 'reason' => 'lost']])->assertOk();
        $this->travelTo('2026-12-09 09:00:00');
        $this->approve($second, [['line_id' => $this->lineId($second, $this->mie), 'reason' => 'lost']])->assertStatus(422);

        $this->assertSame(750, $this->stock($this->mie), 'selisih yang sama tidak dikoreksi dua kali');
    }

    public function test_the_list_shows_stocktakes_without_stock_figures(): void
    {
        $this->submitted();

        $body = $this->as('stock_clerk')->getJson('/api/stocktakes')->assertOk()->assertJsonPath('data.0.label', 'Rak A')->getContent();
        $this->assertStringNotContainsString('777', $body);
    }
}
