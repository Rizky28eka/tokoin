<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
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
        RateLimiter::for('approval', fn (Request $request) => Limit::perMinute(10)->by((string) $request->user()?->id));
        // katalog publik tanpa login: dibatasi per alamat IP (di balik proxy, atur TrustProxies agar IP pengunjung yang terbaca)
        RateLimiter::for('public', fn (Request $request) => Limit::perMinute((int) config('catalogue.rate_per_minute', 60))->by($request->ip()));
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
    }
}
