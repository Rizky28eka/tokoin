<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Item;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\SignsIn;
use Tests\TestCase;

class ItemImportTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private function csv(string $body): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('barang.csv', $body);
    }

    private const GOOD = "code,name,unit,price,cost,category,barcodes\n"
        ."MIE-01,Mie Goreng,pcs,3500,2800,Makanan,8998866200318|8998866200325\n"
        ."TEH-01,Teh Botol,pcs,5000,4000,Minuman,8991\n";

    public function test_preview_reports_counts_and_writes_nothing(): void
    {
        [, $token] = $this->signIn(Role::Owner);

        $res = $this->withToken($token)->post('/api/items/import', ['file' => $this->csv(self::GOOD)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('applied', false)->assertJsonPath('created', 2)->assertJsonPath('valid', 2);

        $this->assertSame([], $res->json('failed'));
        $this->assertSame(0, Item::count());
    }

    public function test_apply_creates_items_and_reimport_does_not_duplicate(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        $post = fn () => $this->withToken($token)->post('/api/items/import', ['file' => $this->csv(self::GOOD), 'apply' => 1], ['Accept' => 'application/json']);

        $post()->assertOk()->assertJsonPath('created', 2);
        $this->assertSame(2, Item::count());
        $this->assertDatabaseCount('item_barcodes', 3);

        $post()->assertOk()->assertJsonPath('created', 0)->assertJsonPath('updated', 2);
        $this->assertSame(2, Item::count());
        $this->assertDatabaseCount('item_barcodes', 3);
        $this->assertDatabaseHas('audit_logs', ['action' => 'items.imported']);
    }

    public function test_invalid_rows_are_reported_with_line_numbers_and_good_rows_still_apply(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        $body = "code,name,unit,price\n"
            ."A1,Bagus,pcs,1000\n"
            ."A2,,pcs,1000\n"
            ."A3,Harga Desimal,pcs,3.500\n"
            ."A1,Kode Ganda,pcs,2000\n"
            ."A4,Harga Negatif,pcs,-5\n";

        $res = $this->withToken($token)->post('/api/items/import', ['file' => $this->csv($body), 'apply' => 1], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(5, $res->json('total'));
        $this->assertSame(1, $res->json('valid'));
        $this->assertSame([3, 4, 5, 6], collect($res->json('failed'))->pluck('line')->all());
        $this->assertSame(['A1'], Item::pluck('code')->all());
    }

    public function test_barcode_owned_by_another_item_is_rejected(): void
    {
        [, $token] = $this->signIn(Role::Owner);
        $this->withToken($token)->post('/api/items/import', ['file' => $this->csv(self::GOOD), 'apply' => 1], ['Accept' => 'application/json'])->assertOk();

        $body = "code,name,unit,price,barcodes\nBARU-1,Barang Baru,pcs,1000,8991\n";
        $res = $this->withToken($token)->post('/api/items/import', ['file' => $this->csv($body), 'apply' => 1], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(0, $res->json('valid'));
        $this->assertStringContainsString('sudah dipakai barang lain', $res->json('failed.0.errors.0'));
    }

    public function test_missing_required_columns_are_reported(): void
    {
        [, $token] = $this->signIn(Role::Owner);

        $res = $this->withToken($token)->post('/api/items/import', ['file' => $this->csv("code,name\nA,B\n")], ['Accept' => 'application/json'])->assertOk();

        $this->assertStringContainsString('Kolom wajib tidak ada', $res->json('failed.0.errors.0'));
    }

    public function test_non_owner_cannot_import(): void
    {
        [, $token] = $this->signIn(Role::Manager);

        $this->withToken($token)->post('/api/items/import', ['file' => $this->csv(self::GOOD)], ['Accept' => 'application/json'])->assertForbidden();
    }
}
