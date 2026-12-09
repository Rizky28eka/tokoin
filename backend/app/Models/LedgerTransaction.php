<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

#[Fillable(['type', 'ref', 'occurred_at', 'due_date', 'user_id', 'shift_id', 'method', 'note'])]
class LedgerTransaction extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'due_date' => 'date:Y-m-d'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Transaksi buku besar tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Transaksi buku besar tidak boleh dihapus.'));
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
