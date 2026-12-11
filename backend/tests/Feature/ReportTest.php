<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Sale;
use App\Models\Unit;
use App\Support\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private Item $mie;

    private Item $teh;

    private Item $sepi;

    private array $tokens = [];

    private int $cashierId;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $pcs = Unit::create(['name' => 'pcs']);
        $makanan = Category::create(['name' => 'Makanan']);
        $minuman = Category::create(['name' => 'Minuman']);
        $this->mie = Item::create(['code' => 'M', 'name' => 'Mie Goreng', 'category_id' => $makanan->id, 'base_unit_id' => $pcs->id, 'price' => 3500, 'cost' => 2800]);
        $this->teh = Item::create(['code' => 'T', 'name' => 'Teh Botol', 'category_id' => $minuman->id, 'base_unit_id' => $pcs->id, 'price' => 5000, 'cost' => 3000]);
        $this->sepi = Item::create(['code' => 'S', 'name' => 'Barang Sepi', 'category_id' => $makanan->id, 'base_unit_id' => $pcs->id, 'price' => 9000, 'cost' => 6000]);
        foreach ([Role::Owner, Role::Manager, Role::Cashier] as $role) {
            [$u, $this->tokens[$role->value]] = $this->signIn($role);
            if ($role === Role::Cashier) {
                $this->cashierId = $u->id;
            }
        }
        $this->sync([['id' => 'open-1', 'type' => 'shift_open', 'payload' => ['opened_at' => '2026-12-08T23:00:00.000Z', 'opening_float' => 100000, 'cashier_id' => $this->cashierId, 'device_code' => $this->device->code]]]);
    }

    private function as(string $role): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokens[$role]);
    }

    private function sync(array $ops): void
    {
        $this->as('cashier')->postJson('/api/sync', ['operations' => $ops])->assertOk();
    }

    /** Menjual lewat sinkron sungguhan (biaya baris dicatat saat diterima). $at dalam UTC. */
    private function sell(Item $item, int $qty, string $at, string $method = 'cash'): Sale
    {
        $total = $item->price * $qty;
        $payload = [
            'shift_id' => 'open-1', 'receipt_no' => sprintf('TKN-%s-20261209-%04d', $this->device->code, ++$this->n), 'created_at' => $at,
            'cashier_id' => $this->cashierId, 'device_code' => $this->device->code, 'customer_group_id' => null,
            'subtotal' => $total, 'line_discounts' => 0, 'cart_discount' => 0, 'promo_discount' => 0, 'rounding' => 0, 'total' => $total, 'promos' => [],
            'lines' => [['itemId' => $item->id, 'name' => $item->name, 'unitId' => $item->base_unit_id, 'qty' => $qty, 'baseQty' => $qty, 'unitPrice' => $item->price,
                'listPrice' => $item->price, 'subtotal' => $total, 'discount' => 0, 'promoDiscount' => 0, 'total' => $total]],
            'payments' => [$method === 'cash' ? ['method' => 'cash', 'amount' => $total, 'tendered' => $total, 'change' => 0] : ['method' => 'qris', 'amount' => $total]],
        ];
        $this->sync([['id' => 'sale-'.$this->n, 'type' => 'sale', 'payload' => $payload]]);

        return Sale::where('receipt_no', $payload['receipt_no'])->firstOrFail();
    }

    private function report(string $role, string $uri)
    {
        return $this->as($role)->getJson($uri);
    }

    private function seedSales(): void
    {
        $this->sell($this->mie, 2, '2026-12-09T03:00:00Z');                  // 9 Des 10:00 WIB: 7.000, biaya 5.600
        $this->sell($this->teh, 1, '2026-12-09T05:00:00Z', 'qris');          // 9 Des 12:00 WIB: 5.000, biaya 3.000
        $this->sell($this->mie, 1, '2026-12-09T20:00:00Z');                  // 10 Des 03:00 WIB: lewat tengah malam jam toko
        $void = $this->sell($this->teh, 4, '2026-12-09T06:00:00Z');          // dibatalkan: tidak boleh masuk omzet
        $void->forceFill(['status' => 'void'])->save();
    }

    public function test_daily_sales_use_the_shop_clock_skip_voids_and_fill_empty_days(): void
    {
        $this->seedSales();

        $r = $this->report('owner', '/api/reports/sales?from=2026-12-08&to=2026-12-11')->assertOk();

        $rows = collect($r->json('rows'))->keyBy('period');
        $this->assertSame(['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'], $rows->keys()->all(), 'hari kosong tetap muncul');
        $this->assertSame(0, $rows['2026-12-08']['net']);
        $this->assertSame(2, $rows['2026-12-09']['sales_count']);
        $this->assertSame(12000, $rows['2026-12-09']['net']);
        $this->assertSame(1, $rows['2026-12-10']['sales_count'], '20:00 UTC = 03:00 WIB hari berikutnya');
        $this->assertSame(3500, $rows['2026-12-10']['net']);
        $this->assertSame(1, $rows['2026-12-09']['voids_count']);
        $this->assertSame(20000, $rows['2026-12-09']['voids']);
        $this->assertSame(15500, $r->json('totals.net'));
        $this->assertSame(3, $r->json('totals.sales_count'));
        $this->assertSame(['cash' => 10500, 'qris' => 5000], $r->json('payments'));
    }

    public function test_monthly_grouping_and_returns_reduce_the_net(): void
    {
        $sale = $this->seedAndReturn();

        $r = $this->report('manager', '/api/reports/sales?from=2026-12-01&to=2026-12-31&group=month')->assertOk();

        $this->assertCount(1, $r->json('rows'));
        $this->assertSame('2026-12', $r->json('rows.0.period'));
        $this->assertSame(15500, $r->json('rows.0.net'));
        $this->assertSame(1, $r->json('rows.0.returns_count'));
        $this->assertSame(3500, $r->json('rows.0.returns'));
        $this->assertSame(12000, $r->json('rows.0.net_after_returns'));
        $this->assertNotNull($sale);
    }

    /** Menjual lalu meretur 1 mie (bisa dijual lagi) langsung ke tabel retur. */
    private function seedAndReturn(string $condition = 'resellable'): Sale
    {
        $this->seedSales();
        $sale = Sale::where('receipt_no', 'like', '%0001')->firstOrFail(); // mie x2
        $line = $sale->lines()->firstOrFail();
        $retId = DB::table('returns')->insertGetId(['client_id' => 'ret-1', 'return_no' => 'RTN-1', 'sale_id' => $sale->id, 'shift_id' => $sale->shift_id,
            'user_id' => $this->cashierId, 'device_id' => $this->device->id, 'returned_at' => '2026-12-09 08:00:00', 'total' => 3500, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('return_lines')->insert(['return_id' => $retId, 'sale_line_id' => $line->id, 'qty' => 1, 'amount' => 3500, 'condition' => $condition]);

        return $sale;
    }

    public function test_items_report_margin_for_owner_only_and_returns_adjust_it(): void
    {
        $this->seedAndReturn('resellable');

        $owner = collect($this->report('owner', '/api/reports/items?from=2026-12-09&to=2026-12-10')->assertOk()->json('rows'))->keyBy('name');
        // mie: terjual 2+1=3, diretur 1 (bisa dijual lagi): qty 2, omzet 10.500-3.500=7.000, biaya 8.400-2.800=5.600
        $this->assertSame(2, $owner['Mie Goreng']['qty_sold']);
        $this->assertSame(7000, $owner['Mie Goreng']['revenue']);
        $this->assertSame(5600, $owner['Mie Goreng']['cost']);
        $this->assertSame(1400, $owner['Mie Goreng']['margin']);
        $this->assertSame(0, $owner['Barang Sepi']['qty_sold'], 'barang tak laku tetap tampil (untuk penjual lambat)');
        $this->assertFalse($owner['Mie Goreng']['cost_incomplete']);

        $manager = $this->report('manager', '/api/reports/items?from=2026-12-09&to=2026-12-10')->assertOk();
        $this->assertSame(7000, collect($manager->json('rows'))->firstWhere('name', 'Mie Goreng')['revenue']);
        foreach (['cost', 'margin'] as $secret) {
            $this->assertArrayNotHasKey($secret, $manager->json('rows.0'));
            $this->assertArrayNotHasKey($secret, $manager->json('totals'));
            $this->assertArrayNotHasKey($secret, $manager->json('by_category.0'));
        }
        $this->assertStringNotContainsString('2800', $manager->getContent());
    }

    public function test_a_damaged_return_keeps_the_cost_as_a_loss(): void
    {
        $this->seedAndReturn('damaged');

        $mie = collect($this->report('owner', '/api/reports/items?from=2026-12-09&to=2026-12-10')->json('rows'))->firstWhere('name', 'Mie Goreng');

        $this->assertSame(8400 - 0, $mie['cost'], 'barang rusak: biaya tidak kembali');
        $this->assertSame(7000 - 8400, $mie['margin']);
    }

    public function test_category_rollup_and_sales_without_a_recorded_cost_are_flagged(): void
    {
        $this->seedSales();
        DB::table('sale_lines')->where('item_id', $this->teh->id)->update(['cost_total' => null]); // penjualan lama sebelum biaya dicatat

        $r = $this->report('owner', '/api/reports/items?from=2026-12-09&to=2026-12-10')->assertOk();

        $cat = collect($r->json('by_category'))->keyBy('category');
        $this->assertSame(10500, $cat['Makanan']['revenue']);
        $this->assertSame(5000, $cat['Minuman']['revenue']);
        $this->assertSame(0, $cat['Minuman']['cost']);
        $this->assertTrue(collect($r->json('rows'))->firstWhere('name', 'Teh Botol')['cost_incomplete']);
        $this->assertTrue($r->json('totals.cost_incomplete'));
    }

    public function test_dead_stock_lists_old_unsold_items_with_value_for_owner_only(): void
    {
        $this->seedSales();
        DB::table('items')->update(['created_at' => now()->subDays(200)]);
        DB::table('items')->where('id', $this->sepi->id)->update(['stock_qty' => 10]);
        DB::table('items')->where('id', $this->teh->id)->update(['stock_qty' => 5]);
        $baru = Item::create(['code' => 'B', 'name' => 'Barang Baru', 'base_unit_id' => $this->mie->base_unit_id, 'price' => 1000, 'cost' => 500]);
        DB::table('items')->where('id', $baru->id)->update(['stock_qty' => 7]);
        // penjualan pada tes ini bertanggal 2026-12-09; majukan agar dihitung "baru terjual" dan teh tidak mati
        DB::table('sales')->update(['sold_at' => now()->subDays(3)]);

        $owner = $this->report('owner', '/api/reports/dead-stock?days=60')->assertOk();
        $this->assertSame(['Barang Sepi'], array_column($owner->json('rows'), 'name'), 'teh baru terjual, barang baru belum cukup umur');
        $this->assertSame(60000, $owner->json('rows.0.value'));
        $this->assertNull($owner->json('rows.0.last_sold_at'));

        $manager = $this->report('manager', '/api/reports/dead-stock?days=60')->assertOk();
        $this->assertSame(['Barang Sepi'], array_column($manager->json('rows'), 'name'));
        $this->assertArrayNotHasKey('value', $manager->json('rows.0'));
    }

    public function test_cashier_report_counts_sales_voids_returns_and_cash_variance(): void
    {
        $this->seedAndReturn();
        $this->sync([['id' => 'close-1', 'type' => 'shift_close', 'payload' => ['shift_id' => 'open-1', 'closed_at' => '2026-12-09T16:00:00.000Z', 'counted_cash' => 0,
            'sales_count' => 4, 'movements_count' => 0, 'returns_count' => 0, 'voids_count' => 0, 'cashier_id' => $this->cashierId]]]);

        $r = $this->report('manager', '/api/reports/cashiers?from=2026-12-09&to=2026-12-10')->assertOk();

        $row = $r->json('rows.0');
        $this->assertSame($this->cashierId, $row['user_id']);
        $this->assertSame(3, $row['sales_count']);
        $this->assertSame(1, $row['voids_count']);
        $this->assertSame(1, $row['returns_count']);
        $this->assertSame(1, $row['shifts_closed']);
        $this->assertSame(1, $row['shifts_with_variance']);
        $this->assertNotSame(0, $row['variance'], 'laci dihitung 0 padahal seharusnya ada uang: selisih tercatat');
    }

    public function test_stock_value_ignores_negative_stock_and_is_owner_only(): void
    {
        DB::table('items')->where('id', $this->mie->id)->update(['stock_qty' => 10]);   // 28.000
        DB::table('items')->where('id', $this->teh->id)->update(['stock_qty' => -3]);   // tidak dihitung

        $r = $this->report('owner', '/api/reports/stock-value')->assertOk();
        $cat = collect($r->json('rows'))->keyBy('category');
        $this->assertSame(28000, $cat['Makanan']['value']);
        $this->assertSame(0, $cat['Minuman']['value']);
        $this->assertSame(28000, $r->json('totals.value'));

        $this->report('manager', '/api/reports/stock-value')->assertForbidden();
        $this->report('cashier', '/api/reports/stock-value')->assertForbidden();
        $this->report('cashier', '/api/reports/sales?from=2026-12-09&to=2026-12-09')->assertForbidden();
    }

    public function test_csv_export_has_bom_header_and_neutralises_spreadsheet_formulas(): void
    {
        $this->seedSales();
        DB::table('items')->where('id', $this->mie->id)->update(['name' => '=HYPERLINK("http://jahat","klik")']);

        $res = $this->report('owner', '/api/reports/items?from=2026-12-09&to=2026-12-10&format=csv')->assertOk();

        $this->assertStringStartsWith('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="laporan-barang.csv"', $res->headers->get('Content-Disposition'));
        $body = $res->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString('item_id,code,name,category,qty_sold,revenue,stock_qty,cost,margin,cost_incomplete', $body);
        $this->assertStringContainsString("\"'=HYPERLINK", $body, 'sel berawalan = diberi tanda kutip');
        $this->assertStringNotContainsString(',=HYPERLINK', $body);
    }

    public function test_range_validation(): void
    {
        foreach ([
            '/api/reports/sales',
            '/api/reports/sales?from=2026-12-10&to=2026-12-09',
            '/api/reports/sales?from=2025-01-01&to=2026-12-31',
            '/api/reports/sales?from=kemarin&to=hari-ini',
            '/api/reports/sales?from=2026-12-01&to=2026-12-02&group=tahun',
            '/api/reports/dead-stock?days=2',
        ] as $uri) {
            $this->report('owner', $uri)->assertStatus(422);
        }
    }

    private function seedOverviewData(): void
    {
        $this->seedSales();
        DB::table('sales')->where('total', 5000)->update(['sold_at' => '2026-12-08 05:00:00']); // teh (qris, biaya 3.000) menjadi penjualan kemarin
        DB::table('items')->where('id', $this->mie->id)->update(['min_stock' => 10, 'stock_qty' => 3]);
        $c = Customer::create(['name' => 'Bu Sari']);
        Ledger::opening($c->id, 50000, 'open:'.$c->id, now(), $this->cashierId, null, CarbonImmutable::parse('2026-11-01'));
    }

    public function test_overview_cards_compare_with_yesterday_and_owner_gets_margin(): void
    {
        $this->seedOverviewData();

        $r = $this->report('owner', '/api/reports/overview?date=2026-12-09')->assertOk();

        $cards = collect($r->json('cards'))->keyBy('key');
        $this->assertSame(['net', 'sales_count', 'avg_basket', 'margin', 'overdue', 'low_stock'], $cards->keys()->all());
        $this->assertSame(7000, $cards['net']['value']);
        $this->assertEquals(40.0, $cards['net']['delta'], '7.000 dari 5.000 kemarin');
        $this->assertSame(1, $cards['sales_count']['value']);
        $this->assertEquals(0.0, $cards['sales_count']['delta'], '1 struk hari ini, 1 kemarin');
        $this->assertSame(1400, $cards['margin']['value']);
        $this->assertEquals(-30.0, $cards['margin']['delta'], '1.400 dari 2.000 kemarin');
        $this->assertSame(50000, $cards['overdue']['value']);
        $this->assertSame(1, $cards['low_stock']['value']);
        $this->assertSame(['Mie Goreng'], array_column($r->json('top_items'), 'name'));
    }

    public function test_delta_is_null_when_yesterday_had_nothing_to_compare(): void
    {
        $this->seedSales();

        $cards = collect($this->report('owner', '/api/reports/overview?date=2026-12-09')->json('cards'))->keyBy('key');

        $this->assertNull($cards['net']['delta'], 'kemarin nol: tidak ada dasar persen');
    }

    public function test_manager_overview_has_no_margin_and_shows_returns_instead(): void
    {
        $this->seedOverviewData();

        $r = $this->report('manager', '/api/reports/overview?date=2026-12-09')->assertOk();

        $this->assertSame(['net', 'sales_count', 'avg_basket', 'returns', 'overdue', 'low_stock'], array_column($r->json('cards'), 'key'));
        $this->assertStringNotContainsString('margin', $r->getContent());
        $this->report('cashier', '/api/reports/overview')->assertForbidden();
    }

    public function test_day_summary_text_and_whatsapp_link_for_the_owner(): void
    {
        $this->seedOverviewData();
        $this->report('owner', '/api/reports/day-summary?date=2026-12-09')->assertOk()->assertJsonPath('whatsapp_url', null);

        $this->as('owner')->putJson('/api/settings', ['whatsapp_number' => '6281234567890', 'shop_name' => 'Toko Bu Tini'])->assertOk();
        $r = $this->report('owner', '/api/reports/day-summary?date=2026-12-09')->assertOk();

        $text = $r->json('text');
        foreach (['*Toko Bu Tini: ringkasan 2026-12-09*', 'Omzet: Rp 7.000 (+40% vs kemarin)', 'Struk: 1', 'Margin kotor: Rp 1.400', '1. Mie Goreng (2)', 'Piutang menunggak: Rp 50.000', 'Stok menipis: 1 barang'] as $want) {
            $this->assertStringContainsString($want, $text);
        }
        $this->assertSame('https://wa.me/6281234567890?text='.rawurlencode($text), $r->json('whatsapp_url'));
        $this->report('manager', '/api/reports/day-summary')->assertForbidden();
    }

    public function test_day_summary_reports_cash_variance_of_shifts_closed_that_day(): void
    {
        $this->seedSales();
        $this->sync([['id' => 'close-1', 'type' => 'shift_close', 'payload' => ['shift_id' => 'open-1', 'closed_at' => '2026-12-09T10:00:00.000Z', 'counted_cash' => 100000,
            'sales_count' => 4, 'movements_count' => 0, 'returns_count' => 0, 'voids_count' => 0, 'cashier_id' => $this->cashierId]]]);

        $text = $this->report('owner', '/api/reports/day-summary?date=2026-12-09')->json('text');

        $this->assertStringContainsString('Shift ditutup: 1, selisih kas -Rp ', $text, 'laci dihitung 100.000 padahal seharusnya lebih (modal + tunai): kurang');
    }
}
