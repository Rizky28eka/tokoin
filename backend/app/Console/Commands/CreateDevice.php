<?php

namespace App\Console\Commands;

use App\Models\Device;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tokoin:create-device {name} {code : Kode singkat, huruf besar/angka, dipakai di nomor struk}')]
#[Description('Daftarkan perangkat pertama dan tampilkan kuncinya sekali.')]
class CreateDevice extends Command
{
    public function handle(): int
    {
        $code = strtoupper($this->argument('code'));

        if (! preg_match('/^[A-Z0-9]{1,8}$/', $code) || Device::where('code', $code)->exists()) {
            $this->error('Kode harus 1-8 huruf besar/angka dan belum dipakai.');

            return self::FAILURE;
        }

        [$device, $key] = Device::register($this->argument('name'), $code);
        $this->info("Perangkat {$device->code} terdaftar. Kunci (hanya tampil sekali): {$key}");

        return self::SUCCESS;
    }
}
