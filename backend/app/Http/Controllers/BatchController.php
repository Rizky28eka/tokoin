<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Batch;
use App\Models\BatchAllocation;
use App\Models\Setting;
use App\Support\Audit;
use App\Support\BatchLedger;
use App\Support\StockLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BatchController extends Controller
{
    /** Daftar batch yang masih ada barangnya. `status`: expired (daftar pemusnahan), expiring (segera), ok, atau bawaan expired+expiring. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', 'in:expired,expiring,ok,attention']]);
        $status = $data['status'] ?? 'attention';
        $today = Carbon::today(config('app.timezone'));
        $warnDays = (int) (Setting::current()['expiry_warning_days'] ?? 30);
        $costs = $request->user()->hasRole(Role::Owner, Role::Manager);

        $rows = Batch::with('item:id,name,cost')
            ->selectRaw('batches.*, (SELECT COALESCE(SUM(quantity), 0) FROM batch_allocations WHERE batch_allocations.batch_id = batches.id) AS qty_left')
            ->orderBy('expiry_date')->orderBy('id')->get()
            ->filter(fn ($b) => (int) $b->qty_left > 0)
            ->map(function ($b) use ($today, $costs) {
                $days = (int) $today->diffInDays($b->expiry_date->copy()->startOfDay(), false);

                return [
                    'batch_id' => $b->id, 'item_id' => $b->item_id, 'item_name' => $b->item->name, 'batch_no' => $b->batch_no,
                    'expiry_date' => $b->expiry_date->toDateString(), 'qty' => (int) $b->qty_left, 'days_left' => $days,
                ] + ($costs ? ['loss_value' => (int) $b->qty_left * (int) $b->item->cost] : []);
            })
            ->filter(fn ($r) => match ($status) {
                'expired' => $r['days_left'] < 0,
                'expiring' => $r['days_left'] >= 0 && $r['days_left'] <= $warnDays,
                'ok' => $r['days_left'] > $warnDays,
                default => $r['days_left'] <= $warnDays,
            })->values();

        return response()->json(['data' => $rows]);
    }

    /** Musnahkan SELURUH sisa batch yang sudah kedaluwarsa: stok berkurang lewat buku besar dan tercatat di log audit. */
    public function writeOff(Request $request, Batch $batch): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9._-]+$/'],
            'note' => ['nullable', 'string', 'max:150'],
        ]);
        $ref = "wo:{$data['client_id']}:{$batch->id}";

        if (BatchAllocation::where('batch_id', $batch->id)->where('type', 'write_off')->where('ref', $ref)->exists()) {
            return response()->json(['batch_id' => $batch->id, 'duplicate' => true]);
        }

        $token = $request->user()->currentAccessToken();
        $result = DB::transaction(function () use ($batch, $ref, $data, $request, $token) {
            $locked = Batch::with('item')->whereKey($batch->id)->lockForUpdate()->first();
            $qty = BatchLedger::remaining($locked->id);
            if ($locked->expiry_date->toDateString() >= Carbon::today(config('app.timezone'))->toDateString()) {
                return ['error' => 'Hanya batch yang sudah kedaluwarsa yang bisa dimusnahkan; barang lain dikoreksi lewat koreksi stok.'];
            }
            if ($qty <= 0) {
                return ['error' => 'Batch ini sudah kosong.'];
            }

            $reason = 'expired: musnah batch '.($locked->batch_no !== '' ? $locked->batch_no : '#'.$locked->id).(($data['note'] ?? '') !== '' ? ' - '.$data['note'] : '');
            StockLedger::post($locked->item_id, -$qty, 'adjustment', $ref, now(), $request->user()->id, $token?->device_id, $reason);
            BatchLedger::post($locked->id, -$qty, 'write_off', $ref, now());
            Audit::record('batch.written_off', $request, $locked, $reason, [
                'item_id' => $locked->item_id, 'qty' => $qty, 'expiry_date' => $locked->expiry_date->toDateString(),
            ]);

            return ['batch_id' => $locked->id, 'qty' => $qty, 'duplicate' => false];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], 422);
        }

        return response()->json($result, 201);
    }
}
