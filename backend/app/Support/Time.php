<?php

namespace App\Support;

use Illuminate\Support\Carbon;

class Time
{
    /**
     * Waktu dari perangkat selalu dinormalkan ke UTC sebelum disimpan atau dibandingkan.
     * Tanpa ini, "2026-12-09T10:00:00+07:00" tersimpan sebagai 10:00 UTC (salah 7 jam),
     * dan membandingkan teks ISO dengan kolom waktu memberi hasil yang keliru (spasi < "T", sehingga semua perubahan di
     * hari yang sama dengan kursor tak pernah ditemukan). Selalu bandingkan dengan objek waktu, bukan teks mentah.
     */
    public static function utc(string $value): Carbon
    {
        return Carbon::parse($value)->utc();
    }
}
