<?php

namespace App\Http\Middleware;

use App\Models\Device;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureDeviceActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        $device = $token?->device_id ? Device::find($token->device_id) : null;

        if (! $device || $device->isRevoked() || ! $request->user()->is_active) {
            $token?->delete();

            return response()->json(['message' => 'Perangkat atau akun tidak lagi diizinkan.'], 401);
        }

        $device->forceFill(['last_seen_at' => now()])->saveQuietly();

        return $next($request);
    }
}
