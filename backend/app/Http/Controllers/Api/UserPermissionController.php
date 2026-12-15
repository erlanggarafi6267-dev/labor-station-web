<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserPermissionController extends Controller
{
    /**
     * Daftar pengguna yang dapat diatur izinnya.
     * Owner tidak ditampilkan karena memiliki akses penuh.
     */
    public function index(): JsonResponse
    {
        $users = User::query()
            ->with([
                'role:id,name,slug',
                'permissions:id,name,slug',
            ])
            ->whereHas('role', function ($query) {
                $query->whereIn('slug', ['admin', 'staff']);
            })
            ->orderBy('name')
            ->get()
            ->map(function (User $user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role?->slug,
                    'permissions' => $user->permissions->pluck('slug'),
                ];
            });

        return response()->json([
            'message' => 'Daftar pengguna berhasil diambil.',
            'data' => $users,
        ]);
    }

    /**
     * Detail izin seorang pengguna.
     */
    public function show(int $userId): JsonResponse
    {
        $user = User::query()
            ->with([
                'role:id,name,slug',
                'permissions:id,name,slug',
            ])
            ->whereHas('role', fn ($query) => $query->whereIn('slug', ['admin', 'staff']))
            ->findOrFail($userId);

        return response()->json([
            'message' => 'Permission pengguna berhasil diambil.',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->slug,
                'permissions' => $user->permissions->map(fn (Permission $permission) => [
                    'id' => $permission->id,
                    'name' => $permission->name,
                    'slug' => $permission->slug,
                ]),
            ],
        ]);
    }

    /**
     * Mengganti seluruh permission pengguna secara atomik.
     */
    public function update(Request $request, int $userId): JsonResponse
    {
        $validated = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => [
                'required',
                'string',
                'distinct',
                'exists:permissions,slug',
            ],
        ]);

        $result = DB::transaction(function () use ($userId, $validated, $request) {
            $user = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($userId);

            if (!$user->role || !in_array($user->role->slug, ['admin', 'staff'], true)) {
                abort(422, 'Permission hanya dapat diatur untuk akun Admin atau Staff.');
            }

            $before = $user->permissions()
                ->orderBy('slug')
                ->pluck('slug')
                ->all();

            $permissionIds = Permission::query()
                ->whereIn('slug', $validated['permissions'])
                ->pluck('id')
                ->all();

            $user->permissions()->syncWithPivotValues(
                $permissionIds,
                ['granted_by' => $request->user()->id]
            );

            $after = Permission::query()
                ->whereIn('id', $permissionIds)
                ->orderBy('slug')
                ->pluck('slug')
                ->all();

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'UPDATE_USER_PERMISSIONS',
                'entity_type' => 'USER',
                'entity_id' => $user->id,
                'metadata' => [
                    'target_user_id' => $user->id,
                    'target_role' => $user->role->slug,
                    'before' => $before,
                    'after' => $after,
                ],
                'created_at' => now(),
            ]);

            return [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->role->slug,
                'permissions' => $user->permissions()
                    ->orderBy('slug')
                    ->get(['permissions.id', 'permissions.name', 'permissions.slug'])
                    ->map(fn (Permission $permission) => [
                        'id' => $permission->id,
                        'name' => $permission->name,
                        'slug' => $permission->slug,
                    ])
                    ->values()
                    ->all(),
            ];
        });

        return response()->json([
            'message' => 'Permission pengguna berhasil diperbarui.',
            'data' => $result,
        ]);
    }
}
