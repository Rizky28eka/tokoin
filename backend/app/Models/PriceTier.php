<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['item_id', 'unit_id', 'customer_group_id', 'min_qty', 'price'])]
class PriceTier extends Model
{
    public $timestamps = false;

    protected $table = 'price_tiers';
}
