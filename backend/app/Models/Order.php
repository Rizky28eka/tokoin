<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'client_id', 'status', 'customer_name', 'customer_phone', 'note', 'total', 'fulfillment', 'pickup_date', 'pickup_slot', 'delivery_zone_id', 'delivery_zone_name', 'delivery_fee', 'address', 'sale_id', 'consented_at', 'expires_at', 'confirmed_at', 'confirmed_by', 'ready_at', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'expired_at'])]
class Order extends Model
{
    protected function casts(): array
    {
        return [
            'total' => 'integer', 'delivery_fee' => 'integer', 'pickup_date' => 'date:Y-m-d', 'consented_at' => 'datetime', 'expires_at' => 'datetime', 'confirmed_at' => 'datetime', 'ready_at' => 'datetime',
            'cancelled_at' => 'datetime', 'expired_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class);
    }
}
