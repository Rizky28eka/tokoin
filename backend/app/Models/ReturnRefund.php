<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['return_id', 'method', 'amount'])]
class ReturnRefund extends Model
{
    public $timestamps = false;
}
