<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Support\Reports;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Laporan untuk Owner dan Manager. Biaya, margin, dan nilai stok hanya untuk Owner; Manager tidak melihat harga beli (aturan peran README). */
class ReportController extends Controller
{
    public function sales(Request $request): Response
    {
        $f = $this->range($request) + $request->validate(['group' => ['sometimes', 'in:day,month']]);

        return $this->out($request, 'penjualan', fn () => Reports::sales($f['from'], $f['to'], $f['group'] ?? 'day'));
    }

    public function items(Request $request): Response
    {
        $f = $this->range($request);

        return $this->out($request, 'barang', fn () => Reports::items($f['from'], $f['to'], $this->isOwner($request)));
    }

    public function cashiers(Request $request): Response
    {
        $f = $this->range($request);

        return $this->out($request, 'kasir', fn () => Reports::cashiers($f['from'], $f['to']));
    }

    public function deadStock(Request $request): Response
    {
        $f = $request->validate(['days' => ['sometimes', 'integer', 'between:7,365']]);

        return $this->out($request, 'stok-mati', fn () => Reports::deadStock($f['days'] ?? 60, $this->isOwner($request)));
    }

    public function stockValue(Request $request): Response
    {
        return $this->out($request, 'nilai-stok', fn () => Reports::stockValue());
    }

    private function isOwner(Request $request): bool
    {
        return $request->user()->role === Role::Owner;
    }

    /** @return array{from: string, to: string} */
    private function range(Request $request): array
    {
        return $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d']]);
    }

    private function out(Request $request, string $name, callable $build): Response
    {
        try {
            $data = $build();
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['to' => [$e->getMessage()]]], 422);
        }
        $request->validate(['format' => ['sometimes', 'in:json,csv']]);
        if ($request->query('format') !== 'csv') {
            return response()->json($data);
        }

        return response(self::csv($data['rows']), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"laporan-{$name}.csv\""]);
    }

    /** CSV dengan BOM UTF-8 (agar Excel membaca huruf Indonesia dengan benar). Sel yang diawali = + - @ diberi tanda kutip agar tidak dieksekusi sebagai rumus. @param list<array<string, mixed>> $rows */
    public static function csv(array $rows): string
    {
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        if ($rows) {
            fputcsv($out, array_keys($rows[0]), ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($out, array_map(function ($v) {
                    $v = is_bool($v) ? ($v ? 'ya' : 'tidak') : (string) ($v ?? '');

                    return $v !== '' && str_contains("=+-@\t\r", $v[0]) && ! is_numeric($v) ? "'".$v : $v;
                }, array_values($row)), ',', '"', '');
            }
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
