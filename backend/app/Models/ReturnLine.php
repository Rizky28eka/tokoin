<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['return_id', 'sale_line_id', 'qty', 'amount', 'condition'])]
class ReturnLine extends Model
{
    public $timestamps = false;
}
