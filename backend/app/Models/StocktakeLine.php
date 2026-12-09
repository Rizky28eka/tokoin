<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['stocktake_id', 'item_id', 'counted_qty', 'expected_qty', 'counted_at', 'reason'])]
class StocktakeLine extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['counted_qty' => 'integer', 'expected_qty' => 'integer', 'counted_at' => 'datetime'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function variance(): int
    {
        return $this->counted_qty - $this->expected_qty;
    }
}
