<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Faktur penerimaan barang: hanya bisa ditambah. */
#[Fillable(['client_id', 'supplier_id', 'invoice_no', 'invoice_date', 'total', 'received_at', 'user_id', 'device_id'])]
class PurchaseInvoice extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['invoice_date' => 'date:Y-m-d', 'received_at' => 'datetime', 'total' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Faktur penerimaan tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Faktur penerimaan tidak boleh dihapus.'));
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseLine::class);
    }
}
