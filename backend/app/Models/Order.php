<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'client_id', 'status', 'customer_name', 'customer_phone', 'note', 'total', 'consented_at'])]
class Order extends Model
{
    protected function casts(): array
    {
        return ['total' => 'integer', 'consented_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class);
    }
}
