<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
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

        $user->forceFill(['failed_pin_attempts' => 0, 'locked_until' => null])->save();

        return response()->json([
            'token' => $user->createToken('api')->plainTextToken,
            'user' => $this->present($user),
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

        $attempts = $user->failed_pin_attempts + 1;
        $user->forceFill(['failed_pin_attempts' => $attempts]);

        if ($attempts >= User::MAX_PIN_ATTEMPTS) {
            $user->locked_until = now()->addMinutes(User::LOCK_MINUTES);
        }

        $user->save();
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
