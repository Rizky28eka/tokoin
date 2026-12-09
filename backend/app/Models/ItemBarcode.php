<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['item_id', 'barcode', 'unit_id'])]
class ItemBarcode extends Model
{
    public $timestamps = false;

    protected $table = 'item_barcodes';
}
