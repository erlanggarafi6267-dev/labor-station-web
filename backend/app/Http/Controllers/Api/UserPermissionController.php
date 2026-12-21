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
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $users = User::query()
            ->with([
                'role:id,name,slug',
                'permissions:id,name,slug',
            ])
            ->whereHas('role', function ($query) {
                $query->whereIn('slug', ['admin', 'staff']);
            })
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($validated['per_page'] ?? 50)
            ->withQueryString();

        $data = $users->getCollection()
            ->map(function (User $user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role?->slug,
                    'permissions' => $user->permissions->pluck('slug'),
                ];
            })
            ->values();

        return response()->json([
            'message' => 'Daftar pengguna berhasil diambil.',
            'data' => $data,
            'pagination' => [
                'current_page' => $users->currentPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'last_page' => $users->lastPage(),
            ],
        ]);
    }

    /**
     * Detail izin seorang pengguna.
     */
    public function show(int $userId): JsonResponse
    {
        $user = User::with([
            'role:id,name,slug',
            'permissions:id,name,slug',
        ])->findOrFail($userId);

        if (!$user->role || !in_array($user->role->slug, ['admin', 'staff'], true)) {
            return response()->json([
                'message' => 'Permission hanya dapat dikelola untuk akun Admin dan Staff.',
            ], 422);
        }

        return response()->json([
            'message' => 'Permission pengguna berhasil diambil.',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->slug,
                'permissions' => $user->permissions,
            ],
        ]);
    }

    /**
     * Mengganti seluruh permission pengguna.
     */
    public function update(Request $request, int $userId): JsonResponse
    {
        $validated = $request->validate([
            'permissions' => ['present', 'array', 'max:100'],
            'permissions.*' => [
                'required',
                'string',
                'max:100',
                'distinct',
                'exists:permissions,slug',
            ],
        ]);

        $permissionIds = Permission::query()
            ->whereIn('slug', $validated['permissions'])
            ->pluck('id')
            ->all();

        $updated = DB::transaction(function () use (
            $userId,
            $permissionIds,
            $request
        ) {
            // Serialize permission changes and preserve an accurate audit diff.
            $user = User::query()
                ->lockForUpdate()
                ->findOrFail($userId);
            $user->load('role');

            if (
                !$user->role
                || !in_array($user->role->slug, ['admin', 'staff'], true)
            ) {
                return false;
            }

            $before = $user->permissions()
                ->orderBy('slug')
                ->pluck('slug')
                ->all();

            $user->permissions()->syncWithPivotValues(
                $permissionIds,
                ['granted_by' => $request->user()->id]
            );

            $after = $user->permissions()
                ->orderBy('slug')
                ->pluck('slug')
                ->all();

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'USER_PERMISSIONS_UPDATED',
                'entity_type' => 'USER',
                'entity_id' => $user->id,
                'metadata' => [
                    'before' => $before,
                    'after' => $after,
                ],
                'created_at' => now(),
            ]);

            return true;
        });

        if (!$updated) {
            return response()->json([
                'message' => 'Permission hanya dapat dikelola untuk akun Admin dan Staff.',
            ], 422);
        }

        $user = User::with(['role:id,name,slug', 'permissions:id,name,slug'])
            ->findOrFail($userId);

        return response()->json([
            'message' => 'Permission pengguna berhasil diperbarui.',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->role->slug,
                'permissions' => $user->permissions,
            ],
        ]);
    }
}