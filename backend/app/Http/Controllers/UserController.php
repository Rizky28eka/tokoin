<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(User::orderBy('id')->get(['id', 'name', 'username', 'role', 'is_active', 'locked_until']));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'username' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9._-]+$/', 'unique:users,username'],
            'pin' => ['required', 'string', 'regex:/^\d{4,8}$/'],
            'role' => ['required', Rule::in(Role::values())],
        ]);

        $user = User::create($data);
        Audit::record('user.created', $request, $user, meta: ['role' => $user->role->value]);

        return response()->json($user->only(['id', 'name', 'username', 'role', 'is_active']), 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'role' => ['sometimes', Rule::in(Role::values())],
            'is_active' => ['sometimes', 'boolean'],
            'pin' => ['sometimes', 'string', 'regex:/^\d{4,8}$/'],
            'reason' => ['required_with:role,is_active,pin', 'string', 'max:200'],
        ]);

        $isOwner = $user->role === Role::Owner;
        $demotesOwner = $isOwner && (
            (isset($data['role']) && $data['role'] !== Role::Owner->value)
            || (isset($data['is_active']) && ! $data['is_active'])
        );

        if ($demotesOwner) {
            return response()->json(['message' => 'Akun Owner tidak boleh diturunkan atau dinonaktifkan.'], 422);
        }

        $reason = $data['reason'] ?? null;
        unset($data['reason']);

        $changed = array_keys($data);
        $user->fill($data)->save();

        if (isset($data['is_active']) && ! $data['is_active']) {
            $user->tokens()->delete();
        }
        if (isset($data['pin'])) {
            $user->forceFill(['failed_pin_attempts' => 0, 'locked_until' => null])->save();
            $user->tokens()->delete();
        }

        Audit::record('user.updated', $request, $user, $reason, ['fields' => $changed]);

        return response()->json($user->only(['id', 'name', 'username', 'role', 'is_active']));
    }
}
