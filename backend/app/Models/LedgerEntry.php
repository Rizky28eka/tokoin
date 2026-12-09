<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

#[Fillable(['ledger_transaction_id', 'account', 'customer_id', 'supplier_id', 'debit', 'credit'])]
class LedgerEntry extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['debit' => 'integer', 'credit' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Entri buku besar tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Entri buku besar tidak boleh dihapus.'));
    }
}
