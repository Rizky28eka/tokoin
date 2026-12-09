<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Item;
use App\Support\Audit;
use App\Support\BatchLedger;
use App\Support\ItemImporter;
use App\Support\Time;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ItemController extends Controller
{
    private const WITH = ['barcodes', 'conversions', 'priceTiers'];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['updated_since' => ['sometimes', 'date']]);

        $items = Item::with(self::WITH)
            ->when($data['updated_since'] ?? null, fn (Builder $q, $v) => $q->where('updated_at', '>', Time::utc($v)))
            ->orderBy('id')
            ->get();
        $batches = BatchLedger::summary($items->where('tracks_expiry', true)->pluck('id')->all());

        return response()->json([
            'server_time' => now()->toIso8601String(),
            'items' => $items->map(fn (Item $i) => $this->present($i, $request, $batches))->all(),
        ]);
    }

    public function show(Request $request, Item $item): JsonResponse
    {
        return response()->json($this->present($item->load(self::WITH), $request));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());

        $item = DB::transaction(function () use ($data) {
            $item = Item::create($this->scalar($data));
            $this->assignPublicId($item);
            $this->syncChildren($item, $data);

            return $item;
        });

        Audit::record('item.created', $request, $item);

        return response()->json($this->present($item->load(self::WITH), $request), 201);
    }

    public function update(Request $request, Item $item): JsonResponse
    {
        $data = $request->validate($this->rules($item, partial: true));

        $before = $item->only(['price', 'cost']);

        DB::transaction(function () use ($item, $data) {
            $item->fill($this->scalar($data))->save();
            $this->assignPublicId($item);
            $this->syncChildren($item, $data);
            $item->touch();
        });

        $after = $item->fresh()->only(['price', 'cost']);
        if ($before !== $after) {
            Audit::record('item.price_changed', $request, $item, meta: ['before' => $before, 'after' => $after]);
        }

        return response()->json($this->present($item->fresh(self::WITH), $request));
    }

    /** Pratinjau (`apply=0`, bawaan) atau terapkan (`apply=1`) impor CSV. */
    public function import(Request $request, ItemImporter $importer): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:2048', 'mimes:csv,txt'],
            'apply' => ['sometimes', 'boolean'],
        ]);

        $apply = $request->boolean('apply');
        $result = $importer->run($request->file('file')->getRealPath(), $apply);

        if ($apply) {
            Audit::record('items.imported', $request, meta: [
                'created' => $result['created'], 'updated' => $result['updated'], 'failed' => count($result['failed']),
            ]);
        }

        return response()->json($result + ['applied' => $apply]);
    }

    /** @return array<string, mixed> */
    private function rules(?Item $item = null, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return [
            'code' => ['sometimes', 'nullable', 'string', 'max:64', Rule::unique('items', 'code')->ignore($item?->id)],
            'name' => [$req, 'string', 'max:255'],
            'category_id' => ['sometimes', 'nullable', 'exists:categories,id'],
            'base_unit_id' => [$req, 'exists:units,id'],
            'price' => [$req, 'integer', 'min:0'],
            'cost' => ['sometimes', 'integer', 'min:0'],
            'is_favorite' => ['sometimes', 'boolean'],
            'tracks_expiry' => ['sometimes', 'boolean'],
            'is_public' => ['sometimes', 'boolean'],
            'description' => ['sometimes', 'nullable', 'string', 'max:300'],
            // hanya https: peramban pelanggan tidak boleh diarahkan ke skema lain atau muatan campuran
            'photo_url' => ['sometimes', 'nullable', 'string', 'max:255', 'url:https'],
            'min_stock' => ['sometimes', 'integer', 'between:0,1000000'],
            'supplier_id' => ['sometimes', 'nullable', 'integer', 'exists:suppliers,id'],
            'is_active' => ['sometimes', 'boolean'],
            'barcodes' => ['sometimes', 'array'],
            'barcodes.*.barcode' => [
                'required', 'string', 'max:64', 'distinct',
                Rule::unique('item_barcodes', 'barcode')->where(fn ($q) => $q->where('item_id', '!=', $item?->id ?? 0)),
            ],
            'barcodes.*.unit_id' => ['nullable', 'exists:units,id'],
            'conversions' => ['sometimes', 'array'],
            'conversions.*.unit_id' => ['required', 'exists:units,id', 'distinct'],
            'conversions.*.factor' => ['required', 'integer', 'min:2'],
            'conversions.*.price' => ['nullable', 'integer', 'min:0'],
            'price_tiers' => ['sometimes', 'array'],
            'price_tiers.*.unit_id' => ['nullable', 'exists:units,id'],
            'price_tiers.*.customer_group_id' => ['nullable', 'exists:customer_groups,id'],
            'price_tiers.*.min_qty' => ['required', 'integer', 'min:1'],
            'price_tiers.*.price' => ['required', 'integer', 'min:0'],
        ];
    }

    /** Id publik acak, dibuat sekali saat barang pertama kali dipublikasikan dan tidak berubah lagi (tautan lama tetap berlaku). */
    private function assignPublicId(Item $item): void
    {
        if ($item->is_public && $item->public_id === null) {
            do {
                $id = strtolower(Str::random(12));
            } while (Item::where('public_id', $id)->exists());
            $item->forceFill(['public_id' => $id])->save();
        }
    }

    /** @param array<string, mixed> $data */
    private function scalar(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'code', 'name', 'category_id', 'base_unit_id', 'price', 'cost', 'is_favorite', 'is_active', 'tracks_expiry', 'min_stock', 'supplier_id', 'is_public', 'description', 'photo_url',
        ]));
    }

    /** @param array<string, mixed> $data */
    private function syncChildren(Item $item, array $data): void
    {
        if (isset($data['conversions'])) {
            $baseUnit = $data['base_unit_id'] ?? $item->base_unit_id;
            foreach ($data['conversions'] as $c) {
                abort_if($c['unit_id'] == $baseUnit, 422, 'Satuan konversi tidak boleh sama dengan satuan dasar.');
            }
        }

        foreach (['barcodes' => 'barcodes', 'conversions' => 'conversions', 'price_tiers' => 'priceTiers'] as $key => $relation) {
            if (array_key_exists($key, $data)) {
                $item->{$relation}()->delete();
                $item->{$relation}()->createMany($data[$key]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function present(Item $item, Request $request, ?array $batches = null): array
    {
        $out = $item->toArray();

        if ($item->tracks_expiry) {
            $out['batches'] = ($batches ?? BatchLedger::summary([$item->id]))[$item->id] ?? [];
        }

        if (! $request->user()->hasRole(Role::Owner, Role::Manager)) {
            unset($out['cost']);
        }

        return $out;
    }
}
