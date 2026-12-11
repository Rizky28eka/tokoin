<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['sale_id', 'promo_id', 'name', 'amount'])]
class SalePromo extends Model
{
    public $timestamps = false;
}
