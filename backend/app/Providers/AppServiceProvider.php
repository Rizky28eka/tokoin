<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Dibaca dari konfigurasi (bukan env() langsung) agar tetap bekerja setelah `php artisan config:cache`.
        if ($proxies = config('app.trusted_proxies')) {
            TrustProxies::at($proxies);
        }

        RateLimiter::for('approval', fn (Request $request) => Limit::perMinute(10)->by((string) $request->user()?->id));
        // katalog publik tanpa login: dibatasi per alamat IP (di balik proxy, atur TrustProxies agar IP pengunjung yang terbaca)
        RateLimiter::for('public', fn (Request $request) => Limit::perMinute((int) config('catalogue.rate_per_minute', 60))->by($request->ip()));
        // pesanan publik: lebih ketat dari membaca katalog
        RateLimiter::for('public-orders', fn (Request $request) => Limit::perHour((int) config('catalogue.orders_per_hour', 5))->by($request->ip()));
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
    }
}
