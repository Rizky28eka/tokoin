<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'type', 'item_id', 'unit_id', 'stackable', 'is_active', 'starts_on', 'ends_on', 'days', 'time_from', 'time_to',
    'buy_qty', 'free_qty', 'bundle_qty', 'bundle_price', 'price', 'min_amount', 'discount_type', 'discount_value', 'max_discount'])]
class Promo extends Model
{
    public const TYPES = ['buy_x_get_y', 'bundle', 'time_price', 'min_spend'];

    protected function casts(): array
    {
        return ['stackable' => 'boolean', 'is_active' => 'boolean', 'days' => 'array',
            'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    /** Bentuk datar camelCase yang dipakai mesin promo (sama dengan klien). @return array<string, mixed> */
    public function toEngine(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'type' => $this->type,
            'itemId' => $this->item_id, 'unitId' => $this->unit_id, 'stackable' => $this->stackable,
            'startsOn' => $this->starts_on?->format('Y-m-d'), 'endsOn' => $this->ends_on?->format('Y-m-d'),
            'days' => array_map('intval', $this->days ?? []), 'timeFrom' => $this->time_from, 'timeTo' => $this->time_to,
            'buyQty' => $this->buy_qty, 'freeQty' => $this->free_qty, 'bundleQty' => $this->bundle_qty,
            'bundlePrice' => $this->bundle_price, 'price' => $this->price, 'minAmount' => $this->min_amount,
            'discountType' => $this->discount_type, 'discountValue' => $this->discount_value, 'maxDiscount' => $this->max_discount,
        ];
    }
}
