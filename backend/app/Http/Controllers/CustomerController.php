<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Support\Audit;
use App\Support\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Customer::orderBy('name')->get()->map(fn (Customer $c) => $this->present($c))]);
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

        return response()->json($this->present($c->fresh()), 201);
    }

    public function update(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'regex:/^62\d{8,13}$/', 'unique:customers,phone,'.$customer->id],
            'notes' => ['sometimes', 'nullable', 'string', 'max:200'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (($data['is_active'] ?? true) === false && (int) $customer->balance !== 0) {
            return response()->json(['message' => 'Pelanggan yang masih punya saldo tidak bisa dinonaktifkan.'], 422);
        }

        $customer->fill($data)->save();
        Audit::record('customer.updated', $request, $customer, meta: ['keys' => array_keys($data)]);

        return response()->json($this->present($customer->fresh()));
    }

    /** Saldo awal dari catatan lama (kertas/buku): hanya Owner, hanya sekali per pelanggan. */
    public function openingBalance(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'note' => ['nullable', 'string', 'max:150'],
        ]);

        $posted = DB::transaction(fn () => Ledger::opening($customer->id, $data['amount'], "open:{$customer->id}", now(), $request->user()->id, $data['note'] ?? null));
        if (! $posted) {
            return response()->json(['message' => 'Saldo awal pelanggan ini sudah pernah dicatat.'], 422);
        }
        Audit::record('customer.opening_balance', $request, $customer, $data['note'] ?? null, ['amount' => $data['amount']]);

        return response()->json($this->present($customer->fresh()), 201);
    }

    public function ledger(Customer $customer): JsonResponse
    {
        return response()->json(['customer_id' => $customer->id, 'name' => $customer->name] + Ledger::statement($customer->id));
    }

    /** @return array<string, mixed> */
    private function present(Customer $c): array
    {
        return ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'notes' => $c->notes, 'is_active' => $c->is_active, 'balance' => (int) $c->balance];
    }
}
