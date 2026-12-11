<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\DeliveryZone;
use App\Models\Item;
use App\Models\Setting;
use App\Support\BatchLedger;
use App\Support\Orders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Katalog publik. Tanpa login dan hanya baca. Kolom yang keluar didaftarkan SATU PER SATU di sini (daftar putih); apa pun yang tidak
 * tertulis di sini tidak mungkin ikut keluar. Tidak pernah memuat biaya, jumlah stok (hanya ya/tidak), id internal, kode barang,
 * harga bertingkat, data pelanggan, atau pengaturan selain nama toko, logo, warna, dan nomor WhatsApp.
 * Mati secara bawaan: Owner menyalakannya (`catalogue_enabled`) dan memilih barang (`is_public`).
 */
class PublicCatalogueController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $settings = Setting::current();
        if (! ($settings['catalogue_enabled'] ?? false)) {
            // jawaban yang sama untuk "dimatikan" dan "tidak ada": tidak membuka apa pun
            return response()->json(['message' => 'Katalog tidak tersedia.'], 404);
        }

        $max = (int) config('catalogue.max_per_page', 48);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:50'],
            'category' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['nullable', 'integer', 'between:1,'.$max],
        ]);

        $q = trim((string) ($data['q'] ?? ''));
        $perPage = (int) ($data['per_page'] ?? config('catalogue.per_page', 24));
        $page = (int) ($data['page'] ?? 1);
        $category = isset($data['category']) ? (int) $data['category'] : null;

        $build = fn () => $this->build($settings, $q, $category, $page, $perPage);
        $ttl = (int) config('catalogue.cache_seconds', 30);
        $payload = $ttl > 0 ? Cache::remember('catalogue:v1:'.md5(json_encode([$q, $category, $page, $perPage])), $ttl, $build) : $build();

        return response()->json($payload)->header('Cache-Control', 'public, max-age='.(int) config('catalogue.max_age', 30));
    }

    /** @param array<string, mixed> $settings */
    private function build(array $settings, string $q, ?int $category, int $page, int $perPage): array
    {
        $visible = fn () => Item::query()->where('is_public', true)->where('is_active', true);

        $query = $visible()->with(['category:id,name', 'baseUnit:id,name', 'conversions.unit:id,name'])
            ->when($q !== '', function ($qb) use ($q) {
                // % dan _ dicari apa adanya (bukan pola), dengan ! sebagai karakter lolos yang berlaku di SQLite maupun MySQL
                $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($q));
                $qb->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", ['%'.$like.'%']);
            })
            ->when($category !== null, fn ($qb) => $qb->where('category_id', $category))
            ->orderBy('name')->orderBy('id');

        $paged = $query->paginate($perPage, ['*'], 'page', $page);
        $tracked = $paged->getCollection()->where('tracks_expiry', true)->pluck('id')->all();
        $batches = BatchLedger::summary($tracked);
        $reserved = Orders::reserved($paged->getCollection()->pluck('id')->all()); // stok yang sedang ditahan pesanan dikonfirmasi
        $today = now(config('app.timezone'))->toDateString();

        $items = $paged->getCollection()->map(fn (Item $i) => [
            'public_id' => $i->public_id,
            'name' => $i->name,
            'category' => $i->category?->name,
            'price' => (int) $i->price,
            'unit' => $i->baseUnit->name,
            'packs' => $i->conversions->map(fn ($c) => [
                'unit' => $c->unit?->name, 'factor' => (int) $c->factor, 'price' => (int) ($c->price ?? $c->factor * $i->price),
            ])->values()->all(),
            'available' => self::available($i, $batches[$i->id] ?? [], $today, $reserved[$i->id] ?? 0),
            'description' => $i->description,
            'photo_url' => $i->photo_url,
        ])->values()->all();

        return [
            'shop' => [
                'name' => $settings['shop_name'] ?? 'Toko', 'logo_url' => $settings['logo_url'] ?? null,
                'primary_color' => $settings['primary_color'] ?? null, 'whatsapp_number' => $settings['whatsapp_number'] ?? null,
                // apakah pelanggan boleh memesan (kotak pesanan dibuka Owner terpisah dari katalog)
                'orders_open' => (bool) ($settings['orders_enabled'] ?? false),
                // cara pengambilan: jam ambil harian dan zona antar yang aktif beserta ongkosnya
                'pickup_slots' => array_values($settings['pickup_slots'] ?? []),
                'zones' => DeliveryZone::where('is_active', true)->orderBy('name')->get(['id', 'name', 'fee'])->map(fn ($z) => ['id' => $z->id, 'name' => $z->name, 'fee' => (int) $z->fee])->all(),
            ],
            'categories' => Category::whereIn('id', $visible()->whereNotNull('category_id')->select('category_id'))->orderBy('name')->get(['id', 'name'])
                ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->all(),
            'items' => $items,
            'page' => $paged->currentPage(),
            'per_page' => $paged->perPage(),
            'total' => $paged->total(),
            'last_page' => $paged->lastPage(),
        ];
    }

    /**
     * Hanya ya/tidak. Stok negatif atau nol = habis. Barang berkedaluwarsa dengan batch tercatat dianggap habis bila SEMUA batchnya sudah lewat
     * (sama seperti pemblokiran di kasir); tanpa batch tercatat tidak diblokir.
     *
     * @param  list<array{expiry_date: string, qty: int}>  $batches
     */
    public static function available(Item $item, array $batches, string $today, int $reserved = 0): bool
    {
        // yang sudah ditahan pesanan dikonfirmasi tidak bisa dijanjikan lagi
        if ((int) $item->stock_qty - $reserved <= 0) {
            return false;
        }
        if ($item->tracks_expiry && $batches !== []) {
            return (bool) array_filter($batches, fn ($b) => $b['expiry_date'] >= $today);
        }

        return true;
    }
}
