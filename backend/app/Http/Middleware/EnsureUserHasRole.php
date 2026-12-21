<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

        $authorize = function (User $user) use ($roles, $request, $next) {
            $user->load('role');

            if (!$user->role || !in_array($user->role->slug, $roles, true)) {
                return response()->json([
                    'message' => 'Kamu tidak memiliki izin untuk mengakses fitur ini.',
                ], 403);
            }

            return $next($request);
        };

        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $user = User::query()->find($authenticatedUser->getAuthIdentifier());

            if (!$user) {
                return response()->json([
                    'message' => 'Akses ditolak.',
                ], 403);
            }

            return $authorize($user);
        }

        // Serialize role-protected writes against concurrent changes to
        // the same account, using the persisted role as the authority.
        return DB::transaction(function () use ($authenticatedUser, $authorize) {
            $user = User::query()
                ->lockForUpdate()
                ->find($authenticatedUser->getAuthIdentifier());

            if (!$user) {
                return response()->json([
                    'message' => 'Akses ditolak.',
                ], 403);
            }

            return $authorize($user);
        });
    }
}
