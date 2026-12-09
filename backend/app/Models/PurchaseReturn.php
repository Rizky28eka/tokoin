<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

#[Fillable(['client_id', 'purchase_invoice_id', 'user_id', 'total', 'reason', 'returned_at'])]
class PurchaseReturn extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['total' => 'integer', 'returned_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Retur ke pemasok tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Retur ke pemasok tidak boleh dihapus.'));
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseReturnLine::class);
    }
}
