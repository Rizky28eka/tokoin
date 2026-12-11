<?php

namespace App\Console\Commands;

use App\Support\Audit;
use App\Support\BackupCrypt;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Throwable;

#[Signature('tokoin:backup {--keep= : Jumlah cadangan terbaru yang disimpan (bawaan dari BACKUP_KEEP)}')]
#[Description('Cadangan basis data terenkripsi (AES-256-GCM) ke BACKUP_DIR dengan retensi. MySQL memakai mysqldump; SQLite memakai VACUUM INTO.')]
class Backup extends Command
{
    public const PATTERN = '/^tokoin-\d{8}-\d{6}\.(sql|sqlite)\.enc$/';

    public function handle(): int
    {
        try {
            $key = BackupCrypt::key(config('backup.key'));
            $dir = config('backup.dir');
            if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new \RuntimeException("Tidak bisa membuat folder cadangan {$dir}.");
            }

            $driver = DB::connection()->getDriverName();
            $ext = $driver === 'mysql' ? 'sql' : 'sqlite';
            $plain = tempnam($dir, 'dump');
            $out = $dir.'/tokoin-'.now()->format('Ymd-His').".{$ext}.enc";

            try {
                $driver === 'mysql' ? $this->dumpMysql($plain) : $this->dumpSqlite($plain);
                BackupCrypt::encryptFile($plain, $out, $key);
            } finally {
                @unlink($plain); // dump mentah tidak boleh tertinggal di disk
            }
        } catch (Throwable $e) {
            $this->error('Cadangan gagal: '.$e->getMessage());

            return self::FAILURE;
        }

        $size = filesize($out);
        Audit::record('backup.created', meta: ['file' => basename($out), 'bytes' => $size]);
        $this->info('Cadangan dibuat: '.$out.' ('.$size.' byte, sha256 '.hash_file('sha256', $out).')');
        $this->pruneOld($dir, max(1, (int) ($this->option('keep') ?: config('backup.keep'))));

        return self::SUCCESS;
    }

    private function dumpMysql(string $to): void
    {
        $c = config('database.connections.'.config('database.default'));
        $args = ['mysqldump', '--single-transaction', '--routines', '--no-tablespaces', '--default-character-set=utf8mb4', '-h', $c['host'], '-P', (string) $c['port'], '-u', $c['username'], '--result-file='.$to, $c['database']];
        // Tanpa ini dump MySQL berisi SET @@GLOBAL.GTID_PURGED yang membuat pemulihan ditolak di server ber-GTID (ditemukan oleh tokoin:backup-verify).
        // MariaDB tidak mengenal opsinya.
        $version = new Process(['mysqldump', '--version']);
        $version->run();
        if (! str_contains($version->getOutput(), 'MariaDB')) {
            array_splice($args, 1, 0, '--set-gtid-purged=OFF');
        }
        // kata sandi lewat lingkungan proses, bukan argumen, agar tidak terlihat di daftar proses
        $p = new Process($args, null, ['MYSQL_PWD' => (string) $c['password']], null, 600);
        $p->run();
        if (! $p->isSuccessful() || ! filesize($to)) {
            throw new \RuntimeException('mysqldump gagal: '.trim($p->getErrorOutput()));
        }
    }

    private function dumpSqlite(string $to): void
    {
        @unlink($to); // VACUUM INTO menolak berkas yang sudah ada
        DB::statement('VACUUM INTO '.DB::connection()->getPdo()->quote($to));
    }

    private function pruneOld(string $dir, int $keep): void
    {
        $files = array_values(array_filter(scandir($dir) ?: [], fn ($f) => preg_match(self::PATTERN, $f)));
        rsort($files); // nama memuat waktu, jadi urutan nama = urutan waktu
        foreach (array_slice($files, $keep) as $old) {
            unlink($dir.'/'.$old);
            $this->line("Cadangan lama dihapus: {$old}");
        }
    }
}
