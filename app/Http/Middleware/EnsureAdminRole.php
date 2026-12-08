<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminRole
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->isAdmin()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Akses ditolak. Hanya Admin yang diizinkan melakukan perubahan.'], 403);
            }

            abort(403, 'Akses ditolak. Hanya Admin yang diizinkan melakukan perubahan.');
        }

        return $next($request);
    }
}
