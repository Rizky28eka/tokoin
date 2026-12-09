<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Setting;
use App\Support\OrderMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Kotak masuk pesanan untuk Owner/Manager. */
class OrderController extends Controller
{
    private const STATUSES = ['new', 'confirmed', 'ready', 'done', 'cancelled', 'expired'];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', 'in:'.implode(',', self::STATUSES)]]);

        $rows = Order::query()->withCount('lines')
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get()
            ->map(fn (Order $o) => [
                'id' => $o->id, 'code' => $o->code, 'status' => $o->status, 'customer_name' => $o->customer_name,
                'customer_phone' => $o->customer_phone, 'total' => $o->total, 'lines' => $o->lines_count, 'created_at' => $o->created_at,
            ]);

        return response()->json([
            'data' => $rows,
            'summary' => ['new' => Order::where('status', 'new')->count()] + Order::query()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->all(),
        ]);
    }

    public function show(Order $order): JsonResponse
    {
        $order->load('lines');
        $shop = (string) (Setting::current()['shop_name'] ?? 'Toko');

        return response()->json([
            'id' => $order->id, 'code' => $order->code, 'status' => $order->status, 'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone, 'note' => $order->note, 'total' => $order->total, 'created_at' => $order->created_at,
            'lines' => $order->lines->map(fn ($l) => [
                'name' => $l->name, 'unit' => $l->unit_name, 'qty' => $l->qty, 'unit_price' => $l->unit_price, 'line_total' => $l->line_total,
            ])->values()->all(),
            'customer_whatsapp_url' => OrderMessage::link($order->customer_phone, OrderMessage::toCustomer($order, $shop)),
        ]);
    }
}
