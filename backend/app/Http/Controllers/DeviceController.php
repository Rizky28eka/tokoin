<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class DeviceController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Device::orderBy('id')->get(['id', 'name', 'code', 'last_seen_at', 'revoked_at']));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'code' => ['required', 'string', 'regex:/^[A-Z0-9]{1,8}$/', 'unique:devices,code'],
        ]);

        [$device, $key] = Device::register($data['name'], $data['code']);
        Audit::record('device.registered', $request, $device);

        // Kunci hanya ditampilkan sekali; simpan di perangkat yang bersangkutan.
        return response()->json(['id' => $device->id, 'code' => $device->code, 'device_key' => $key], 201);
    }

    public function revoke(Request $request, Device $device): JsonResponse
    {
        if (! $device->isRevoked()) {
            $device->forceFill(['revoked_at' => now()])->save();
            PersonalAccessToken::where('device_id', $device->id)->delete();
            Audit::record('device.revoked', $request, $device);
        }

        return response()->json(['id' => $device->id, 'revoked_at' => $device->revoked_at]);
    }
}
