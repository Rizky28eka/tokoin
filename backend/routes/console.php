<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Membutuhkan penjadwal Laravel di peladen (cron `* * * * * php artisan schedule:run`); lihat docs/deploy.md.
Schedule::command('tokoin:expire-orders')->everyFifteenMinutes();

// Cadangan harian terenkripsi; hanya dijadwalkan bila kuncinya sudah diisi (tanpa kunci perintahnya menolak jalan).
Schedule::command('tokoin:backup')->dailyAt(config('backup.daily_at'))->when(fn () => filled(config('backup.key')));
