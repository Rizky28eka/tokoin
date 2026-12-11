<?php

namespace App\Console\Commands;

use App\Support\BackupCrypt;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('tokoin:backup-decrypt {file : Berkas cadangan .enc} {out : Berkas hasil (dump SQL atau berkas SQLite)}')]
#[Description('Dekripsi cadangan ke berkas biasa untuk pemulihan manual. Berkas hasil TIDAK terenkripsi: hapus setelah dipakai.')]
class BackupDecrypt extends Command
{
    public function handle(): int
    {
        if (file_exists($this->argument('out'))) {
            $this->error('Berkas hasil sudah ada; tidak ditimpa.');

            return self::FAILURE;
        }
        try {
            BackupCrypt::decryptFile($this->argument('file'), $this->argument('out'), BackupCrypt::key(config('backup.key')));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('Dekripsi berhasil: '.$this->argument('out').' (berkas ini tidak terenkripsi; hapus setelah dipakai).');

        return self::SUCCESS;
    }
}
