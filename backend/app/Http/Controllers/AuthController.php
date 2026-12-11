<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Models\Device;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $device = Device::findActiveByKey($request->header('X-Device-Key'));

        if (! $device) {
            return response()->json(['message' => 'Perangkat belum terdaftar atau sudah dicabut.'], 403);
        }

        $user = User::where('username', $request->validated('username'))->first();

        if ($user?->isLocked()) {
            return response()->json([
                'message' => 'Akun dikunci sementara karena PIN salah berulang. Coba lagi nanti.',
            ], 423);
        }

        if (! $user || ! $user->is_active || ! Hash::check($request->validated('pin'), $user->pin)) {
            $this->registerFailure($user);

            throw ValidationException::withMessages(['username' => 'Nama pengguna atau PIN salah.']);
        }

        $user->clearPinFailures();

        $token = $user->createToken('api');
        $token->accessToken->forceFill(['device_id' => $device->id])->save();
        $device->forceFill(['last_seen_at' => now()])->save();

        return response()->json([
            'token' => $token->plainTextToken,
            'device' => ['id' => $device->id, 'code' => $device->code],
            'user' => $this->present($user),
            // Nomor struk/retur terakhir perangkat ini: pemasangan baru dengan kunci yang sama melanjutkan urutan, tidak mulai lagi dari 0001.
            'last_numbers' => array_merge(
                Sale::where('device_id', $device->id)->orderByDesc('id')->limit(100)->pluck('receipt_no')->all(),
                SaleReturn::where('device_id', $device->id)->orderByDesc('id')->limit(100)->pluck('return_no')->all(),
            ),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->present($request->user()));
    }

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    private function registerFailure(?User $user): void
    {
        if (! $user || ! $user->is_active) {
            return;
        }

        if ($user->registerPinFailure()) {
            Audit::record('auth.locked', request(), $user, meta: ['attempts' => $user->failed_pin_attempts], userId: $user->id);
        }
    }

    /** @return array<string, mixed> */
    private function present(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'role' => $user->role->value,
        ];
    }
}
