<?php

use App\Http\Middleware\EnsureDeviceActive;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);

        $middleware->alias([
            'role' => EnsureRole::class,
            'device.active' => EnsureDeviceActive::class,
        ]);

        // Otorisasi harus berjalan sebelum pengikatan model, agar peran yang tidak berhak
        // mendapat 403 dan tidak bisa menebak ID lewat 404.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureDeviceActive::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureRole::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // PIN dan token tidak pernah ikut tersimpan di sesi kilat saat validasi gagal
        $exceptions->dontFlash(['pin', 'pin_confirmation', 'current_pin', 'password', 'token', 'credit_approval_token', 'approval_token', 'pin_approval']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
