<?php

namespace App\Http\Controllers;

use App\Models\LedgerTransaction;
use App\Models\Shift;
use App\Models\Supplier;
use App\Support\Audit;
use App\Support\Payables;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Utang ke pemasok: ringkasan umur, faktur terbuka, pembayaran, dan rekening koran. Semuanya lewat buku besar (App\Support\Payables). */
class SupplierDebtController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['as_of' => ['sometimes', 'date_format:Y-m-d']]);
        $asOf = isset($data['as_of']) ? CarbonImmutable::parse($data['as_of'], config('app.timezone')) : CarbonImmutable::now(config('app.timezone'));

        return response()->json(Payables::report($asOf));
    }

    public function openInvoices(Supplier $supplier): JsonResponse
    {
        $balance = (int) $supplier->balance;

        return response()->json([
            'supplier_id' => $supplier->id, 'balance' => $balance, 'prepaid' => max(0, -$balance), 'items' => Payables::openInvoices($supplier->id),
        ]);
    }

    public function ledger(Supplier $supplier): JsonResponse
    {
        return response()->json(['supplier_id' => $supplier->id, 'name' => $supplier->name] + Payables::statement($supplier->id));
    }

    /**
     * Bayar pemasok. Melebihi utang ditolak kecuali `keep_prepayment` dikirim eksplisit (kelebihan = bayar di muka, saldo negatif).
     * Tunai keluar dari laci shift pembayar yang sedang terbuka; transfer tidak menyentuh laci.
     */
    public function pay(Request $request, Supplier $supplier): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9._-]+$/'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'method' => ['required', 'in:cash,transfer'],
            'note' => ['nullable', 'string', 'max:150'],
            'keep_prepayment' => ['sometimes', 'boolean'],
        ]);

        $result = DB::transaction(function () use ($request, $supplier, $data) {
            $locked = Supplier::whereKey($supplier->id)->lockForUpdate()->first();
            $ref = "sp:{$data['client_id']}";
            if (LedgerTransaction::where('type', 'supplier_payment')->where('ref', $ref)->exists()) {
                return ['duplicate' => true, 'supplier' => $locked];
            }

            $debt = max(0, (int) $locked->balance);
            $amount = (int) $data['amount'];
            if ($amount > $debt && ! ($data['keep_prepayment'] ?? false)) {
                return ['error' => $debt > 0
                    ? "Pembayaran melebihi utang (Rp {$debt}). Kurangi jumlahnya, atau catat kelebihannya sebagai bayar di muka."
                    : 'Tidak ada utang ke pemasok ini. Catat sebagai bayar di muka bila memang membayar lebih dulu.'];
            }

            $shift = null;
            if ($data['method'] === 'cash') {
                $shift = Shift::where('user_id', $request->user()->id)->whereNull('closed_at')->latest('id')->first();
                if (! $shift) {
                    return ['error' => 'Buka shift dulu: pembayaran tunai keluar dari laci shift yang sedang terbuka.'];
                }
            }

            Payables::payment($locked->id, $amount, $ref, now(), $data['method'], $shift?->id, $request->user()->id, $data['note'] ?? null);
            $applied = min($amount, $debt);
            Audit::record('supplier.payment', $request, $locked, $data['note'] ?? null, [
                'amount' => $amount, 'method' => $data['method'], 'applied' => $applied, 'prepaid_added' => $amount - $applied,
            ]);

            return ['duplicate' => false, 'supplier' => $locked->fresh(), 'applied' => $applied, 'added' => $amount - $applied];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], 422);
        }
        $s = $result['supplier']->fresh();

        return response()->json([
            'id' => $s->id, 'name' => $s->name, 'balance' => (int) $s->balance, 'duplicate' => $result['duplicate'],
            'applied' => $result['applied'] ?? null, 'prepaid_added' => $result['added'] ?? null,
        ], $result['duplicate'] ? 200 : 201);
    }
}
