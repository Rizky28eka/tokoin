<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Customer;
use App\Support\Audit;
use App\Support\CreditPolicy;
use App\Support\Ledger;
use App\Support\Time;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    /** `updated_since` untuk sinkron bertahap ke perangkat (saldo yang berubah menaikkan updated_at). */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['updated_since' => ['sometimes', 'date']]);

        $rows = Customer::query()
            ->when($data['updated_since'] ?? null, fn ($q, $v) => $q->where('updated_at', '>', Time::utc($v)))
            ->orderBy('name')->get();

        return response()->json(['server_time' => now()->toIso8601String(), 'data' => $rows->map(fn (Customer $c) => self::present($c))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'regex:/^62\d{8,13}$/', 'unique:customers,phone'],
            'notes' => ['nullable', 'string', 'max:200'],
        ]);

        $c = Customer::create($data);
        Audit::record('customer.created', $request, $c);

        return response()->json(self::present($c->fresh()), 201);
    }

    public function update(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'regex:/^62\d{8,13}$/', 'unique:customers,phone,'.$customer->id],
            'notes' => ['sometimes', 'nullable', 'string', 'max:200'],
            'is_active' => ['sometimes', 'boolean'],
            'credit_limit' => ['sometimes', 'integer', 'between:0,1000000000000'],
            'due_days' => ['sometimes', 'nullable', 'integer', 'between:1,365'],
        ]);

        // batas dan jatuh tempo menentukan seberapa banyak uang toko yang beredar: hanya Owner
        $terms = array_intersect_key($data, array_flip(['credit_limit', 'due_days']));
        if ($terms && ! $request->user()->hasRole(Role::Owner)) {
            return response()->json(['message' => 'Hanya Owner yang boleh mengubah batas kasbon dan jatuh tempo.'], 403);
        }
        $before = $customer->only(['credit_limit', 'due_days']);

        if (($data['is_active'] ?? true) === false && (int) $customer->balance !== 0) {
            return response()->json(['message' => 'Pelanggan yang masih punya saldo tidak bisa dinonaktifkan.'], 422);
        }

        $customer->fill($data)->save();
        Audit::record('customer.updated', $request, $customer, meta: ['keys' => array_keys($data)]);
        if ($terms && $before !== $customer->only(['credit_limit', 'due_days'])) {
            Audit::record('customer.credit_terms_changed', $request, $customer, meta: ['before' => $before, 'after' => $customer->only(['credit_limit', 'due_days'])]);
        }

        return response()->json(self::present($customer->fresh()));
    }

    /** Saldo awal dari catatan lama (kertas/buku): hanya Owner, hanya sekali per pelanggan. */
    public function openingBalance(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'note' => ['nullable', 'string', 'max:150'],
        ]);

        $posted = DB::transaction(fn () => Ledger::opening($customer->id, $data['amount'], "open:{$customer->id}", now(), $request->user()->id, $data['note'] ?? null, CreditPolicy::dueDate($customer, now())));
        if (! $posted) {
            return response()->json(['message' => 'Saldo awal pelanggan ini sudah pernah dicatat.'], 422);
        }
        Audit::record('customer.opening_balance', $request, $customer, $data['note'] ?? null, ['amount' => $data['amount']]);

        return response()->json(self::present($customer->fresh()), 201);
    }

    public function ledger(Customer $customer): JsonResponse
    {
        return response()->json(['customer_id' => $customer->id, 'name' => $customer->name] + Ledger::statement($customer->id));
    }

    /** @return array<string, mixed> */
    public static function present(Customer $c): array
    {
        $overdue = Ledger::overdue($c->id, now());

        return [
            'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'notes' => $c->notes, 'is_active' => $c->is_active,
            'balance' => (int) $c->balance, 'credit_limit' => (int) $c->credit_limit, 'due_days' => $c->due_days,
            // sisa kasbon yang masih boleh diambil tanpa persetujuan, utang lewat jatuh tempo, dan apakah kasbon baru butuh persetujuan karena menunggak
            'store_credit' => max(0, -(int) $c->balance),
            'available' => max(0, (int) $c->credit_limit - (int) $c->balance), 'overdue' => $overdue, 'blocked' => $overdue > 0,
            // jatuh tempo terdekat: waktu berjalan tanpa mengubah baris pelanggan, jadi perangkat menilai menunggak dengan jamnya sendiri
            'oldest_due' => Ledger::oldestDue($c->id),
        ];
    }
}
