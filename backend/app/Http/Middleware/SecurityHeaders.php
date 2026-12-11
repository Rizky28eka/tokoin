<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header keamanan untuk semua jawaban server. Server ini hanya melayani API JSON, jadi kebijakan konten sengaja
 * paling ketat (`default-src 'none'`). Halaman aplikasi (frontend) disajikan Nginx; header untuknya ada di docs/deploy.md.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-site');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");

        // HSTS hanya lewat HTTPS; lewat HTTP biasa header ini diabaikan peramban dan menyesatkan.
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // Jawaban untuk pengguna yang masuk memuat data toko: jangan disimpan cache bersama atau peramban.
        if ($request->bearerToken() !== null) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
