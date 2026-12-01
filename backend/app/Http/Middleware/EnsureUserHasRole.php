<?php

namespace App\Http\Middleware;

use App\Models\User;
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
        $authenticatedUser = $request->user();

        if (!$authenticatedUser) {
            return response()->json([
                'message' => 'Akses ditolak.',
            ], 403);
        }

        // Reload both the user row and role from persistent storage. A loaded
        // session/token model can otherwise retain a stale role_id or relation.
        $actor = User::query()
            ->with('role')
            ->find($authenticatedUser->getAuthIdentifier());

        $roleSlug = $actor?->role?->slug;

        if (!$roleSlug || !in_array($roleSlug, $roles, true)) {
            return response()->json([
                'message' => 'Kamu tidak memiliki izin untuk mengakses fitur ini.',
            ], 403);
        }

        return $next($request);
    }
}
