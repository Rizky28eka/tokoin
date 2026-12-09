<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['client_id', 'label', 'status', 'created_by', 'submitted_at', 'reviewed_by', 'reviewed_at', 'review_note'])]
class Stocktake extends Model
{
    protected function casts(): array
    {
        return ['submitted_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StocktakeLine::class);
    }
}
