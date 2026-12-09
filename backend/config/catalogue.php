<?php

return [
    // Lama jawaban katalog publik disimpan di cache (detik). 0 = tanpa cache (dipakai tes). Di produksi cache harus dipakai bersama
    // semua proses (bukan `array`) agar pembatasan laju dan cache berlaku untuk semua pekerja.
    'cache_seconds' => (int) env('CATALOGUE_CACHE_SECONDS', 30),

    // Cache-Control untuk peramban/proxy (detik)
    'max_age' => 30,

    'per_page' => 24,
    'max_per_page' => 48,
    'rate_per_minute' => (int) env('CATALOGUE_RATE_PER_MINUTE', 60),
];
