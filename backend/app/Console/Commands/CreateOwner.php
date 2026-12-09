<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tokoin:create-owner {username} {--name= : Nama lengkap pemilik}')]
#[Description('Buat akun Owner pertama. PIN ditanyakan, tidak pernah disimpan di repositori.')]
class CreateOwner extends Command
{
    public function handle(): int
    {
        if (User::where('role', Role::Owner)->exists()) {
            $this->error('Akun Owner sudah ada. Kelola pengguna lewat aplikasi.');

            return self::FAILURE;
        }

        $pin = (string) $this->secret('PIN (4-8 digit)');

        if (! preg_match('/^\d{4,8}$/', $pin)) {
            $this->error('PIN harus 4 sampai 8 digit angka.');

            return self::FAILURE;
        }

        User::create([
            'name' => $this->option('name') ?: $this->argument('username'),
            'username' => $this->argument('username'),
            'pin' => $pin,
            'role' => Role::Owner,
        ]);

        $this->info('Owner dibuat.');

        return self::SUCCESS;
    }
}
