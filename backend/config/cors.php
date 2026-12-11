<?php

/*
| CORS ketat. Aplikasi kasir disajikan dari asal yang sama dengan API (lewat Nginx), jadi bawaannya TIDAK ada asal lain
| yang diizinkan. Bila frontend ditaruh di domain lain, isi CORS_ALLOWED_ORIGINS dengan daftar asal persis (dipisah koma),
| tanpa tanda bintang. Autentikasi memakai token di header, bukan cookie, sehingga kredensial lintas asal tidak dipakai.
*/
return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Device-Key', 'X-Requested-With'],
    'exposed_headers' => [],
    'max_age' => 600,
    'supports_credentials' => false,
];
