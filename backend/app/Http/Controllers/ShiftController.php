<?php

namespace App\Http\Controllers;

use App\Models\Shift;
use App\Support\Time;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Laporan shift untuk Owner dan Manager. Kasir tidak bisa melihat selisih, apalagi shift kasir lain. */
class ShiftController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'user_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'open' => ['sometimes', 'boolean'],
        ]);

        $shifts = Shift::with('user:id,name')
            ->when($f['user_id'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('opened_at', '>=', Time::utc($v)))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('opened_at', '<=', Time::utc($v)))
            ->when($request->has('open'), fn ($q) => $request->boolean('open') ? $q->whereNull('closed_at') : $q->whereNotNull('closed_at'))
            ->orderByDesc('opened_at')
            ->paginate(50);

        $shifts->getCollection()->transform(fn (Shift $s) => $this->present($s));

        return response()->json($shifts);
    }

    public function show(Shift $shift): JsonResponse
    {
        return response()->json($this->present($shift->load('user:id,name')) + [
            'movements' => $shift->movements()->orderBy('created_at')->get(['type', 'amount', 'reason', 'created_at']),
        ]);
    }

    /** @return array<string, mixed> */
    private function present(Shift $s): array
    {
        return [
            'id' => $s->id,
            'cashier' => $s->user?->name,
            'user_id' => $s->user_id,
            'opened_at' => $s->opened_at,
            'closed_at' => $s->closed_at,
            'opening_float' => $s->opening_float,
            'cash_sales' => $s->cashSales(),
            'cash_in' => $s->cashIn(),
            'cash_out' => $s->cashOut(),
            'cash_refunds' => $s->cashRefunds(),
            // pembayaran utang pelanggan yang diterima tunai, dikurangi kredit toko yang dikembalikan tunai
            'debt_cash' => $s->debtCash(),
            'expected_cash' => $s->expectedCash(),
            'counted_cash' => $s->counted_cash,
            'variance' => $s->variance(),
            'reconciled' => $s->reconciled(),
            'flags' => $s->flags ?? [],
        ];
    }
}
