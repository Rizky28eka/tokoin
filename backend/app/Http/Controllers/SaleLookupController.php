<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Cari struk asli (mis. dibuat di perangkat lain) untuk retur. Tidak membuka harga beli atau data pelanggan. */
class SaleLookupController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['receipt_no' => ['required', 'string', 'max:40']]);
        $sale = Sale::where('receipt_no', $data['receipt_no'])->first();
        if (! $sale) {
            return response()->json(['message' => 'Struk tidak ditemukan di server. Mungkin belum tersinkron.'], 404);
        }

        $lines = $sale->lines()->orderBy('id')->get();
        $returned = DB::table('return_lines')->whereIn('sale_line_id', $lines->pluck('id'))
            ->groupBy('sale_line_id')->selectRaw('sale_line_id, SUM(qty) as q')->pluck('q', 'sale_line_id');
        $paid = SalePayment::where('sale_id', $sale->id)->groupBy('method')->selectRaw('method, SUM(amount) as a')->pluck('a', 'method');
        $refunded = DB::table('return_refunds')->join('returns', 'returns.id', '=', 'return_refunds.return_id')
            ->where('returns.sale_id', $sale->id)->groupBy('return_refunds.method')
            ->selectRaw('return_refunds.method as m, SUM(return_refunds.amount) as a')->pluck('a', 'm');

        return response()->json([
            'id' => $sale->client_id,
            'receipt_no' => $sale->receipt_no,
            'sold_at' => $sale->sold_at->toIso8601String(),
            'total' => $sale->total,
            'delivery_fee' => (int) $sale->delivery_fee,
            'status' => $sale->status,
            'window_days' => (int) (Setting::current()['return_window_days'] ?? 7),
            'lines' => $lines->values()->map(fn ($l, $i) => [
                'index' => $i, 'item_id' => $l->item_id, 'name' => $l->name, 'unit_id' => $l->unit_id,
                'qty' => $l->qty, 'base_qty' => $l->base_qty, 'unit_price' => $l->unit_price, 'total' => $l->total, 'returned_qty' => (int) ($returned[$l->id] ?? 0),
            ])->all(),
            'paid' => ['cash' => (int) ($paid['cash'] ?? 0), 'qris' => (int) ($paid['qris'] ?? 0), 'kasbon' => (int) ($paid['kasbon'] ?? 0)],
            'refunded' => ['cash' => (int) ($refunded['cash'] ?? 0), 'qris' => (int) ($refunded['qris'] ?? 0), 'kasbon' => (int) ($refunded['kasbon'] ?? 0)],
        ]);
    }
}
