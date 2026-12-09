<?php

namespace App\Support;

use App\Models\Order;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/**
 * Status pesanan dan reservasi stok. Reservasi TIDAK disimpan terpisah: ia dihitung dari status pesanan (dikonfirmasi atau siap) selama
 * batas waktunya belum lewat. Satu sumber kebenaran, sehingga batal dan kedaluwarsa melepas stok dengan sendirinya. Reservasi tidak mengubah
 * stok fisik; ia hanya mengurangi yang bisa DIJANJIKAN ke pelanggan berikutnya.
 */
class Orders
{
    /** Status yang masih berjalan (bisa batal atau kedaluwarsa). */
    public const OPEN = ['new', 'confirmed', 'ready'];

    /** Status yang menahan stok. */
    public const HOLDING = ['confirmed', 'ready'];

    public static function newTtlHours(): int
    {
        return (int) (Setting::current()['order_new_ttl_hours'] ?? 48);
    }

    public static function holdHours(): int
    {
        return (int) (Setting::current()['order_hold_hours'] ?? 24);
    }

    /**
     * Jumlah satuan dasar yang sedang ditahan pesanan per barang (hanya pesanan yang masih berlaku).
     *
     * @param  list<int>  $itemIds
     * @return array<int, int>
     */
    public static function reserved(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return DB::table('order_lines')
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->whereIn('orders.status', self::HOLDING)->where('orders.expires_at', '>', now())
            ->whereIn('order_lines.item_id', $itemIds)
            ->groupBy('order_lines.item_id')->selectRaw('order_lines.item_id AS item_id, SUM(order_lines.base_qty) AS q')
            ->pluck('q', 'item_id')->map(fn ($q) => (int) $q)->all();
    }

    /** Pesanan yang sudah lewat batas waktunya menjadi `expired` (dan stoknya otomatis lepas). @return int jumlah yang diubah */
    public static function expireDue(): int
    {
        $ids = Order::whereIn('status', self::OPEN)->where('expires_at', '<=', now())->pluck('id');
        $n = 0;
        foreach ($ids as $id) {
            $n += DB::transaction(fn () => self::expire($id)) ? 1 : 0;
        }

        return $n;
    }

    /** Tandai satu pesanan kedaluwarsa bila memang sudah lewat batas dan masih berjalan. */
    public static function expire(int $orderId): bool
    {
        $order = Order::whereKey($orderId)->lockForUpdate()->first();
        if (! $order || ! in_array($order->status, self::OPEN, true) || $order->expires_at === null || $order->expires_at->isFuture()) {
            return false;
        }

        $from = $order->status;
        $order->forceFill(['status' => 'expired', 'expired_at' => now()])->save();
        Audit::record('order.expired', null, $order, meta: ['code' => $order->code, 'from' => $from]);

        return true;
    }
}
