<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** `balance` sengaja tidak bisa diisi massal: hanya App\Support\Ledger yang mengubahnya. */
#[Fillable(['name', 'phone', 'lead_time_days', 'terms_days', 'is_active'])]
class Supplier extends Model
{
    protected function casts(): array
    {
        return ['lead_time_days' => 'integer', 'terms_days' => 'integer', 'is_active' => 'boolean', 'balance' => 'integer'];
    }
}
