<?php

namespace App\Support;

use App\Models\Order;

/** Pesan WhatsApp yang disusun server dari pesanan yang sudah tercatat (bukan dari kiriman klien). */
class OrderMessage
{
    public static function rupiah(int $n): string
    {
        return 'Rp '.number_format($n, 0, ',', '.');
    }

    /** Pesan pelanggan ke toko. */
    public static function toShop(Order $order, string $shopName): string
    {
        $lines = $order->lines->map(fn ($l) => "- {$l->qty} x {$l->name} ({$l->unit_name}) @ ".self::rupiah($l->unit_price).' = '.self::rupiah($l->line_total))->implode("\n");
        $note = $order->note !== null && $order->note !== '' ? "\nCatatan: {$order->note}" : '';

        $how = self::fulfilment($order);

        return "Halo {$shopName}, saya {$order->customer_name}.\nPesanan {$order->code}:\n{$lines}\n{$how}Total: ".self::rupiah($order->total)."{$note}\nMohon konfirmasi ketersediaannya. Terima kasih.";
    }

    /** Baris cara pengambilan untuk pesan (diakhiri baris baru), kosong bila pesanan tanpa jam ambil. */
    public static function fulfilment(Order $order): string
    {
        if ($order->fulfillment === 'delivery') {
            return "Diantar ke {$order->delivery_zone_name}: {$order->address}\nOngkos antar: ".self::rupiah((int) $order->delivery_fee)."\n";
        }

        return $order->pickup_slot ? "Diambil {$order->pickup_date?->format('Y-m-d')} pukul ".str_replace('-', ' sampai ', $order->pickup_slot)."\n" : '';
    }

    /** Pesan Owner ke pelanggan, menurut status pesanan (dibuka dan dikirim manual oleh Owner). */
    public static function toCustomer(Order $order, string $shopName): string
    {
        $ref = "pesanan {$order->code} (".self::rupiah($order->total).')';

        return match ($order->status) {
            'confirmed' => "Halo {$order->customer_name}, ini {$shopName}. {$ref} sudah dikonfirmasi dan barangnya kami siapkan. Kami kabari lagi bila sudah siap diambil.",
            'ready' => "Halo {$order->customer_name}, ini {$shopName}. {$ref} ".($order->fulfillment === 'delivery' ? 'siap diantar dan segera kami antar' : 'siap diambil').'. Terima kasih.',
            'cancelled' => "Halo {$order->customer_name}, ini {$shopName}. Mohon maaf, {$ref} dibatalkan".($order->cancel_reason ? ": {$order->cancel_reason}." : '.'),
            'expired' => "Halo {$order->customer_name}, ini {$shopName}. {$ref} sudah kedaluwarsa. Silakan pesan lagi bila masih diperlukan.",
            default => "Halo {$order->customer_name}, ini {$shopName}. Terkait {$ref}.",
        };
    }

    public static function link(string $phone, string $text): string
    {
        return 'https://wa.me/'.$phone.'?text='.rawurlencode($text);
    }
}
