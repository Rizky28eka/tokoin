<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['key', 'value'])]
class Setting extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    /** Nilai bawaan; pemilik menyesuaikan lewat API, bukan lewat kode. */
    public const DEFAULTS = [
        'shop_name' => 'Toko',
        'logo_url' => null,
        'primary_color' => '#1f2937',
        'rounding' => 0,
        'discount_limit_percent' => ['cashier' => 5, 'manager' => 20],
        'credit_default_due_days' => 7,
        'return_window_days' => 7,
        'expiry_warning_days' => 30,
        'cost_alert_percent' => 10,
        'purchase_cover_days' => 7,
        'reminder_template' => null,
        'supplier_default_terms_days' => 14,
        'whatsapp_number' => null,
        'receipt_width' => 58,
        'receipt_header' => '',
        'receipt_footer' => 'Terima kasih',
        'printer_enabled' => false,
        'qris_enabled' => false,
        'qris_image_url' => null,
        'catalogue_enabled' => false,
        'orders_enabled' => false,
        'order_new_ttl_hours' => 48,
        'order_hold_hours' => 24,
        'timezone' => 'Asia/Jakarta',
        // jendela ambil harian, "HH:MM-HH:MM"; kosong = pelanggan tidak memilih jam ambil
        'pickup_slots' => [],
    ];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }

    /** @return array<string, mixed> */
    public static function current(): array
    {
        return array_merge(self::DEFAULTS, self::query()->pluck('value', 'key')->all());
    }
}
