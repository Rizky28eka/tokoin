<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Item;
use App\Models\StockMovement;
use App\Support\Audit;
use App\Support\StockLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockController extends Controller
{
    /** Alasan koreksi stok dan arah yang masuk akal untuknya. */
    private const REASONS = [
        'opening' => 1,   // stok awal: hanya menambah, hanya Owner, hanya bila barang belum punya mutasi
        'damaged' => -1,
        'expired' => -1,
        'lost' => -1,
        'found' => 1,
        'correction' => 0, // koreksi bebas arah
    ];

    /** Koreksi stok manual. Selalu lewat StockLedger, selalu beralasan, selalu tercatat di log audit. */
    public function adjust(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:48', 'regex:/^[A-Za-z0-9._-]+$/'],
            'item_id' => ['required', 'integer', 'exists:items,id'],
            'quantity' => ['required', 'integer', 'not_in:0', 'between:-1000000,1000000'],
            'reason' => ['required', 'in:'.implode(',', array_keys(self::REASONS))],
            'note' => ['nullable', 'string', 'max:150'],
        ]);

        $direction = self::REASONS[$data['reason']];
        if ($direction !== 0 && ($data['quantity'] <=> 0) !== $direction) {
            return response()->json(['message' => $direction > 0 ? 'Alasan ini hanya untuk menambah stok.' : 'Alasan ini hanya untuk mengurangi stok.'], 422);
        }
        if ($data['reason'] === 'opening') {
            if (! $request->user()->hasRole(Role::Owner)) {
                return response()->json(['message' => 'Stok awal hanya boleh dimasukkan Owner.'], 403);
            }
            if (StockMovement::where('item_id', $data['item_id'])->exists()) {
                return response()->json(['message' => 'Barang ini sudah punya riwayat stok; gunakan koreksi dengan alasan.'], 422);
            }
        }

        $item = Item::findOrFail($data['item_id']);
        $before = (int) $item->stock_qty;
        $reason = $data['reason'].(($data['note'] ?? '') !== '' ? ': '.$data['note'] : '');
        $token = $request->user()->currentAccessToken();

        // stok negatif hanya boleh datang dari penjualan offline yang terlambat; koreksi manual tidak boleh menurunkannya di bawah 0
        $posted = DB::transaction(function () use ($item, $data, $request, $token, $reason) {
            $current = (int) Item::whereKey($item->id)->lockForUpdate()->value('stock_qty');
            if ($data['quantity'] < 0 && $current + $data['quantity'] < 0
                && ! StockMovement::where('type', 'adjustment')->where('ref', 'adj:'.$data['client_id'])->exists()) {
                return null;
            }

            return StockLedger::post($item->id, $data['quantity'], 'adjustment', 'adj:'.$data['client_id'], now(), $request->user()->id, $token?->device_id, $reason);
        });
        if ($posted === null) {
            return response()->json(['message' => "Stok tidak cukup (stok {$before}); koreksi ini akan membuat stok negatif. Hitung ulang rak atau lakukan opname."], 422);
        }

        $item->refresh();
        if ($posted) {
            Audit::record('stock.adjusted', $request, $item, $reason, ['delta' => $data['quantity'], 'before' => $before, 'after' => (int) $item->stock_qty]);
        }

        return response()->json(['item_id' => $item->id, 'stock_qty' => (int) $item->stock_qty, 'duplicate' => ! $posted], $posted ? 201 : 200);
    }

    /** Riwayat mutasi sebuah barang dengan saldo berjalan: menjelaskan mengapa stok sekarang sebesar itu. */
    public function movements(Request $request, Item $item): JsonResponse
    {
        $limit = (int) $request->integer('limit', 100);
        $limit = max(1, min($limit, 500));

        $running = 0;
        $rows = StockMovement::where('item_id', $item->id)->orderBy('occurred_at')->orderBy('id')->get()
            ->map(function (StockMovement $m) use (&$running) {
                $running += $m->quantity;

                return [
                    'id' => $m->id, 'type' => $m->type, 'ref' => $m->ref, 'quantity' => $m->quantity, 'balance' => $running,
                    'reason' => $m->reason, 'occurred_at' => $m->occurred_at, 'user_id' => $m->user_id,
                ];
            });

        return response()->json([
            'item_id' => $item->id,
            'stock_qty' => (int) $item->stock_qty,
            'explained' => $running === (int) $item->stock_qty,
            'movements' => $rows->slice(-$limit)->reverse()->values(),
        ]);
    }
}
