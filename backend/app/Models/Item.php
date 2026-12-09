<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'name', 'category_id', 'base_unit_id', 'price', 'cost', 'is_favorite', 'is_active', 'tracks_expiry', 'min_stock', 'supplier_id', 'is_public', 'description', 'photo_url'])]
class Item extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return ['price' => 'integer', 'cost' => 'integer', 'is_favorite' => 'boolean', 'is_active' => 'boolean', 'tracks_expiry' => 'boolean', 'is_public' => 'boolean', 'min_stock' => 'integer', 'supplier_id' => 'integer'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    public function barcodes(): HasMany
    {
        return $this->hasMany(ItemBarcode::class);
    }

    public function conversions(): HasMany
    {
        return $this->hasMany(UnitConversion::class);
    }

    public function priceTiers(): HasMany
    {
        return $this->hasMany(PriceTier::class);
    }
}
