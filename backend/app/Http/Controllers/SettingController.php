<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SettingController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(Setting::current());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shop_name' => ['sometimes', 'string', 'max:100'],
            'logo_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'primary_color' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'rounding' => ['sometimes', Rule::in([0, 100, 500])],
            'discount_limit_percent' => ['sometimes', 'array:cashier,manager'],
            'discount_limit_percent.*' => ['integer', 'between:0,100'],
            'credit_default_due_days' => ['sometimes', 'integer', 'between:1,365'],
            'return_window_days' => ['sometimes', 'integer', 'between:0,365'],
            'expiry_warning_days' => ['sometimes', 'integer', 'between:1,365'],
            'supplier_default_terms_days' => ['sometimes', 'integer', 'between:0,365'],
            'reminder_template' => ['sometimes', 'nullable', 'string', 'max:500'],
            'purchase_cover_days' => ['sometimes', 'integer', 'between:0,90'],
            'cost_alert_percent' => ['sometimes', 'integer', 'between:0,1000'],
            'whatsapp_number' => ['sometimes', 'nullable', 'string', 'regex:/^62\d{8,13}$/'],
            'receipt_width' => ['sometimes', Rule::in([58, 80])],
            'receipt_header' => ['sometimes', 'nullable', 'string', 'max:200'],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:200'],
            'printer_enabled' => ['sometimes', 'boolean'],
            'catalogue_enabled' => ['sometimes', 'boolean'],
            'orders_enabled' => ['sometimes', 'boolean'],
            'order_new_ttl_hours' => ['sometimes', 'integer', 'between:1,720'],
            'order_hold_hours' => ['sometimes', 'integer', 'between:1,720'],
            'timezone' => ['sometimes', 'timezone:all'],
            'pickup_slots' => ['sometimes', 'array', 'max:12'],
            'pickup_slots.*' => ['string', 'regex:/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', 'distinct'],
            'qris_enabled' => ['sometimes', 'boolean'],
            'qris_image_url' => ['sometimes', 'nullable', 'url', 'max:255'],
        ]);

        foreach ($data as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        }

        Audit::record('settings.updated', $request, meta: ['keys' => array_keys($data)]);

        return response()->json(Setting::current());
    }
}
