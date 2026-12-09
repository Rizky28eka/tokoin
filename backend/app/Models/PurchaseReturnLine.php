<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

#[Fillable(['purchase_return_id', 'purchase_line_id', 'qty', 'amount'])]
class PurchaseReturnLine extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['qty' => 'integer', 'amount' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Baris retur tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Baris retur tidak boleh dihapus.'));
    }
}
