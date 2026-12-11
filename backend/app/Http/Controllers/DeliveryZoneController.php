<?php

namespace App\Http\Controllers;

use App\Models\DeliveryZone;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Zona antar dan ongkosnya. Hanya Owner; pelanggan membacanya lewat katalog publik (hanya yang aktif). Tidak ada hapus: nonaktifkan. */
class DeliveryZoneController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['zones' => DeliveryZone::orderBy('name')->get(['id', 'name', 'fee', 'is_active'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $zone = DeliveryZone::create($request->validate([
            'name' => ['required', 'string', 'max:60', 'unique:delivery_zones,name'],
            'fee' => ['required', 'integer', 'between:0,10000000'],
            'is_active' => ['sometimes', 'boolean'],
        ]));
        Audit::record('delivery_zone.created', $request, $zone, $zone->name);

        return response()->json($zone->only(['id', 'name', 'fee', 'is_active']) + ['is_active' => $zone->is_active ?? true], 201);
    }

    public function update(Request $request, DeliveryZone $zone): JsonResponse
    {
        $zone->update($request->validate([
            'name' => ['sometimes', 'string', 'max:60', Rule::unique('delivery_zones', 'name')->ignore($zone->id)],
            'fee' => ['sometimes', 'integer', 'between:0,10000000'],
            'is_active' => ['sometimes', 'boolean'],
        ]));
        Audit::record('delivery_zone.updated', $request, $zone, $zone->name);

        return response()->json($zone->only(['id', 'name', 'fee', 'is_active']));
    }
}
