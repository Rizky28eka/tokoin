<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\StockFlag;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockFlagController extends Controller
{
    /** Daftar tanda stok negatif. `status`: open (bawaan), resolved, all. Nilai rupiah hanya untuk Owner/Manager. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', 'in:open,resolved,all']]);
        $status = $data['status'] ?? 'open';
        $costs = $request->user()->hasRole(Role::Owner, Role::Manager);

        $flags = StockFlag::with('item:id,name,cost,stock_qty')
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')->limit(200)->get();

        $rows = $flags->map(fn (StockFlag $f) => [
            'id' => $f->id, 'item_id' => $f->item_id, 'item_name' => $f->item->name, 'status' => $f->status,
            'stock_qty' => (int) $f->item->stock_qty, 'lowest_qty' => $f->lowest_qty,
            'cause' => ['type' => $f->cause_type, 'ref' => $f->cause_ref],
            'cause_occurred_at' => $f->cause_occurred_at, 'opened_at' => $f->opened_at,
            // selisih antara kapan kejadiannya dan kapan server mengetahuinya: penjualan offline yang terlambat
            'late_minutes' => max(0, (int) round($f->cause_occurred_at->diffInSeconds($f->opened_at, false) / 60)),
            'resolved_at' => $f->resolved_at, 'resolved_by' => $f->resolved_type,
            'reviewed' => $f->reviewed_at !== null, 'review_note' => $f->review_note,
        ]);

        $open = $flags->where('status', 'open');
        $summary = ['open' => $open->count(), 'units_short' => $open->sum(fn ($f) => max(0, -(int) $f->item->stock_qty))];
        if ($costs) {
            $summary['value_short'] = $open->sum(fn ($f) => max(0, -(int) $f->item->stock_qty) * (int) $f->item->cost);
        }

        return response()->json(['data' => $rows, 'summary' => $summary]);
    }

    /** Owner/Manager menandai bahwa tanda sudah ditinjau (dengan catatan). Tanda tetap terbuka sampai stoknya kembali >= 0. */
    public function review(Request $request, StockFlag $flag): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:200']]);

        $flag->forceFill(['reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_note' => $data['note']])->save();
        Audit::record('stock.flag_reviewed', $request, $flag, $data['note'], ['item_id' => $flag->item_id]);

        return response()->json(['id' => $flag->id, 'status' => $flag->status, 'reviewed' => true]);
    }
}
