<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\Order;
use App\Support\Audit;
use App\Support\Orders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Alur status pesanan: new -> confirmed -> ready, dan batal dari status mana pun yang masih berjalan. `done` hanya dicapai lewat
 * konversi menjadi penjualan (5.4), supaya stok tidak pernah lepas tanpa mutasi keluar. Mengulang transisi yang sama tidak berbahaya.
 * Mengonfirmasi MENAHAN stok: tidak boleh menjanjikan lebih dari (stok - yang sudah ditahan pesanan lain).
 */
class OrderStatusController extends Controller
{
    public function confirm(Request $request, Order $order): JsonResponse
    {
        return $this->transition($request, $order, 'confirmed', function (Order $o) use ($request) {
            if ($o->status !== 'new') {
                return ['error' => 'Hanya pesanan baru yang bisa dikonfirmasi.'];
            }

            // kunci baris barang agar dua konfirmasi serentak tidak sama-sama lolos
            $need = $o->lines()->get()->groupBy('item_id')->map(fn ($g) => (int) $g->sum('base_qty'));
            $items = Item::whereIn('id', $need->keys())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $reserved = Orders::reserved($need->keys()->all());
            $short = [];
            foreach ($need as $itemId => $qty) {
                $free = (int) $items[$itemId]->stock_qty - ($reserved[$itemId] ?? 0);
                if ($free < $qty) {
                    $short[] = "{$items[$itemId]->name}: butuh {$qty}, yang bisa dijanjikan hanya ".max(0, $free).'.';
                }
            }
            if ($short) {
                return ['error' => 'Stok tidak cukup untuk dikonfirmasi. '.implode(' ', $short)];
            }

            $o->forceFill([
                'status' => 'confirmed', 'confirmed_at' => now(), 'confirmed_by' => $request->user()->id,
                'expires_at' => now()->addHours(Orders::holdHours()),
            ])->save();

            return ['audit' => 'order.confirmed', 'reason' => null];
        });
    }

    public function ready(Request $request, Order $order): JsonResponse
    {
        return $this->transition($request, $order, 'ready', function (Order $o) {
            if ($o->status !== 'confirmed') {
                return ['error' => 'Hanya pesanan yang sudah dikonfirmasi yang bisa ditandai siap.'];
            }
            $o->forceFill(['status' => 'ready', 'ready_at' => now()])->save();

            return ['audit' => 'order.ready', 'reason' => null];
        });
    }

    public function cancel(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:150']]);

        return $this->transition($request, $order, 'cancelled', function (Order $o) use ($request, $data) {
            if (! in_array($o->status, Orders::OPEN, true)) {
                return ['error' => 'Pesanan ini sudah tidak bisa dibatalkan.'];
            }
            $o->forceFill([
                'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $request->user()->id, 'cancel_reason' => trim($data['reason']),
            ])->save();

            return ['audit' => 'order.cancelled', 'reason' => trim($data['reason'])];
        });
    }

    /**
     * @param  callable(Order): array{error?: string, audit?: string, reason?: ?string}  $apply
     */
    private function transition(Request $request, Order $order, string $target, callable $apply): JsonResponse
    {
        $result = DB::transaction(function () use ($order, $target, $apply, $request) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();

            if ($locked->status === $target) {
                return ['order' => $locked, 'duplicate' => true];
            }
            // batas waktu sudah lewat tetapi belum ditandai: tandai dulu, lalu tolak
            if (Orders::expire($locked->id)) {
                return ['error' => 'Pesanan ini sudah kedaluwarsa.'];
            }
            $locked->refresh();

            $r = $apply($locked);
            if (isset($r['error'])) {
                return ['error' => $r['error']];
            }
            Audit::record($r['audit'], $request, $locked, $r['reason'] ?? null, ['code' => $locked->code, 'total' => $locked->total]);

            return ['order' => $locked->fresh(), 'duplicate' => false];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], 422);
        }

        return response()->json(OrderController::detail($result['order']) + ['duplicate' => $result['duplicate']]);
    }
}
