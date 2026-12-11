<?php

namespace App\Console\Commands;

use App\Support\BackupCrypt;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Throwable;

#[Signature('tokoin:backup-verify {file? : Berkas cadangan (bawaan: yang terbaru di BACKUP_DIR)}')]
#[Description('Uji pemulihan: dekripsi cadangan, pulihkan ke basis data SEMENTARA (bukan yang hidup), jalankan pemeriksaan buku besar dan stok, lalu hapus. Gagal (kode 1) bila ada yang tidak beres.')]
class BackupVerify extends Command
{
    public function handle(): int
    {
        $live = config('database.default');
        $liveDb = null;
        $plain = null;
        $scratch = null;

        try {
            $file = $this->argument('file') ?: $this->latest();
            $this->line("Memverifikasi {$file}");
            $plain = tempnam(sys_get_temp_dir(), 'tkn-restore');
            BackupCrypt::decryptFile($file, $plain, BackupCrypt::key(config('backup.key')));
            $this->line('  ok  dekripsi dan keaslian (GCM) terbukti');

            $driver = config("database.connections.{$live}.driver");
            if ($driver === 'mysql') {
                $liveDb = config("database.connections.{$live}.database");
                $scratch = $liveDb.'_verify_'.bin2hex(random_bytes(3));
                $this->restoreMysql($plain, $live, $scratch);
            } else {
                $scratch = $plain.'.sqlite';
                copy($plain, $scratch);
                config(['database.connections.verify' => ['driver' => 'sqlite', 'database' => $scratch, 'prefix' => '', 'foreign_key_constraints' => true]]);
            }
            $this->line('  ok  dipulihkan ke basis data sementara');

            config(['database.default' => 'verify']);
            DB::purge('verify');
            $tables = ['users', 'items', 'sales', 'customers', 'stock_movements', 'ledger_entries'];
            $counts = collect($tables)->mapWithKeys(fn ($t) => [$t => DB::connection('verify')->table($t)->count()]);
            $this->line('  ok  isi: '.$counts->map(fn ($n, $t) => "{$t}={$n}")->implode(', '));

            $bad = false;
            foreach (['tokoin:ledger-check', 'tokoin:stock-check'] as $check) {
                $code = Artisan::call($check);
                $this->line(($code === 0 ? '  ok  ' : '  GAGAL ').$check);
                $bad = $bad || $code !== 0;
            }
        } catch (Throwable $e) {
            $this->error('Verifikasi gagal: '.$e->getMessage());
            $bad = true;
        } finally {
            config(['database.default' => $live]);
            DB::purge('verify');
            if ($liveDb && $scratch) {
                DB::connection($live)->statement("DROP DATABASE IF EXISTS `{$scratch}`");
            }
            foreach ([$plain, $scratch && ! $liveDb ? $scratch : null] as $f) {
                if ($f) {
                    @unlink($f);
                }
            }
        }

        $this->{$bad ? 'error' : 'info'}($bad ? 'Cadangan TIDAK terbukti bisa dipulihkan.' : 'Cadangan terbukti bisa dipulihkan dan konsisten.');

        return $bad ? self::FAILURE : self::SUCCESS;
    }

    private function latest(): string
    {
        $dir = config('backup.dir');
        $files = array_values(array_filter(scandir($dir) ?: [], fn ($f) => preg_match(Backup::PATTERN, $f)));
        rsort($files);
        if (! $files) {
            throw new \RuntimeException("Tidak ada cadangan di {$dir}.");
        }

        return $dir.'/'.$files[0];
    }

    private function restoreMysql(string $dump, string $live, string $scratch): void
    {
        $c = config("database.connections.{$live}");
        DB::connection($live)->statement("CREATE DATABASE `{$scratch}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        config(['database.connections.verify' => array_merge($c, ['database' => $scratch])]);

        $p = new Process(['mysql', '-h', $c['host'], '-P', (string) $c['port'], '-u', $c['username'], $scratch], null, ['MYSQL_PWD' => (string) $c['password']], file_get_contents($dump), 600);
        $p->run();
        if (! $p->isSuccessful()) {
            throw new \RuntimeException('Pemulihan gagal: '.trim($p->getErrorOutput()));
        }
    }
}
