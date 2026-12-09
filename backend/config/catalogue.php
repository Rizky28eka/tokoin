<?php

return [
    // Lama jawaban katalog publik disimpan di cache (detik). 0 = tanpa cache (dipakai tes). Di produksi cache harus dipakai bersama
    // semua proses (bukan `array`) agar pembatasan laju dan cache berlaku untuk semua pekerja.
    'cache_seconds' => (int) env('CATALOGUE_CACHE_SECONDS', 30),

    // Cache-Control untuk peramban/proxy (detik)
    'max_age' => 30,

    // Pesanan berstatus `new` yang boleh menumpuk sebelum kotak masuk berhenti menerima pesanan baru
    'max_open_orders' => (int) env('CATALOGUE_MAX_OPEN_ORDERS', 100),
    'orders_per_hour' => (int) env('CATALOGUE_ORDERS_PER_HOUR', 5),

    'per_page' => 24,
    'max_per_page' => 48,
    'rate_per_minute' => (int) env('CATALOGUE_RATE_PER_MINUTE', 60),
];
