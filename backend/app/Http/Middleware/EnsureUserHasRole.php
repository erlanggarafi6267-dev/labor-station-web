<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasRole
{
    public function handle(
        Request $request,
        Closure $next,
        string ...$roles
    ): Response {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Akses ditolak.',
            ], 403);
        }

        // Resolve the role from the database for every authorization decision.
        // Do not trust an eager-loaded role relation that may have gone stale.
        $roleSlug = $user->role()->value('slug');

        if (!$roleSlug || !in_array($roleSlug, $roles, true)) {
            return response()->json([
                'message' => 'Kamu tidak memiliki izin untuk mengakses fitur ini.',
            ], 403);
        }

        return $next($request);
    }
}
