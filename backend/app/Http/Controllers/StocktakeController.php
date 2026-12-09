<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Item;
use App\Models\StockMovement;
use App\Models\Stocktake;
use App\Models\StocktakeLine;
use App\Support\Audit;
use App\Support\StockLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opname stok. Penghitung tidak pernah menerima stok sistem atau selisih (hitung buta). Selisih baru diposting saat Owner
 * menyetujui, dan diterapkan ke stok SAAT INI (bukan "set ke hitungan"), sehingga penjualan setelah penghitungan tetap terhitung.
 */
class StocktakeController extends Controller
{
    /** Alasan selisih dan arah yang masuk akal untuknya (tanpa `opening`: opname bukan stok awal). */
    private const REASONS = ['damaged' => -1, 'expired' => -1, 'lost' => -1, 'found' => 1, 'correction' => 0];

    public function index(): JsonResponse
    {
        $rows = Stocktake::withCount('lines')->orderByDesc('id')->limit(100)->get()->map(fn (Stocktake $s) => [
            'id' => $s->id, 'label' => $s->label, 'status' => $s->status, 'lines' => $s->lines_count,
            'created_by' => $s->created_by, 'submitted_at' => $s->submitted_at,
        ]);

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:48', 'regex:/^[A-Za-z0-9._-]+$/'],
            'label' => ['required', 'string', 'max:100'],
        ]);

        if ($existing = Stocktake::where('client_id', $data['client_id'])->first()) {
            return response()->json(['id' => $existing->id, 'status' => $existing->status, 'duplicate' => true]);
        }

        $s = Stocktake::create($data + ['created_by' => $request->user()->id]);
        Audit::record('stocktake.opened', $request, $s, $s->label);

        return response()->json(['id' => $s->id, 'status' => $s->status, 'duplicate' => false], 201);
    }

    public function show(Request $request, Stocktake $stocktake): JsonResponse
    {
        $stocktake->load('lines.item');
        $reviewer = $request->user()->hasRole(Role::Owner, Role::Manager);
        // selisih hanya terlihat oleh peninjau SETELAH hitungan dikirim; selama terbuka siapa pun (termasuk Owner) hanya melihat hitungannya
        $showVariance = $reviewer && $stocktake->status !== 'open';

        $lines = $stocktake->lines->map(fn (StocktakeLine $l) => [
            'line_id' => $l->id, 'item_id' => $l->item_id, 'item_name' => $l->item->name, 'counted_qty' => $l->counted_qty,
        ] + ($showVariance ? [
            'expected_qty' => $l->expected_qty, 'variance' => $l->variance(), 'value' => $l->variance() * (int) $l->item->cost, 'reason' => $l->reason,
        ] : []))->values();

        $out = [
            'id' => $stocktake->id, 'label' => $stocktake->label, 'status' => $stocktake->status,
            'submitted_at' => $stocktake->submitted_at, 'review_note' => $stocktake->review_note, 'lines' => $lines,
        ];
        if ($showVariance) {
            $out['summary'] = [
                'plus' => $stocktake->lines->sum(fn ($l) => max(0, $l->variance())),
                'minus' => $stocktake->lines->sum(fn ($l) => max(0, -$l->variance())),
                'value' => $stocktake->lines->sum(fn ($l) => $l->variance() * (int) $l->item->cost),
            ];
        }

        return response()->json($out);
    }

    /** Catat atau ganti hitungan beberapa barang. Beberapa satuan untuk barang yang sama dijumlahkan; kiriman berikutnya menggantikan. */
    public function counts(Request $request, Stocktake $stocktake): JsonResponse
    {
        if ($stocktake->status !== 'open') {
            return response()->json(['message' => 'Opname ini sudah dikirim; hitungan tidak bisa diubah.'], 422);
        }
        $data = $request->validate([
            'counts' => ['required', 'array', 'min:1', 'max:500'],
            'counts.*.item_id' => ['required', 'integer', 'exists:items,id'],
            'counts.*.unit_id' => ['required', 'integer', 'exists:units,id'],
            'counts.*.qty' => ['required', 'integer', 'between:0,1000000'],
        ]);

        $perItem = [];
        foreach ($data['counts'] as $i => $c) {
            $item = Item::with('conversions')->find($c['item_id']);
            $factor = (int) $c['unit_id'] === $item->base_unit_id ? 1 : $item->conversions->firstWhere('unit_id', (int) $c['unit_id'])?->factor;
            if (! $factor) {
                throw ValidationException::withMessages(["counts.$i.unit_id" => "Satuan ini bukan satuan {$item->name}."]);
            }
            $perItem[$item->id] = ($perItem[$item->id] ?? 0) + (int) $c['qty'] * $factor;
        }

        DB::transaction(function () use ($perItem, $stocktake) {
            foreach ($perItem as $itemId => $base) {
                // stok sistem diambil sekarang dan disimpan; penghitung tidak pernah menerimanya
                $expected = (int) Item::whereKey($itemId)->lockForUpdate()->value('stock_qty');
                StocktakeLine::updateOrCreate(
                    ['stocktake_id' => $stocktake->id, 'item_id' => $itemId],
                    ['counted_qty' => $base, 'expected_qty' => $expected, 'counted_at' => now(), 'reason' => null],
                );
            }
        });

        return response()->json(['id' => $stocktake->id, 'counted_items' => count($perItem)]);
    }

    public function submit(Request $request, Stocktake $stocktake): JsonResponse
    {
        if ($stocktake->status !== 'open') {
            return response()->json(['message' => 'Opname ini sudah dikirim.'], 422);
        }
        if (! $stocktake->lines()->exists()) {
            return response()->json(['message' => 'Belum ada barang yang dihitung.'], 422);
        }

        $stocktake->forceFill(['status' => 'submitted', 'submitted_at' => now()])->save();
        Audit::record('stocktake.submitted', $request, $stocktake, $stocktake->label, ['lines' => $stocktake->lines()->count()]);

        return response()->json(['id' => $stocktake->id, 'status' => 'submitted']);
    }

    /**
     * Owner menyetujui: tiap baris yang berselisih wajib beralasan (sesuai arahnya), lalu semua diposting sekaligus.
     * Satu kesalahan membatalkan seluruhnya.
     */
    public function approve(Request $request, Stocktake $stocktake): JsonResponse
    {
        $data = $request->validate([
            'reviews' => ['present', 'array', 'max:500'],
            'reviews.*.line_id' => ['required', 'integer'],
            'reviews.*.reason' => ['required', 'string'],
            'reviews.*.note' => ['nullable', 'string', 'max:100'],
        ]);

        $token = $request->user()->currentAccessToken();
        $result = DB::transaction(function () use ($stocktake, $data, $request, $token) {
            $s = Stocktake::whereKey($stocktake->id)->lockForUpdate()->first();
            if ($s->status !== 'submitted') {
                return ['error' => 'Hanya opname yang sudah dikirim dan belum ditinjau yang bisa disetujui.'];
            }

            $lines = $s->lines()->with('item')->get()->keyBy('id');
            $reviews = collect($data['reviews'])->keyBy('line_id');
            if ($unknown = $reviews->keys()->diff($lines->keys())->first()) {
                return ['error' => "Baris $unknown bukan bagian dari opname ini."];
            }

            $problems = [];
            $post = [];
            foreach ($lines as $line) {
                $variance = $line->variance();
                if ($variance === 0) {
                    continue;
                }
                $review = $reviews->get($line->id);
                $name = $line->item->name;
                if (! $review) {
                    $problems[] = "$name: selisih $variance belum diberi alasan.";

                    continue;
                }
                if (! array_key_exists($review['reason'], self::REASONS)) {
                    $problems[] = "$name: alasan tidak dikenal.";

                    continue;
                }
                $direction = self::REASONS[$review['reason']];
                if ($direction !== 0 && ($variance <=> 0) !== $direction) {
                    $problems[] = "$name: alasan {$review['reason']} tidak cocok dengan selisih $variance.";

                    continue;
                }
                if (StockMovement::where('item_id', $line->item_id)->where('type', 'stocktake')->where('created_at', '>', $line->counted_at)->exists()) {
                    $problems[] = "$name: sudah dikoreksi opname lain setelah dihitung; hitung ulang.";

                    continue;
                }
                $post[] = [$line, $variance, $review];
            }
            if ($problems) {
                return ['problems' => $problems];
            }

            $plus = $minus = $value = 0;
            foreach ($post as [$line, $variance, $review]) {
                $reason = "opname {$s->label}: {$review['reason']}".(($review['note'] ?? '') !== '' ? ' - '.$review['note'] : '');
                StockLedger::post($line->item_id, $variance, 'stocktake', "stocktake_line:{$line->id}", now(), $request->user()->id, $token?->device_id, $reason);
                $line->forceFill(['reason' => $reason])->save();
                $plus += max(0, $variance);
                $minus += max(0, -$variance);
                $value += $variance * (int) $line->item->cost;
            }

            $s->forceFill(['status' => 'approved', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()])->save();
            Audit::record('stocktake.approved', $request, $s, $s->label, ['lines' => count($post), 'plus' => $plus, 'minus' => $minus, 'value' => $value]);

            return ['status' => 'approved', 'posted' => count($post), 'plus' => $plus, 'minus' => $minus, 'value' => $value];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], 422);
        }
        if (isset($result['problems'])) {
            return response()->json(['message' => $result['problems'][0], 'errors' => ['reviews' => $result['problems']]], 422);
        }

        return response()->json($result);
    }

    public function reject(Request $request, Stocktake $stocktake): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);

        $ok = DB::transaction(function () use ($stocktake, $data, $request) {
            $s = Stocktake::whereKey($stocktake->id)->lockForUpdate()->first();
            if ($s->status !== 'submitted') {
                return false;
            }
            $s->forceFill(['status' => 'rejected', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_note' => $data['reason']])->save();
            Audit::record('stocktake.rejected', $request, $s, $data['reason']);

            return true;
        });

        return $ok
            ? response()->json(['id' => $stocktake->id, 'status' => 'rejected'])
            : response()->json(['message' => 'Hanya opname yang sudah dikirim dan belum ditinjau yang bisa ditolak.'], 422);
    }
}
