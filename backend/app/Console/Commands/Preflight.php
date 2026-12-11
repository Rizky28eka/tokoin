<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/** Pemeriksaan konfigurasi sebelum produksi. Keluar dengan kode 1 bila ada yang tidak aman. */
class Preflight extends Command
{
    protected $signature = 'tokoin:preflight';

    protected $description = 'Periksa konfigurasi produksi (debug mati, HTTPS, kunci, log, CORS)';

    public function handle(): int
    {
        $problems = [];
        $check = function (bool $ok, string $problem) use (&$problems) {
            $this->line(($ok ? '  ok    ' : '  GAGAL ').$problem);
            if (! $ok) {
                $problems[] = $problem;
            }
        };

        $check(config('app.env') === 'production', 'APP_ENV=production');
        $check(config('app.debug') === false, 'APP_DEBUG=false (debug menampilkan isi .env dan kode di halaman galat)');
        $check(filled(config('app.key')), 'APP_KEY terisi (php artisan key:generate)');
        $check(str_starts_with((string) config('app.url'), 'https://'), 'APP_URL memakai https://');
        $check(config('logging.channels.single.level') !== 'debug', 'LOG_LEVEL bukan debug (log debug bisa memuat data permintaan)');
        $check(! in_array('*', config('cors.allowed_origins'), true), 'CORS_ALLOWED_ORIGINS tidak memakai *');
        $check(config('database.default') !== 'sqlite', 'DB_CONNECTION bukan sqlite (produksi memakai MySQL)');

        if ($problems) {
            $this->error(count($problems).' masalah. Perbaiki `.env` lalu jalankan lagi.');

            return self::FAILURE;
        }
        $this->info('Konfigurasi siap produksi.');

        return self::SUCCESS;
    }
}
