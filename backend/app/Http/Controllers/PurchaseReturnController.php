<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseLine;
use App\Models\PurchaseReturn;
use App\Support\Audit;
use App\Support\BatchLedger;
use App\Support\Payables;
use App\Support\Refund;
use App\Support\StockLedger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Retur barang ke pemasok atas sebuah faktur. Barang keluar dari stok (dan dari batch asalnya), utang FAKTUR ITU berkurang
 * sebesar nilainya. Nilai memakai pembulatan kumulatif yang sama dengan retur penjualan (App\Support\Refund), jadi meretur semuanya
 * persis sama dengan total baris faktur.
 */
class PurchaseReturnController extends Controller
{
    public function store(Request $request, PurchaseInvoice $purchase): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:48', 'regex:/^[A-Za-z0-9._-]+$/'],
            'reason' => ['required', 'string', 'min:3', 'max:150'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.purchase_line_id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);

        if ($existing = PurchaseReturn::where('client_id', $data['client_id'])->first()) {
            return response()->json(['id' => $existing->id, 'total' => $existing->total, 'duplicate' => true]);
        }

        try {
            $result = DB::transaction(fn () => $this->post($request, $purchase, $data));
        } catch (UniqueConstraintViolationException) {
            $existing = PurchaseReturn::where('client_id', $data['client_id'])->first();

            return $existing
                ? response()->json(['id' => $existing->id, 'total' => $existing->total, 'duplicate' => true])
                : response()->json(['message' => 'Retur ini bentrok dengan retur lain; coba lagi.'], 409);
        }

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], 422);
        }

        return response()->json($result, 201);
    }

    /** @return array<string, mixed> */
    private function post(Request $request, PurchaseInvoice $purchase, array $data): array
    {
        // jumlah per baris digabung bila baris yang sama muncul dua kali
        $want = [];
        foreach ($data['lines'] as $l) {
            $want[(int) $l['purchase_line_id']] = ($want[(int) $l['purchase_line_id']] ?? 0) + (int) $l['qty'];
        }

        $plan = [];
        $total = 0;
        foreach ($want as $lineId => $qty) {
            $line = PurchaseLine::where('id', $lineId)->where('purchase_invoice_id', $purchase->id)->first();
            if (! $line) {
                return ['error' => "Baris {$lineId} bukan bagian dari faktur ini."];
            }
            $before = (int) DB::table('purchase_return_lines')->where('purchase_line_id', $line->id)->sum('qty');
            if ($qty > $line->qty - $before) {
                return ['error' => 'Hanya '.($line->qty - $before).' lagi yang bisa diretur dari baris ini (diterima '.$line->qty.', sudah diretur '.$before.').'];
            }

            $base = intdiv($line->base_qty, $line->qty) * $qty;
            $item = Item::whereKey($line->item_id)->lockForUpdate()->first();
            if ((int) $item->stock_qty < $base) {
                return ['error' => "Stok {$item->name} hanya {$item->stock_qty}; tidak bisa meretur {$base}."];
            }
            if ($line->batch_id && BatchLedger::remaining($line->batch_id) < $base) {
                return ['error' => "Sisa batch {$item->name} kurang dari {$base}; barang dari batch itu sudah terjual atau dimusnahkan."];
            }

            $amount = Refund::amount((int) $line->line_total, (int) $line->qty, $before, $qty);
            $plan[] = [$line, $qty, $base, $amount, $item];
            $total += $amount;
        }

        $return = PurchaseReturn::create([
            'client_id' => $data['client_id'], 'purchase_invoice_id' => $purchase->id, 'user_id' => $request->user()->id,
            'total' => $total, 'reason' => trim($data['reason']), 'returned_at' => now(),
        ]);
        $token = $request->user()->currentAccessToken();
        $out = [];
        foreach ($plan as [$line, $qty, $base, $amount, $item]) {
            $rl = $return->lines()->create(['purchase_line_id' => $line->id, 'qty' => $qty, 'amount' => $amount]);
            $ref = "purchase_return_line:{$rl->id}";
            StockLedger::post($item->id, -$base, 'purchase_return', $ref, now(), $request->user()->id, $token?->device_id, 'retur ke pemasok: '.trim($data['reason']));
            if ($line->batch_id) {
                BatchLedger::post($line->batch_id, -$base, 'purchase_return', $ref, now());
            }
            $out[] = ['purchase_line_id' => $line->id, 'qty' => $qty, 'amount' => $amount];
        }

        if ($total > 0) {
            Payables::purchaseReturn($purchase->supplier_id, $purchase->id, $total, (string) $return->id, now(), $request->user()->id, trim($data['reason']));
        }
        Audit::record('purchase.returned', $request, $return, trim($data['reason']), ['invoice_id' => $purchase->id, 'total' => $total, 'lines' => count($plan)]);

        return ['id' => $return->id, 'total' => $total, 'lines' => $out, 'supplier_balance' => (int) $purchase->supplier()->value('balance'), 'duplicate' => false];
    }
}
