<?php

namespace App\Http\Controllers;

use App\Models\DeliveryZone;
use App\Models\Item;
use App\Models\Order;
use App\Models\Setting;
use App\Support\Audit;
use App\Support\BatchLedger;
use App\Support\OrderMessage;
use App\Support\Orders;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pesanan dari pelanggan lewat katalog publik. Permukaan TULIS yang terbuka ke internet, jadi: mati bawaan (`orders_enabled`), dibatasi
 * laju per IP (rute) dan per nomor telepon, honeypot, persetujuan data pribadi, dan kotak masuk berhenti menerima bila terlalu banyak yang
 * menunggu. Klien hanya mengirim barang, satuan, dan jumlah: harga SELALU dihitung ulang di sini.
 */
class PublicOrderController extends Controller
{
    private const MAX_LINES = 30;

    private const MAX_QTY = 999;

    private const PER_PHONE_PER_HOUR = 3;

    public function store(Request $request): JsonResponse
    {
        $settings = Setting::current();
        if (! ($settings['catalogue_enabled'] ?? false) || ! ($settings['orders_enabled'] ?? false)) {
            return response()->json(['message' => 'Pemesanan tidak tersedia.'], 404);
        }

        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:48', 'regex:/^[A-Za-z0-9._-]+$/'],
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'phone' => ['required', 'string', 'max:30'],
            'note' => ['nullable', 'string', 'max:200'],
            'consent' => ['accepted'],
            'website' => ['nullable', 'string', 'max:0'], // honeypot: manusia tidak melihatnya, robot mengisinya
            'fulfillment' => ['sometimes', 'in:pickup,delivery'],
            'pickup_date' => ['nullable', 'date_format:Y-m-d'],
            'pickup_slot' => ['nullable', 'string', 'max:11'],
            'zone_id' => ['nullable', 'integer'],
            'address' => ['nullable', 'string', 'max:200'],
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*.public_id' => ['required', 'string', 'max:16'],
            'lines.*.unit' => ['required', 'string', 'max:40'],
            'lines.*.qty' => ['required', 'integer', 'between:1,'.self::MAX_QTY],
        ]);

        if ($existing = Order::with('lines')->where('client_id', $data['client_id'])->first()) {
            return response()->json($this->present($existing, $settings, true));
        }

        $phone = $this->normalizePhone($data['phone']);
        if ($phone === null) {
            return response()->json(['message' => 'Nomor telepon tidak valid. Gunakan nomor Indonesia, mis. 0812xxxxxxx.', 'errors' => ['phone' => ['Nomor telepon tidak valid.']]], 422);
        }
        if (Order::where('customer_phone', $phone)->where('created_at', '>=', now()->subHour())->count() >= self::PER_PHONE_PER_HOUR) {
            return response()->json(['message' => 'Terlalu banyak pesanan dari nomor ini. Coba lagi nanti.'], 429, ['Retry-After' => 3600]);
        }
        if (Order::where('status', 'new')->count() >= (int) config('catalogue.max_open_orders', 100)) {
            return response()->json(['message' => 'Toko sedang tidak menerima pesanan baru. Silakan hubungi toko langsung.'], 503);
        }

        [$lines, $errors] = $this->resolve($data['lines']);
        if ($errors) {
            return response()->json(['message' => $errors[0], 'errors' => ['lines' => $errors]], 422);
        }

        [$fulfil, $problem] = $this->fulfilment($data, $settings);
        if ($problem) {
            return response()->json(['message' => $problem, 'errors' => ['fulfillment' => [$problem]]], 422);
        }

        try {
            $order = DB::transaction(function () use ($data, $phone, $lines, $fulfil) {
                $order = Order::create([
                    'code' => $this->newCode(), 'client_id' => $data['client_id'], 'status' => 'new',
                    'customer_name' => $this->clean($data['name']), 'customer_phone' => $phone,
                    'note' => ($note = $this->clean($data['note'] ?? '')) !== '' ? $note : null,
                    'total' => array_sum(array_column($lines, 'line_total')) + $fulfil['delivery_fee'], 'consented_at' => now(),
                    'expires_at' => now()->addHours(Orders::newTtlHours()),
                ] + $fulfil);
                $order->lines()->createMany($lines);

                return $order;
            });
        } catch (UniqueConstraintViolationException) {
            $existing = Order::with('lines')->where('client_id', $data['client_id'])->first();
            if ($existing) {
                return response()->json($this->present($existing, $settings, true));
            }

            return response()->json(['message' => 'Pesanan bentrok; coba kirim lagi.'], 409);
        }

        // data pribadi pelanggan tidak ikut ke log audit
        Audit::record('order.created', $request, $order, meta: ['code' => $order->code, 'total' => $order->total, 'lines' => count($lines)]);

        return response()->json($this->present($order->load('lines'), $settings, false), 201);
    }

    /**
     * @param  list<array<string, mixed>>  $raw
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function resolve(array $raw): array
    {
        // baris yang sama (barang + satuan) digabung
        $merged = [];
        foreach ($raw as $l) {
            $key = $l['public_id']."\0".mb_strtolower(trim($l['unit']));
            $merged[$key] = ['public_id' => $l['public_id'], 'unit' => trim($l['unit']), 'qty' => ($merged[$key]['qty'] ?? 0) + (int) $l['qty']];
        }

        $items = Item::with('conversions.unit', 'baseUnit')->whereIn('public_id', array_column($merged, 'public_id'))
            ->where('is_public', true)->where('is_active', true)->get()->keyBy('public_id');
        $batches = BatchLedger::summary($items->where('tracks_expiry', true)->pluck('id')->all());
        $reserved = Orders::reserved($items->pluck('id')->all());
        $today = now(config('app.timezone'))->toDateString();

        $lines = [];
        $errors = [];
        foreach ($merged as $m) {
            $item = $items->get($m['public_id']);
            if (! $item) {
                $errors[] = 'Ada barang yang tidak ditemukan di katalog.';

                continue;
            }
            if (! PublicCatalogueController::available($item, $batches[$item->id] ?? [], $today, $reserved[$item->id] ?? 0)) {
                $errors[] = "{$item->name}: sedang habis.";

                continue;
            }
            if ($m['qty'] > self::MAX_QTY) {
                $errors[] = "{$item->name}: jumlah terlalu banyak.";

                continue;
            }

            if (mb_strtolower($item->baseUnit->name) === mb_strtolower($m['unit'])) {
                [$unitName, $factor, $price] = [$item->baseUnit->name, 1, (int) $item->price];
            } else {
                $c = $item->conversions->first(fn ($c) => $c->unit && mb_strtolower($c->unit->name) === mb_strtolower($m['unit']));
                if (! $c) {
                    $errors[] = "{$item->name}: satuan {$m['unit']} tidak tersedia.";

                    continue;
                }
                [$unitName, $factor, $price] = [$c->unit->name, (int) $c->factor, (int) ($c->price ?? $c->factor * $item->price)];
            }

            $lines[] = [
                'item_id' => $item->id, 'name' => $item->name, 'unit_name' => $unitName, 'qty' => $m['qty'],
                'base_qty' => $m['qty'] * $factor, 'unit_price' => $price, 'line_total' => $m['qty'] * $price,
            ];
        }

        return [$lines, $errors];
    }

    /**
     * Cara pengambilan, divalidasi terhadap pengaturan TOKO (bukan kiriman klien): jam ambil harus salah satu jendela yang dibuka toko dan belum lewat,
     * zona antar harus aktif, dan ongkos diambil dari zona itu.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $settings
     * @return array{0: array<string, mixed>, 1: ?string} atribut pesanan dan pesan galat
     */
    private function fulfilment(array $data, array $settings): array
    {
        $mode = $data['fulfillment'] ?? 'pickup';
        $base = ['fulfillment' => $mode, 'pickup_date' => null, 'pickup_slot' => null, 'delivery_zone_id' => null, 'delivery_zone_name' => null, 'delivery_fee' => 0, 'address' => null];

        if ($mode === 'delivery') {
            $zone = ! empty($data['zone_id']) ? DeliveryZone::where('is_active', true)->find($data['zone_id']) : null;
            if (! $zone) {
                return [$base, DeliveryZone::where('is_active', true)->exists() ? 'Pilih zona antar yang tersedia.' : 'Pengantaran tidak tersedia. Silakan ambil di toko.'];
            }
            $address = $this->clean($data['address'] ?? '');
            if (mb_strlen($address) < 5) {
                return [$base, 'Alamat antar belum lengkap.'];
            }

            return [['delivery_zone_id' => $zone->id, 'delivery_zone_name' => $zone->name, 'delivery_fee' => (int) $zone->fee, 'address' => $address] + $base, null];
        }

        $slots = array_values($settings['pickup_slots'] ?? []);
        if ($slots === []) {
            return [$base, null]; // toko tidak memakai jam ambil
        }
        $slot = $data['pickup_slot'] ?? null;
        $date = $data['pickup_date'] ?? null;
        if (! $slot || ! in_array($slot, $slots, true) || ! $date) {
            return [$base, 'Pilih tanggal dan jam ambil.'];
        }
        $tz = $settings['timezone'] ?? 'Asia/Jakarta';
        $today = now($tz)->startOfDay();
        $day = Carbon::createFromFormat('Y-m-d', $date, $tz)->startOfDay();
        if ($day->lt($today) || $day->gt($today->copy()->addDays(7))) {
            return [$base, 'Tanggal ambil harus hari ini sampai 7 hari ke depan.'];
        }
        [$from, $to] = explode('-', $slot);
        if ($day->equalTo($today) && now($tz)->format('H:i') >= $to) {
            return [$base, 'Jam ambil itu sudah lewat. Pilih jam lain atau besok.'];
        }

        return [['pickup_date' => $date, 'pickup_slot' => $slot] + $base, null];
    }

    /** Nomor Indonesia ke 62...; null bila tidak masuk akal. */
    private function normalizePhone(string $input): ?string
    {
        $digits = preg_replace('/\D/', '', $input) ?? '';
        if ($digits === '') {
            return null;
        }
        $n = str_starts_with($digits, '0') ? '62'.substr($digits, 1) : (str_starts_with($digits, '8') ? '62'.$digits : $digits);

        return preg_match('/^62\d{8,13}$/', $n) ? $n : null;
    }

    /** Buang karakter kontrol (termasuk baris baru) dan rapikan spasi. */
    private function clean(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text) ?? '') ?? '');
    }

    private function newCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $suffix = '';
            for ($i = 0; $i < 4; $i++) {
                $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = 'PSN-'.now()->format('ymd').'-'.$suffix;
        } while (Order::where('code', $code)->exists());

        return $code;
    }

    /** @param array<string, mixed> $settings */
    private function present(Order $order, array $settings, bool $duplicate): array
    {
        $number = $settings['whatsapp_number'] ?? null;

        return [
            'code' => $order->code,
            'total' => $order->total,
            'fulfillment' => $order->fulfillment, 'pickup_date' => $order->pickup_date?->format('Y-m-d'), 'pickup_slot' => $order->pickup_slot,
            'delivery_zone' => $order->delivery_zone_name, 'delivery_fee' => $order->delivery_fee, 'address' => $order->address,
            'lines' => $order->lines->map(fn ($l) => [
                'name' => $l->name, 'unit' => $l->unit_name, 'qty' => $l->qty, 'unit_price' => $l->unit_price, 'line_total' => $l->line_total,
            ])->values()->all(),
            'whatsapp_url' => $number ? OrderMessage::link((string) $number, OrderMessage::toShop($order, (string) ($settings['shop_name'] ?? 'Toko'))) : null,
            'duplicate' => $duplicate,
        ];
    }
}
