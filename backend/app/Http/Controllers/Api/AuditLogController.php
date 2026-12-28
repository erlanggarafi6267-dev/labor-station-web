<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;


class AuditLogController extends Controller
{
    private function authorizeOwner(Request $request): void
    {
        $actor = User::query()->with('role')->findOrFail($request->user()->id);

        if ($actor->role?->slug !== 'owner') {
            abort(403, 'Akses hanya untuk Owner.');
        }
    }

    /**
     * Menampilkan riwayat aktivitas.
     * Hanya dapat diakses oleh Owner melalui middleware.
     */
    public function index(Request $request)
    {
        $this->authorizeOwner($request);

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
                'user:id,name,email,role_id',
                'user.role:id,name,slug',
            ])

            ->when($request->filled('search'), function ($query) use ($filters) {
                $search = $filters['search'];

                $query->where(function ($subQuery) use ($search) {
                    $subQuery
                        ->where('action', 'LIKE', "%{$search}%")
                        ->orWhere('entity_type', 'LIKE', "%{$search}%")
                        ->orWhereHas('user', function ($userQuery) use ($search) {
                            $userQuery
                                ->where('name', 'LIKE', "%{$search}%")
                                ->orWhere('email', 'LIKE', "%{$search}%");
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

        $logs->setCollection($logs->getCollection()->map(
            fn (AuditLog $log) => $this->serializeLog($log)
        ));

        return response()->json([
            'message' => 'Riwayat aktivitas berhasil diambil.',
            'data' => $logs,
        ]);
    }

    /**
     * Menampilkan detail satu aktivitas.
     */
    public function show(Request $request, int $id)
    {
        $this->authorizeOwner($request);

        $log = AuditLog::with([
            'user:id,name,email,role_id',
            'user.role:id,name,slug',
        ])->findOrFail($id);

        return response()->json([
            'message' => 'Detail aktivitas berhasil diambil.',
            'data' => $this->serializeLog($log),
        ]);
    }
    private function serializeLog(AuditLog $log): array
    {
        return [
            'id' => $log->id,
            'user' => $log->user ? [
                'id' => $log->user->id,
                'name' => $log->user->name,
                'role' => $log->user->role?->slug,
            ] : null,
            'action' => $log->action,
            'entity_type' => $log->entity_type,
            'entity_id' => $log->entity_id,
            'metadata' => $this->sanitizeMetadata($log->metadata ?? []),
            'created_at' => $log->created_at,
        ];
    }
    private function sanitizeMetadata(array $metadata): array
    {
        $safe = [];

        foreach ($metadata as $key => $value) {
            if (preg_match('/password|token|secret|authorization|cookie|credential|api[_-]?key/i', (string) $key)) {
                continue;
            }

            $safe[$key] = is_array($value)
                ? $this->sanitizeMetadata($value)
                : $value;
        }

        return $safe;
    }

}