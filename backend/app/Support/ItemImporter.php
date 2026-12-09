<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Impor barang dari CSV. Kunci baris adalah `code`: mengimpor ulang berkas yang sama
 * memperbarui barang yang ada dan tidak menggandakannya.
 *
 * Kolom: code, name, unit, price, cost (opsional), category (opsional), barcodes (opsional, dipisah `|`).
 */
class ItemImporter
{
    public const MAX_ROWS = 5000;

    /**
     * @return array{total: int, valid: int, created: int, updated: int, failed: list<array{line: int, errors: list<string>, row: array}>}
     */
    public function run(string $path, bool $apply): array
    {
        $handle = fopen($path, 'r');
        $header = $handle ? fgetcsv($handle, escape: '\\') : false;
        $header = $header ? array_map(fn ($h) => strtolower(trim(ltrim((string) $h, "\xEF\xBB\xBF"))), $header) : [];

        $missing = array_diff(['code', 'name', 'unit', 'price'], $header);
        if ($missing) {
            return $this->fail('Kolom wajib tidak ada: '.implode(', ', $missing));
        }

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($handle, escape: '\\')) !== false) {
            $line++;
            if ($cells === [null]) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                return $this->fail('Terlalu banyak baris (maksimal '.self::MAX_ROWS.').');
            }
            $rows[$line] = array_combine($header, array_pad(array_slice($cells, 0, count($header)), count($header), ''));
        }
        fclose($handle);

        $result = ['total' => count($rows), 'valid' => 0, 'created' => 0, 'updated' => 0, 'failed' => []];
        $seenCodes = [];
        $seenBarcodes = [];
        $good = [];

        foreach ($rows as $line => $row) {
            $row = array_map(fn ($v) => trim((string) $v), $row);
            $errors = $this->validate($row, $seenCodes, $seenBarcodes);

            if ($errors) {
                $result['failed'][] = ['line' => $line, 'errors' => $errors, 'row' => $row];

                continue;
            }
            $seenCodes[$row['code']] = true;
            foreach ($this->barcodes($row) as $b) {
                $seenBarcodes[$b] = $row['code'];
            }
            $good[] = $row;
        }

        $result['valid'] = count($good);

        foreach ($good as $row) {
            Item::where('code', $row['code'])->exists() ? $result['updated']++ : $result['created']++;
        }

        if ($apply) {
            DB::transaction(function () use ($good) {
                foreach ($good as $row) {
                    $this->upsert($row);
                }
            });
        }

        return $result;
    }

    /** @return list<string> */
    private function validate(array $row, array $seenCodes, array $seenBarcodes): array
    {
        $validator = Validator::make($row, [
            'code' => ['required', 'max:64'],
            'name' => ['required', 'max:255'],
            'unit' => ['required', 'max:32'],
            'price' => ['required', 'regex:/^\d{1,12}$/'],
            'cost' => ['nullable', 'regex:/^\d{1,12}$/'],
            'category' => ['nullable', 'max:64'],
        ], [
            'price.regex' => 'Harga harus bilangan bulat rupiah tanpa titik atau koma.',
            'cost.regex' => 'Harga beli harus bilangan bulat rupiah tanpa titik atau koma.',
        ]);
        $errors = $validator->errors()->all();

        if (isset($seenCodes[$row['code'] ?? ''])) {
            $errors[] = 'Kode ganda di dalam berkas.';
        }

        foreach ($this->barcodes($row) as $barcode) {
            if (strlen($barcode) > 64) {
                $errors[] = "Barcode terlalu panjang: {$barcode}";
            }
            if (isset($seenBarcodes[$barcode])) {
                $errors[] = "Barcode {$barcode} dipakai baris lain di berkas ini.";
            }
            $owner = ItemBarcode::where('barcode', $barcode)->first();
            if ($owner && Item::where('id', $owner->item_id)->where('code', '!=', $row['code'] ?? '')->exists()) {
                $errors[] = "Barcode {$barcode} sudah dipakai barang lain.";
            }
        }

        return $errors;
    }

    /** @return list<string> */
    private function barcodes(array $row): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode('|', $row['barcodes'] ?? '')))));
    }

    private function upsert(array $row): void
    {
        $unit = Unit::firstOrCreate(['name' => $row['unit']]);
        $category = ($row['category'] ?? '') !== '' ? Category::firstOrCreate(['name' => $row['category']]) : null;

        $item = Item::firstOrNew(['code' => $row['code']]);
        $item->fill([
            'name' => $row['name'],
            'base_unit_id' => $unit->id,
            'price' => (int) $row['price'],
            'category_id' => $category?->id,
        ]);
        if (($row['cost'] ?? '') !== '') {
            $item->cost = (int) $row['cost'];
        }
        $item->save();

        $barcodes = $this->barcodes($row);
        if ($barcodes) {
            $item->barcodes()->delete();
            $item->barcodes()->createMany(array_map(fn ($b) => ['barcode' => $b], $barcodes));
        }
        $item->touch();
    }

    /** @return array{total: int, valid: int, created: int, updated: int, failed: list<array>} */
    private function fail(string $message): array
    {
        return ['total' => 0, 'valid' => 0, 'created' => 0, 'updated' => 0, 'failed' => [['line' => 1, 'errors' => [$message], 'row' => []]]];
    }
}
