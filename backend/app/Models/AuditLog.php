<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Log audit hanya bisa ditambah. Aplikasi menolak ubah dan hapus; di produksi,
 * pengguna database aplikasi sebaiknya juga tidak diberi hak UPDATE/DELETE pada tabel ini.
 */
#[Fillable(['user_id', 'device_id', 'action', 'subject_type', 'subject_id', 'reason', 'meta'])]
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Log audit tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Log audit tidak boleh dihapus.'));
    }
}
