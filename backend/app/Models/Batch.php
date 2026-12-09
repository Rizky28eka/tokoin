<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['item_id', 'batch_no', 'expiry_date'])]
class Batch extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['expiry_date' => 'date:Y-m-d'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
