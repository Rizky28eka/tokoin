<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'phone', 'lead_time_days', 'is_active'])]
class Supplier extends Model
{
    protected function casts(): array
    {
        return ['lead_time_days' => 'integer', 'is_active' => 'boolean'];
    }
}
