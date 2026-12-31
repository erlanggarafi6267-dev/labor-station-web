<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasPermission
{
    public function handle(
        Request $request,
        Closure $next,
        string $permission
    ): Response {
        $authenticatedUser = $request->user();

        if (!$authenticatedUser) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $authorize = function (User $user) use ($permission, $request, $next) {
            // Load the persisted role rather than trusting a previously
            // loaded relationship on an in-memory authenticated model.
            $user->load('role');

            if (!$user->hasPermission($permission)) {
                return response()->json([
                    'message' => 'Kamu tidak memiliki izin untuk melakukan tindakan ini.',
                    'required_permission' => $permission,
                ], 403);
            }

            return $next($request);
        };

        // Read operations do not need to hold a row lock for the duration
        // of the request. Still resolve the actor from persisted state.
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $user = User::query()->find($authenticatedUser->getAuthIdentifier());

            if (!$user) {
                return response()->json([
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            return $authorize($user);
        }

        // Serialize permission-protected writes with permission changes.
        // UserPermissionController locks this same user row before sync(),
        // so a revocation either commits before authorization or waits until
        // the protected mutation has completed.
        return DB::transaction(function () use ($authenticatedUser, $authorize) {
            $user = User::query()
                ->lockForUpdate()
                ->find($authenticatedUser->getAuthIdentifier());

            if (!$user) {
                return response()->json([
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            return $authorize($user);
        });
    }
}
