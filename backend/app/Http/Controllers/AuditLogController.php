<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\Time;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'user_id' => ['sometimes', 'integer'],
            'action' => ['sometimes', 'string', 'max:64'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
        ]);

        $logs = AuditLog::query()
            ->when($filters['user_id'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($filters['action'] ?? null, fn ($q, $v) => $q->where('action', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', Time::utc($v)))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', Time::utc($v)))
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json($logs);
    }
}
