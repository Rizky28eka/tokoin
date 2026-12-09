<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Buku besar stok: hanya bisa ditambah. Koreksi dilakukan dengan mutasi baru, bukan dengan mengubah yang lama. */
#[Fillable(['item_id', 'quantity', 'type', 'ref', 'reason', 'occurred_at', 'user_id', 'device_id'])]
class StockMovement extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'quantity' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Mutasi stok tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Mutasi stok tidak boleh dihapus.'));
    }
}
