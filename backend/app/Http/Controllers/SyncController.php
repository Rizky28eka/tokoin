<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Support\Audit;
use App\Support\SaleIngestor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncController extends Controller
{
    /**
     * Terima antrean operasi dari perangkat. Tiap operasi diproses dan dijawab sendiri-sendiri:
     * satu operasi buruk tidak membatalkan yang lain, dan operasi yang diulang tidak mencatat dua kali.
     */
    public function store(Request $request, SaleIngestor $sales): JsonResponse
    {
        $data = $request->validate([
            'operations' => ['required', 'array', 'min:1', 'max:100'],
            'operations.*.id' => ['required', 'string', 'max:64'],
            'operations.*.type' => ['required', 'in:sale'],
            'operations.*.payload' => ['required', 'array'],
        ]);

        $device = Device::findOrFail($request->user()->currentAccessToken()->device_id);
        $results = [];

        foreach ($data['operations'] as $op) {
            $result = $sales->ingest($op['id'], $op['payload'], $request->user(), $device);

            if ($result['status'] === 'rejected') {
                Audit::record('sync.rejected', $request, meta: ['operation' => $op['id'], 'errors' => $result['errors']]);
            } elseif ($result['status'] === 'acknowledged' && ! empty($result['flags'])) {
                Audit::record('sale.flagged', $request, meta: ['receipt_no' => $result['receipt_no'], 'flags' => $result['flags']]);
            }

            $results[] = ['id' => $op['id']] + $result;
        }

        return response()->json(['results' => $results]);
    }
}
