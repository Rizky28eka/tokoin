<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['client_id', 'close_client_id', 'user_id', 'device_id', 'opened_at', 'opening_float', 'closed_at',
    'counted_cash', 'claimed_sales', 'claimed_movements', 'claimed_returns', 'claimed_voids', 'flags'])]
class Shift extends Model
{
    protected function casts(): array
    {
        return ['opened_at' => 'datetime', 'closed_at' => 'datetime', 'flags' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    /** Uang tunai yang masuk laci dari penjualan: jumlah tunai yang DIHITUNG (kembalian sudah keluar). */
    public function cashSales(): int
    {
        return (int) SalePayment::whereIn('sale_id', $this->sales()->where('status', 'completed')->select('id'))->where('method', 'cash')->sum('amount');
    }

    public function cashIn(): int
    {
        return (int) $this->movements()->where('type', 'in')->sum('amount');
    }

    public function cashOut(): int
    {
        return (int) $this->movements()->where('type', 'out')->sum('amount');
    }

    /** Uang tunai yang dikembalikan lewat retur yang DIPROSES di shift ini. */
    public function cashRefunds(): int
    {
        return (int) ReturnRefund::whereIn('return_id', SaleReturn::where('shift_id', $this->id)->select('id'))
            ->where('method', 'cash')->sum('amount');
    }

    /** Dihitung ulang dari data yang sudah diterima, sehingga selalu konsisten walau data tiba terlambat. */
    public function expectedCash(): int
    {
        return $this->opening_float + $this->cashSales() + $this->cashIn() - $this->cashOut() - $this->cashRefunds();
    }

    public function variance(): ?int
    {
        return $this->isClosed() ? $this->counted_cash - $this->expectedCash() : null;
    }

    /** Sudah tutup dan semua penjualan serta kas yang diklaim perangkat sudah tiba. */
    public function reconciled(): bool
    {
        return $this->isClosed()
            && $this->sales()->count() === $this->claimed_sales
            && $this->movements()->count() === $this->claimed_movements
            && SaleReturn::where('shift_id', $this->id)->count() === $this->claimed_returns
            && SaleVoid::where('shift_id', $this->id)->count() === $this->claimed_voids;
    }
}
