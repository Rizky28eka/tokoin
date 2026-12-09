<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

#[Fillable(['batch_id', 'quantity', 'type', 'ref', 'origin_ref', 'occurred_at'])]
class BatchAllocation extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'quantity' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Alokasi batch tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Alokasi batch tidak boleh dihapus.'));
    }
}
