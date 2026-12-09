<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['item_id', 'unit_id', 'factor', 'price'])]
class UnitConversion extends Model
{
    public $timestamps = false;

    protected $table = 'unit_conversions';

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
