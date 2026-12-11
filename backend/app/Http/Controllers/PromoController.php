<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Item;
use App\Models\Promo;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Promo toko. Semua peran penjual membaca promo yang masih berlaku (perangkat menghitungnya offline);
 * hanya Owner yang membuat dan mengubah. Tidak ada hapus: promo dinonaktifkan agar riwayat penjualan tetap bermakna.
 */
class PromoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Promo::orderBy('id');
        $all = $request->boolean('all') && in_array($request->user()->role, [Role::Owner, Role::Manager], true);
        if (! $all) {
            // masih berlaku atau baru berakhir kemarin: perangkat yang jamnya terlambat tetap menerimanya, dan perangkat menyaring sendiri
            $query->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', now()->subDay()->toDateString()));
        }

        return response()->json(['promos' => $query->get()->map(fn (Promo $p) => $p->toEngine() + ['isActive' => $p->is_active])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $promo = Promo::create($this->validated($request, null));
        Audit::record('promo.created', $request, $promo, $promo->name);

        return response()->json($promo->toEngine() + ['isActive' => $promo->is_active], 201);
    }

    public function update(Request $request, Promo $promo): JsonResponse
    {
        $promo->update($this->validated($request, $promo));
        Audit::record('promo.updated', $request, $promo, $promo->name);

        return response()->json($promo->toEngine() + ['isActive' => $promo->is_active]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Promo $existing): array
    {
        // Pembaruan boleh sebagian: gabungkan dengan nilai yang ada lalu periksa utuh, supaya aturan antarkolom tetap terjaga.
        $input = $existing ? array_merge($existing->only((new Promo)->getFillable()), $request->all()) : $request->all();
        foreach (['starts_on', 'ends_on'] as $col) {
            $v = $input[$col] ?? null;
            $input[$col] = $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v;
        }

        $type = $input['type'] ?? null;
        $rules = [
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', Rule::in(Promo::TYPES)],
            'stackable' => ['boolean'],
            'is_active' => ['boolean'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'days' => ['nullable', 'array', 'max:7'],
            'days.*' => ['integer', 'between:0,6', 'distinct'],
            'time_from' => ['nullable', 'date_format:H:i', 'required_with:time_to'],
            'time_to' => ['nullable', 'date_format:H:i', 'required_with:time_from', 'different:time_from'],
        ];
        $typeRules = match ($type) {
            'buy_x_get_y' => ['item_id' => ['required', 'exists:items,id'], 'unit_id' => ['nullable', 'exists:units,id'],
                'buy_qty' => ['required', 'integer', 'between:1,1000'], 'free_qty' => ['required', 'integer', 'between:1,1000']],
            'bundle' => ['item_id' => ['required', 'exists:items,id'], 'unit_id' => ['nullable', 'exists:units,id'],
                'bundle_qty' => ['required', 'integer', 'between:2,1000'], 'bundle_price' => ['required', 'integer', 'min:0']],
            'time_price' => ['item_id' => ['required', 'exists:items,id'], 'unit_id' => ['nullable', 'exists:units,id'],
                'price' => ['required', 'integer', 'min:0']],
            'min_spend' => ['min_amount' => ['required', 'integer', 'min:1'], 'discount_type' => ['required', 'in:percent,amount'],
                'discount_value' => ['required', 'integer', 'min:1', ($input['discount_type'] ?? null) === 'percent' ? 'max:100' : 'max:1000000000'],
                'max_discount' => ['nullable', 'integer', 'min:1']],
            default => [],
        };
        $data = validator($input, $rules + $typeRules)->validate();

        if ($type === 'min_spend' && ($data['discount_type'] ?? null) !== 'percent' && ! empty($data['max_discount'])) {
            throw ValidationException::withMessages(['max_discount' => 'Batas potongan hanya untuk diskon persen.']);
        }
        if (in_array($type, ['buy_x_get_y', 'bundle', 'time_price'], true) && ! empty($data['unit_id'])) {
            $item = Item::with('conversions')->findOrFail($data['item_id']);
            if ($data['unit_id'] !== $item->base_unit_id && ! $item->conversions->contains('unit_id', $data['unit_id'])) {
                throw ValidationException::withMessages(['unit_id' => 'Satuan itu bukan satuan barang ini.']);
            }
        }
        if ($type === 'time_price') {
            $item = $item ?? Item::with('conversions')->findOrFail($data['item_id']);
            $unit = $data['unit_id'] ?? $item->base_unit_id;
            $list = $unit === $item->base_unit_id ? $item->price : ($item->conversions->firstWhere('unit_id', $unit)?->price ?? $item->conversions->firstWhere('unit_id', $unit)?->factor * $item->price);
            if ($data['price'] >= $list) {
                throw ValidationException::withMessages(['price' => 'Harga promo harus di bawah harga normal.']);
            }
        }
        if ($type === 'bundle') {
            $item = Item::findOrFail($data['item_id']);
            // paket yang lebih mahal daripada membeli satuan tidak pernah berlaku; tolak agar pemilik sadar
            $unit = $data['unit_id'] ?? $item->base_unit_id;
            if ($unit === $item->base_unit_id && $data['bundle_price'] >= $data['bundle_qty'] * $item->price) {
                throw ValidationException::withMessages(['bundle_price' => 'Harga paket harus di bawah harga satuan × jumlah paket.']);
            }
        }

        // kolom yang bukan milik jenis ini dikosongkan agar tidak ada sisa dari jenis sebelumnya
        $owned = array_keys($typeRules);
        foreach (['item_id', 'unit_id', 'buy_qty', 'free_qty', 'bundle_qty', 'bundle_price', 'price', 'min_amount', 'discount_type', 'discount_value', 'max_discount'] as $col) {
            $data[$col] = in_array($col, $owned, true) ? ($data[$col] ?? null) : null;
        }
        $data['days'] = array_values(array_map('intval', $data['days'] ?? []));
        $data['stackable'] = (bool) ($data['stackable'] ?? false);
        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        return $data;
    }
}
