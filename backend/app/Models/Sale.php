<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['client_id', 'receipt_no', 'device_id', 'shift_id', 'user_id', 'customer_group_id', 'customer_id', 'sold_at', 'received_at',
    'subtotal', 'line_discounts', 'cart_discount', 'promo_discount', 'delivery_fee', 'order_id', 'rounding', 'total', 'status', 'flags'])]
class Sale extends Model
{
    protected function casts(): array
    {
        return ['sold_at' => 'datetime', 'received_at' => 'datetime', 'flags' => 'array'];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class);
    }

    public function promos(): HasMany
    {
        return $this->hasMany(SalePromo::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SaleLine::class);
    }
}
