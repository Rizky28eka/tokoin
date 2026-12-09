<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable([
    'item_id', 'status', 'open_item_id', 'lowest_qty', 'cause_type', 'cause_ref', 'cause_occurred_at', 'opened_at',
    'resolved_at', 'resolved_type', 'resolved_ref', 'reviewed_by', 'reviewed_at', 'review_note',
])]
class StockFlag extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'lowest_qty' => 'integer', 'cause_occurred_at' => 'datetime', 'opened_at' => 'datetime',
            'resolved_at' => 'datetime', 'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Tanda stok negatif tidak boleh dihapus.'));
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
