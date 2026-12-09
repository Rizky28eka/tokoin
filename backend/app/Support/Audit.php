<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Audit
{
    /** @param array<string, mixed> $meta */
    public static function record(
        string $action,
        ?Request $request = null,
        ?Model $subject = null,
        ?string $reason = null,
        array $meta = [],
        ?int $userId = null,
    ): AuditLog {
        $request ??= request();
        $token = $request->user()?->currentAccessToken();

        return AuditLog::create([
            'user_id' => $userId ?? $request->user()?->id,
            'device_id' => $token?->device_id ?? null,
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'reason' => $reason,
            'meta' => $meta ?: null,
        ]);
    }
}
