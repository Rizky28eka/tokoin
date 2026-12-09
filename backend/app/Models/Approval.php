<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['token_hash', 'approver_id', 'requested_by', 'device_id', 'purpose', 'subject', 'issued_at', 'used_at'])]
class Approval extends Model
{
    /** Persetujuan berlaku sebentar; dinilai terhadap waktu KEJADIAN operasi, bukan waktu tiba di server. */
    public const VALID_MINUTES = 5;

    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'used_at' => 'datetime'];
    }
}
