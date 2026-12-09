<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['sale_id', 'method', 'amount', 'tendered', 'change'])]
class SalePayment extends Model
{
    public $timestamps = false;
}
