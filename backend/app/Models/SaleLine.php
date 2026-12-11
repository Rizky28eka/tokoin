<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['sale_id', 'item_id', 'name', 'unit_id', 'qty', 'base_qty', 'unit_price', 'list_price', 'subtotal', 'discount', 'promo_discount', 'cost_total', 'total'])]
class SaleLine extends Model
{
    public $timestamps = false;
}
