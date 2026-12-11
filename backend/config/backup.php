<?php

return [
    // Kunci AES-256 (32 byte, base64) untuk mengenkripsi cadangan. Buat dengan: openssl rand -base64 32
    // SIMPAN SALINANNYA DI LUAR SERVER (pengelola kata sandi): tanpa kunci ini cadangan tidak bisa dibuka, dan kunci yang ikut di server
    // yang sama dengan cadangannya tidak melindungi apa-apa bila server itu dicuri.
    'key' => env('BACKUP_KEY'),

    // Folder cadangan. Salin isinya ke tempat lain (komputer pemilik, penyimpanan awan) agar kerusakan disk server tidak membawa cadangannya.
    'dir' => env('BACKUP_DIR', storage_path('app/backups')),

    // Berapa cadangan terbaru yang disimpan; yang lebih lama dihapus oleh `tokoin:backup`.
    'keep' => (int) env('BACKUP_KEEP', 14),

    // Jam cadangan harian (jam server), format H:i.
    'daily_at' => env('BACKUP_DAILY_AT', '02:00'),
];
