<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['client_id', 'sale_id', 'shift_id', 'user_id', 'approver_id', 'device_id', 'reason', 'voided_at'])]
class SaleVoid extends Model
{
    protected function casts(): array
    {
        return ['voided_at' => 'datetime'];
    }
}
