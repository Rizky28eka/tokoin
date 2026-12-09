<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

#[Fillable(['name', 'code', 'key_hash', 'last_seen_at', 'revoked_at'])]
#[Hidden(['key_hash'])]
class Device extends Model
{
    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /**
     * Buat perangkat baru. Kunci mentah hanya dikembalikan sekali; yang disimpan hanya hash-nya.
     *
     * @return array{0: self, 1: string}
     */
    public static function register(string $name, string $code): array
    {
        $key = Str::random(40);
        $device = self::create(['name' => $name, 'code' => $code, 'key_hash' => self::hashKey($key)]);

        return [$device, $key];
    }

    public static function hashKey(string $key): string
    {
        return hash('sha256', $key);
    }

    public static function findActiveByKey(?string $key): ?self
    {
        if (! $key) {
            return null;
        }

        return self::where('key_hash', self::hashKey($key))->whereNull('revoked_at')->first();
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }
}
