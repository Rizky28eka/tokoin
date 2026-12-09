<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\Sale;
use App\Support\Audit;
use App\Support\ReturnIngestor;
use App\Support\SaleIngestor;
use App\Support\SaleVoidIngestor;
use App\Support\ShiftIngestor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncController extends Controller
{
    /**
     * Terima antrean operasi dari perangkat. Tiap operasi diproses dan dijawab sendiri-sendiri:
     * satu operasi buruk tidak membatalkan yang lain, dan operasi yang diulang tidak mencatat dua kali.
     */
    public function store(Request $request, SaleIngestor $sales, ShiftIngestor $shifts, ReturnIngestor $returns, SaleVoidIngestor $voids): JsonResponse
    {
        $data = $request->validate([
            'operations' => ['required', 'array', 'min:1', 'max:100'],
            'operations.*.id' => ['required', 'string', 'max:64'],
            'operations.*.type' => ['required', 'in:sale,shift_open,cash_movement,shift_close,return,sale_void'],
            'operations.*.payload' => ['required', 'array'],
        ]);

        $device = Device::findOrFail($request->user()->currentAccessToken()->device_id);
        $results = [];

        foreach ($data['operations'] as $op) {
            $result = match ($op['type']) {
                'sale' => $sales->ingest($op['id'], $op['payload'], $request->user(), $device),
                'shift_open' => $shifts->open($op['id'], $op['payload'], $request->user(), $device),
                'cash_movement' => $shifts->movement($op['id'], $op['payload'], $request->user(), $device),
                'shift_close' => $shifts->close($op['id'], $op['payload'], $request->user(), $device),
                'return' => $returns->ingest($op['id'], $op['payload'], $request->user(), $device),
                'sale_void' => $voids->ingest($op['id'], $op['payload'], $request->user(), $device),
            };

            if ($result['status'] === 'rejected') {
                Audit::record('sync.rejected', $request, meta: ['operation' => $op['id'], 'errors' => $result['errors']]);
            } elseif ($result['status'] === 'acknowledged' && $op['type'] === 'sale_void') {
                // siapa (kasir + penyetuju), apa (struk dan nilainya), kenapa (alasan), kapan (otomatis): wajib masuk log audit
                Audit::record('sale.voided', $request, Sale::where('receipt_no', $result['receipt_no'])->first(), $result['void']['reason'], [
                    'receipt_no' => $result['receipt_no'], 'total' => $result['void']['total'], 'approver_id' => $result['void']['approver_id'],
                ]);
            } elseif ($result['status'] === 'acknowledged' && $op['type'] === 'shift_close') {
                Audit::record('shift.closed', $request, meta: ['operation' => $op['id']]);
            } elseif ($result['status'] === 'acknowledged' && ! empty($result['flags'])) {
                Audit::record('sale.flagged', $request, meta: ['receipt_no' => $result['receipt_no'], 'flags' => $result['flags']]);
            }

            $results[] = ['id' => $op['id']] + $result;
        }

        return response()->json(['results' => $results]);
    }
}
