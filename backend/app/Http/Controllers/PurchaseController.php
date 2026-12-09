<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\PurchaseInvoice;
use App\Support\Audit;
use App\Support\PurchaseReceiver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PurchaseController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(PurchaseInvoice::with('supplier:id,name')->orderByDesc('id')->paginate(30));
    }

    public function show(PurchaseInvoice $purchase): JsonResponse
    {
        return response()->json($this->present($purchase->load('lines', 'supplier:id,name'), true));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:48', 'regex:/^[A-Za-z0-9._-]+$/'],
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'invoice_no' => ['required', 'string', 'max:60'],
            'invoice_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:tomorrow'],
            'invoice_total' => ['required', 'integer', 'min:0', 'max:10000000000000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_id' => ['required', 'integer', 'exists:items,id'],
            'lines.*.unit_id' => ['required', 'integer', 'exists:units,id'],
            'lines.*.qty' => ['required', 'integer', 'between:1,1000000'],
            'lines.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'lines.*.batch_no' => ['nullable', 'string', 'max:40'],
            'lines.*.line_total' => ['required', 'integer', 'between:0,10000000000000'],
        ]);

        $token = $request->user()->currentAccessToken();
        [$invoice, $duplicate] = PurchaseReceiver::receive($data, $request->user()->id, $token?->device_id);
        $invoice->load('lines');

        if (! $duplicate) {
            Audit::record('purchase.received', $request, $invoice, $invoice->invoice_no, [
                'supplier_id' => $invoice->supplier_id, 'total' => $invoice->total, 'lines' => $invoice->lines->count(),
                'alerts' => $invoice->lines->filter(fn ($l) => $l->alerts)->count(),
            ]);
        }

        $costs = $request->user()->hasRole(Role::Owner, Role::Manager);

        return response()->json($this->present($invoice, $costs) + ['duplicate' => $duplicate], $duplicate ? 200 : 201);
    }

    /** Biaya, peringatan margin, dan harga saran hanya untuk Owner/Manager; staf gudang hanya melihat apa yang ia masukkan. */
    private function present(PurchaseInvoice $invoice, bool $costs): array
    {
        return [
            'id' => $invoice->id, 'supplier_id' => $invoice->supplier_id, 'invoice_no' => $invoice->invoice_no,
            'invoice_date' => $invoice->invoice_date->toDateString(), 'total' => $invoice->total, 'received_at' => $invoice->received_at,
            'lines' => $invoice->lines->map(fn ($l) => [
                'item_id' => $l->item_id, 'unit_id' => $l->unit_id, 'qty' => $l->qty, 'base_qty' => $l->base_qty, 'line_total' => $l->line_total,
            ] + ($costs ? [
                'cost_before' => $l->cost_before, 'cost_after' => $l->cost_after, 'alerts' => $l->alerts ?? [], 'suggested_price' => $l->suggested_price,
            ] : []))->all(),
        ];
    }
}
