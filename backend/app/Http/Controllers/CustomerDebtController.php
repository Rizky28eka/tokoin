<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\LedgerTransaction;
use App\Models\Shift;
use App\Support\Audit;
use App\Support\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Pembayaran utang pelanggan, penghapusan piutang, dan pengembalian kredit toko. Semuanya online dan lewat buku besar
 * (App\Support\Ledger); tunai ikut laci shift penerima (Shift::debtCash), QRIS tidak.
 */
class CustomerDebtController extends Controller
{
    private const CLIENT_ID = ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9._-]+$/'];

    /** Utang terbuka (utang tertua lebih dulu, setelah semua kredit dialokasikan) dan kredit toko. */
    public function openItems(Customer $customer): JsonResponse
    {
        $balance = (int) $customer->balance;

        return response()->json([
            'customer_id' => $customer->id, 'balance' => $balance, 'store_credit' => max(0, -$balance), 'items' => Ledger::openItems($customer->id),
        ]);
    }

    /**
     * Terima pembayaran utang. Pembayaran yang melebihi utang ditolak kecuali `keep_credit` dikirim eksplisit: kelebihannya menjadi
     * kredit toko (saldo negatif) yang dipakai otomatis oleh kasbon berikutnya. Mencegah salah ketik nol menjadi kredit diam-diam.
     */
    public function pay(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'client_id' => self::CLIENT_ID,
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'method' => ['required', 'in:cash,qris'],
            'note' => ['nullable', 'string', 'max:150'],
            'keep_credit' => ['sometimes', 'boolean'],
        ]);

        $result = DB::transaction(function () use ($request, $customer, $data) {
            $locked = Customer::whereKey($customer->id)->lockForUpdate()->first();
            $ref = "pay:{$data['client_id']}";
            if (LedgerTransaction::where('type', 'payment')->where('ref', $ref)->exists()) {
                return ['duplicate' => true, 'customer' => $locked];
            }

            $debt = max(0, (int) $locked->balance);
            $amount = (int) $data['amount'];
            if ($amount > $debt && ! ($data['keep_credit'] ?? false)) {
                return ['error' => $debt > 0
                    ? "Pembayaran melebihi utang (Rp {$debt}). Kurangi jumlahnya, atau simpan kelebihannya sebagai kredit toko."
                    : 'Pelanggan ini tidak punya utang. Simpan sebagai kredit toko bila memang ingin menitipkan uang.'];
            }

            $shift = null;
            if ($data['method'] === 'cash') {
                $shift = Shift::where('user_id', $request->user()->id)->whereNull('closed_at')->latest('id')->first();
                if (! $shift) {
                    return ['error' => 'Buka shift dulu: pembayaran tunai masuk ke laci shift yang sedang terbuka.'];
                }
            }

            $token = $request->user()->currentAccessToken();
            Ledger::receivePayment($locked->id, $amount, $ref, now(), $data['method'], $shift?->id, $request->user()->id, $data['note'] ?? null);
            $applied = min($amount, $debt);
            Audit::record('customer.payment', $request, $locked, $data['note'] ?? null, [
                'amount' => $amount, 'method' => $data['method'], 'applied' => $applied, 'store_credit_added' => $amount - $applied, 'device_id' => $token?->device_id,
            ]);

            return ['duplicate' => false, 'customer' => $locked->fresh(), 'applied' => $applied, 'added' => $amount - $applied];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], 422);
        }

        return response()->json(CustomerController::present($result['customer']->fresh()) + [
            'duplicate' => $result['duplicate'], 'applied' => $result['applied'] ?? null, 'store_credit_added' => $result['added'] ?? null,
        ], $result['duplicate'] ? 200 : 201);
    }

    /** Penghapusan piutang: Owner saja, dengan alasan, paling banyak sebesar utang. Tidak ada uang bergerak. */
    public function writeOff(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'client_id' => self::CLIENT_ID,
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'reason' => ['required', 'string', 'min:3', 'max:150'],
        ]);

        $result = DB::transaction(function () use ($request, $customer, $data) {
            $locked = Customer::whereKey($customer->id)->lockForUpdate()->first();
            $ref = "wo:{$data['client_id']}";
            if (LedgerTransaction::where('type', 'write_off')->where('ref', $ref)->exists()) {
                return ['duplicate' => true, 'customer' => $locked];
            }
            $debt = max(0, (int) $locked->balance);
            if ($data['amount'] > $debt) {
                return ['error' => "Utang pelanggan hanya Rp {$debt}; tidak bisa dihapuskan Rp {$data['amount']}."];
            }

            Ledger::writeOff($locked->id, $data['amount'], $ref, now(), $request->user()->id, $data['reason']);
            Audit::record('customer.write_off', $request, $locked, $data['reason'], ['amount' => $data['amount'], 'balance_before' => $debt]);

            return ['duplicate' => false, 'customer' => $locked->fresh()];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], 422);
        }

        return response()->json(CustomerController::present($result['customer']->fresh()) + ['duplicate' => $result['duplicate']], $result['duplicate'] ? 200 : 201);
    }

    /** Kembalikan kredit toko secara tunai: uang keluar dari laci shift penerima. Owner/Manager. */
    public function refundCredit(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'client_id' => self::CLIENT_ID,
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'note' => ['nullable', 'string', 'max:150'],
        ]);

        $shift = Shift::where('user_id', $request->user()->id)->whereNull('closed_at')->latest('id')->first();
        if (! $shift) {
            return response()->json(['message' => 'Buka shift dulu: uang yang dikembalikan keluar dari laci shift yang sedang terbuka.'], 422);
        }

        try {
            $posted = Ledger::refundCredit($customer->id, $data['amount'], "cr:{$data['client_id']}", now(), $shift->id, $request->user()->id, $data['note'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        if ($posted) {
            Audit::record('customer.credit_refund', $request, $customer, $data['note'] ?? null, ['amount' => $data['amount'], 'shift_id' => $shift->id]);
        }

        return response()->json(CustomerController::present($customer->fresh()) + ['duplicate' => ! $posted], $posted ? 201 : 200);
    }
}
