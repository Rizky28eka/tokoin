<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Tanpa RefreshDatabase: perintah ini hanya membaca konfigurasi, dan tes mengganti nama koneksi basis data. */
class PreflightTest extends TestCase
{
    public function test_preflight_passes_on_a_safe_production_configuration(): void
    {
        config([
            'app.env' => 'production', 'app.debug' => false, 'app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.url' => 'https://toko.example',
            'logging.channels.single.level' => 'warning', 'database.default' => 'mysql', 'cors.allowed_origins' => [],
        ]);

        $this->artisan('tokoin:preflight')->expectsOutputToContain('Konfigurasi siap produksi.')->assertExitCode(0);
    }

    public function test_preflight_fails_and_names_each_unsafe_setting(): void
    {
        config(['app.env' => 'local', 'app.debug' => true, 'app.url' => 'http://toko.example', 'logging.channels.single.level' => 'debug', 'cors.allowed_origins' => ['*']]);

        $this->artisan('tokoin:preflight')
            ->expectsOutputToContain('GAGAL APP_ENV=production')
            ->expectsOutputToContain('GAGAL APP_DEBUG=false')
            ->expectsOutputToContain('GAGAL APP_URL memakai https://')
            ->expectsOutputToContain('GAGAL LOG_LEVEL bukan debug')
            ->expectsOutputToContain('GAGAL CORS_ALLOWED_ORIGINS')
            ->assertExitCode(1);
    }
}
