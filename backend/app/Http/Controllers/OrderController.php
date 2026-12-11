<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\Order;
use App\Models\Setting;
use App\Support\OrderMessage;
use App\Support\Orders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Kotak masuk pesanan untuk Owner/Manager. */
class OrderController extends Controller
{
    private const STATUSES = ['new', 'confirmed', 'ready', 'done', 'cancelled', 'expired'];

    public function index(Request $request): JsonResponse
    {
        Orders::expireDue(); // status kotak masuk selalu mutakhir, tanpa bergantung pada penjadwal
        $data = $request->validate(['status' => ['sometimes', 'in:'.implode(',', self::STATUSES)]]);

        $rows = Order::query()->withCount('lines')
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get()
            ->map(fn (Order $o) => [
                'id' => $o->id, 'code' => $o->code, 'status' => $o->status, 'customer_name' => $o->customer_name,
                'customer_phone' => $o->customer_phone, 'total' => $o->total, 'lines' => $o->lines_count, 'created_at' => $o->created_at,
                'fulfillment' => $o->fulfillment, 'pickup_date' => $o->pickup_date?->format('Y-m-d'), 'pickup_slot' => $o->pickup_slot, 'delivery_zone' => $o->delivery_zone_name,
            ]);

        return response()->json([
            'data' => $rows,
            'summary' => ['new' => Order::where('status', 'new')->count()] + Order::query()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->all(),
        ]);
    }

    public function show(Order $order): JsonResponse
    {
        Orders::expire($order->id);

        return response()->json(self::detail($order->fresh()));
    }

    /**
     * Rincian pesanan untuk Owner/Manager. Untuk pesanan yang menahan stok, `short_by` menunjukkan kekurangan stok FISIK saat ini
     * (mis. barangnya terjual di kasir setelah dikonfirmasi); pesanan tidak dibatalkan otomatis, Owner yang memutuskan.
     *
     * @return array<string, mixed>
     */
    public static function detail(Order $order): array
    {
        $order->load('lines');
        $shop = (string) (Setting::current()['shop_name'] ?? 'Toko');
        $holding = in_array($order->status, Orders::HOLDING, true) && $order->expires_at !== null && $order->expires_at->isFuture();

        $need = $order->lines->groupBy('item_id')->map(fn ($g) => (int) $g->sum('base_qty'));
        $stock = $holding ? Item::whereIn('id', $need->keys())->pluck('stock_qty', 'id') : collect();
        $left = [];
        $lines = $order->lines->map(function ($l) use ($holding, $need, $stock, &$left) {
            $short = 0;
            if ($holding) {
                // kekurangan per barang dibagi ke baris-barisnya berurutan agar jumlahnya sama dengan kekurangan barang itu
                $left[$l->item_id] ??= max(0, $need[$l->item_id] - max(0, (int) $stock[$l->item_id]));
                $short = min($l->base_qty, $left[$l->item_id]);
                $left[$l->item_id] -= $short;
            }

            return ['item_id' => $l->item_id, 'name' => $l->name, 'unit' => $l->unit_name, 'qty' => $l->qty, 'base_qty' => (int) $l->base_qty, 'unit_price' => $l->unit_price, 'line_total' => $l->line_total, 'short_by' => $short];
        })->values()->all();

        return [
            'id' => $order->id, 'code' => $order->code, 'status' => $order->status, 'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone, 'note' => $order->note, 'total' => $order->total, 'created_at' => $order->created_at,
            'fulfillment' => $order->fulfillment, 'pickup_date' => $order->pickup_date?->format('Y-m-d'), 'pickup_slot' => $order->pickup_slot,
            'delivery_zone' => $order->delivery_zone_name, 'delivery_fee' => $order->delivery_fee, 'address' => $order->address, 'sale_id' => $order->sale_id,
            'expires_at' => $order->expires_at, 'confirmed_at' => $order->confirmed_at, 'ready_at' => $order->ready_at,
            'cancelled_at' => $order->cancelled_at, 'cancel_reason' => $order->cancel_reason,
            'reserved' => $holding,
            'has_shortfall' => (bool) array_filter($lines, fn ($l) => $l['short_by'] > 0),
            'lines' => $lines,
            'customer_whatsapp_url' => OrderMessage::link($order->customer_phone, OrderMessage::toCustomer($order, $shop)),
        ];
    }
}
