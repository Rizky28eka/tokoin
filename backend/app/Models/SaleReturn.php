<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['client_id', 'return_no', 'sale_id', 'shift_id', 'user_id', 'device_id', 'returned_at', 'total'])]
class SaleReturn extends Model
{
    protected $table = 'returns';

    protected function casts(): array
    {
        return ['returned_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ReturnLine::class, 'return_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(ReturnRefund::class, 'return_id');
    }
}
