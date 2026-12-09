<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** `balance` sengaja tidak bisa diisi massal: hanya App\Support\Ledger yang mengubahnya. */
#[Fillable(['name', 'phone', 'notes', 'is_active', 'credit_limit', 'due_days'])]
class Customer extends Model
{
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'balance' => 'integer', 'credit_limit' => 'integer', 'due_days' => 'integer', 'last_reminded_at' => 'datetime'];
    }
}
