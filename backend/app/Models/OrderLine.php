<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

#[Fillable(['order_id', 'item_id', 'name', 'unit_name', 'qty', 'base_qty', 'unit_price', 'line_total'])]
class OrderLine extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['qty' => 'integer', 'base_qty' => 'integer', 'unit_price' => 'integer', 'line_total' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Baris pesanan tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Baris pesanan tidak boleh dihapus.'));
    }
}
