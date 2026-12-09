<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['item_id', 'unit_id', 'factor', 'price'])]
class UnitConversion extends Model
{
    public $timestamps = false;

    protected $table = 'unit_conversions';
}
