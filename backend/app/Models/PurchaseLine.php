<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

#[Fillable(['purchase_invoice_id', 'item_id', 'unit_id', 'qty', 'base_qty', 'line_total', 'cost_before', 'cost_after', 'alerts', 'suggested_price', 'batch_id'])]
class PurchaseLine extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'qty' => 'integer', 'base_qty' => 'integer', 'line_total' => 'integer', 'cost_before' => 'integer', 'cost_after' => 'integer',
            'alerts' => 'array', 'suggested_price' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Baris penerimaan tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Baris penerimaan tidak boleh dihapus.'));
    }
}
