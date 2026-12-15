<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;


class AuditLogController extends Controller
{
    /**
     * Menampilkan riwayat aktivitas.
     * Hanya dapat diakses oleh Owner melalui middleware.
     */
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'role' => ['nullable', 'string', 'exists:roles,slug'],
            'action' => ['nullable', 'string', 'max:100'],
            'entity_type' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:date_from',
            ],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $logs = AuditLog::query()
            ->with([
                'user:id,name,role_id',
                'user.role:id,name,slug',
            ])

            ->when($request->filled('search'), function ($query) use ($filters) {
                $search = $filters['search'];

                $query->where(function ($subQuery) use ($search) {
                    $subQuery
                        ->whereLike('action', "%{$search}%")
                        ->orWhereLike('entity_type', "%{$search}%")
                        ->orWhereLike('actor_name', "%{$search}%")
                        ->orWhereHas('user', function ($userQuery) use ($search) {
                            $userQuery
                                ->whereLike('name', "%{$search}%")
                                ->orWhereLike('email', "%{$search}%");
                        });
                });
            })

            ->when(
                isset($filters['user_id']),
                fn ($query) => $query->where('user_id', $filters['user_id'])
            )

            ->when(
                isset($filters['role']),
                fn ($query) => $query->whereHas(
                    'user.role',
                    fn ($roleQuery) => $roleQuery->where('slug', $filters['role'])
                )
            )

            ->when(
                isset($filters['action']),
                fn ($query) => $query->where('action', $filters['action'])
            )

            ->when(
                isset($filters['entity_type']),
                fn ($query) => $query->where(
                    'entity_type',
                    $filters['entity_type']
                )
            )

            ->when(
                isset($filters['date_from']),
                fn ($query) => $query->whereDate(
                    'created_at',
                    '>=',
                    $filters['date_from']
                )
            )

            ->when(
                isset($filters['date_to']),
                fn ($query) => $query->whereDate(
                    'created_at',
                    '<=',
                    $filters['date_to']
                )
            )

            ->latest('id')
            ->paginate($filters['per_page'] ?? 15)
            ->withQueryString();

        $logs->setCollection(
            $logs->getCollection()->map(
                fn (AuditLog $log) => $this->auditLogPayload($log)
            )
        );

        return response()->json([
            'message' => 'Riwayat aktivitas berhasil diambil.',
            'data' => $logs,
        ]);
    }

    /**
     * Explicit owner-facing audit representation; never serialize the model.
     * @return array<string, mixed>
     */
    private function auditLogPayload(AuditLog $log): array
    {
        $user = $log->user;

        return [
            'id' => $log->id,
            'actor_name' => $log->actor_name,
            'action' => $log->action,
            'entity_type' => $log->entity_type,
            'entity_id' => $log->entity_id,
            'metadata' => $log->metadata,
            'created_at' => $log->created_at?->toISOString(),
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->role ? [
                    'id' => $user->role->id,
                    'name' => $user->role->name,
                    'slug' => $user->role->slug,
                ] : null,
            ] : null,
        ];
    }

    /**
     * Menampilkan detail satu aktivitas.
     */
    public function show(int $id)
    {
        $log = AuditLog::with([
            'user:id,name,role_id',
            'user.role:id,name,slug',
        ])->findOrFail($id);

        return response()->json([
            'message' => 'Detail aktivitas berhasil diambil.',
            'data' => $this->auditLogPayload($log),
        ]);
    }
}