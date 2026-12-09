<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $allowed = array_map(fn (string $r) => Role::from($r), $roles);

        if (! $request->user()?->hasRole(...$allowed)) {
            return response()->json(['message' => 'Peran Anda tidak boleh melakukan ini.'], 403);
        }

        return $next($request);
    }
}
