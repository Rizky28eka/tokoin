<?php

namespace App\Models;

use App\Enums\Role;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'username', 'pin', 'role', 'is_active', 'failed_pin_attempts', 'locked_until'])]
#[Hidden(['pin'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory;

    public const MAX_PIN_ATTEMPTS = 5;

    public const LOCK_MINUTES = 15;

    protected function casts(): array
    {
        return [
            'pin' => 'hashed',
            'role' => Role::class,
            'is_active' => 'boolean',
            'locked_until' => 'datetime',
        ];
    }

    public function getAuthPasswordName(): string
    {
        return 'pin';
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function hasRole(Role ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }
}
