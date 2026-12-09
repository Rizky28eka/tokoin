<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupplierController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Supplier::orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:suppliers,name'],
            'phone' => ['nullable', 'string', 'regex:/^62\d{8,13}$/'],
            'lead_time_days' => ['sometimes', 'integer', 'between:0,90'],
        ]);

        $supplier = Supplier::create($data);
        Audit::record('supplier.created', $request, $supplier);

        return response()->json($supplier->fresh(), 201);
    }
}
