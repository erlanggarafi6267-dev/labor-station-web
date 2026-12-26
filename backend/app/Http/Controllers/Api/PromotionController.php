<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Promotion;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PromotionController extends Controller
{
    private const MAX_AMOUNT = 9223372036854775807;

    public function index(Request $request): JsonResponse
    {
        $this->authorizePromotionAccess($request, 'promotion.view');

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive,all'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $promotions = Promotion::query()
            ->withCount([
                'redemptions as redemptions_count' => function ($query) {
                    $now = now();
                    $query->where(function ($usageQuery) use ($now) {
                        $usageQuery
                            ->where('status', 'REDEEMED')
                            ->orWhere(function ($reservedQuery) use ($now) {
                                $reservedQuery
                                    ->where('status', 'RESERVED')
                                    ->where('reserved_until', '>', $now);
                            });
                    });
                },
            ])
            ->when(
                isset($validated['search']) && $validated['search'] !== '',
                function ($query) use ($validated) {
                    $pattern = '%' . mb_strtolower($validated['search']) . '%';
                    $query->where(function ($subQuery) use ($pattern) {
                        $subQuery
                            ->whereRaw('LOWER(code) LIKE ?', [$pattern])
                            ->orWhereRaw('LOWER(name) LIKE ?', [$pattern]);
                    });
                }
            )
            ->when(
                ($validated['status'] ?? 'all') !== 'all',
                fn ($query) => $query->where(
                    'is_active',
                    ($validated['status'] ?? 'all') === 'active'
                )
            )
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        $promotions->getCollection()->transform(
            fn (Promotion $promotion) => $this->promotionPayload($promotion)
        );

        return response()->json([
            'message' => 'Daftar promosi berhasil diambil.',
            'data' => $promotions,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->authorizePromotionAccess($request, 'promotion.view');

        $promotion = Promotion::query()
            ->withCount([
                'redemptions as redemptions_count' => function ($query) {
                    $now = now();
                    $query->where(function ($usageQuery) use ($now) {
                        $usageQuery
                            ->where('status', 'REDEEMED')
                            ->orWhere(function ($reservedQuery) use ($now) {
                                $reservedQuery
                                    ->where('status', 'RESERVED')
                                    ->where('reserved_until', '>', $now);
                            });
                    });
                },
            ])
            ->findOrFail($id);

        return response()->json([
            'data' => $this->promotionPayload($promotion),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validatePromotionInput($request);
        $actorId = (int) $request->user()->id;

        $promotion = DB::transaction(function () use ($validated, $actorId): Promotion {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('promotion.manage')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk mengelola promosi.'
                );
            }

            $promotion = Promotion::create([
                ...$validated,
                'created_by' => $actor->id,
            ]);

            $this->writeAuditLog(
                $actor->id,
                'CREATE_PROMOTION',
                $promotion,
                ['changed_fields' => array_keys($validated)]
            );

            return $this->loadUsageCount($promotion);
        }, 3);

        return response()->json([
            'message' => 'Promosi berhasil dibuat.',
            'data' => $this->promotionPayload($promotion),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $this->validatePromotionInput($request, $id, true);
        $actorId = (int) $request->user()->id;

        $promotion = DB::transaction(function () use (
            $validated,
            $actorId,
            $id
        ): Promotion {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('promotion.manage')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk mengelola promosi.'
                );
            }

            $promotion = Promotion::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $promotion->update($validated);

            $this->writeAuditLog(
                $actor->id,
                'UPDATE_PROMOTION',
                $promotion,
                ['changed_fields' => array_keys($validated)]
            );

            return $this->loadUsageCount($promotion->fresh());
        }, 3);

        return response()->json([
            'message' => 'Promosi berhasil diperbarui.',
            'data' => $this->promotionPayload($promotion),
        ]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $actorId = (int) $request->user()->id;

        $promotion = DB::transaction(function () use (
            $validated,
            $actorId,
            $id
        ): Promotion {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('promotion.manage')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk mengubah status promosi.'
                );
            }

            $promotion = Promotion::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $isActive = (bool) $validated['is_active'];
            if ((bool) $promotion->is_active !== $isActive) {
                $promotion->update(['is_active' => $isActive]);

                $this->writeAuditLog(
                    $actor->id,
                    $isActive ? 'ACTIVATE_PROMOTION' : 'DEACTIVATE_PROMOTION',
                    $promotion,
                    ['is_active' => $isActive]
                );
            }

            return $this->loadUsageCount($promotion->fresh());
        }, 3);

        return response()->json([
            'message' => 'Status promosi berhasil diperbarui.',
            'data' => $this->promotionPayload($promotion),
        ]);
    }

    private function validatePromotionInput(
        Request $request,
        ?int $ignoreId = null,
        bool $isUpdate = false
    ): array {
        $code = $request->input('code');
        if (is_string($code)) {
            $request->merge(['code' => mb_strtoupper(trim($code))]);
        }

        $uniqueCodeRule = Rule::unique('promotions', 'code');
        if ($ignoreId !== null) {
            $uniqueCodeRule->ignore($ignoreId);
        }

        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'min:3',
                'max:32',
                function ($attribute, $value, $fail) {
                    if (
                        !is_string($value)
                        || !preg_match('/^[A-Z0-9_-]+$/D', trim(mb_strtoupper($value)))
                    ) {
                        $fail('Kode promosi hanya boleh berisi huruf kapital, angka, underscore, dan tanda hubung.');
                    }
                },
                $uniqueCodeRule,
            ],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'discount_type' => ['required', 'in:PERCENTAGE,FIXED'],
            'discount_value' => [
                'required',
                'integer',
                'min:1',
                'max:' . self::MAX_AMOUNT,
            ],
            'max_discount' => [
                'nullable',
                'integer',
                'min:1',
                'max:' . self::MAX_AMOUNT,
            ],
            'min_order_amount' => [
                'required',
                'integer',
                'min:0',
                'max:' . self::MAX_AMOUNT,
            ],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'usage_limit' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $validated['code'] = mb_strtoupper(trim($validated['code']));

        if (
            $validated['discount_type'] === 'PERCENTAGE'
            && (int) $validated['discount_value'] > 100
        ) {
            throw ValidationException::withMessages([
                'discount_value' => ['Diskon persentase maksimal 100%.'],
            ]);
        }

        if (
            $validated['discount_type'] === 'FIXED'
            && ($validated['max_discount'] ?? null) !== null
        ) {
            throw ValidationException::withMessages([
                'max_discount' => ['Batas maksimum hanya berlaku untuk diskon persentase.'],
            ]);
        }

        if ($validated['discount_type'] === 'FIXED') {
            $validated['max_discount'] = null;
        }

        $validated['name'] = trim($validated['name']);
        $validated['description'] = isset($validated['description'])
            ? trim($validated['description'])
            : null;
        if (!$isUpdate) {
            $validated['is_active'] = $validated['is_active'] ?? true;
        }

        return $validated;
    }

    private function authorizePromotionAccess(
        Request $request,
        string $permission
    ): User {
        $actor = User::query()
            ->with('role')
            ->findOrFail((int) $request->user()->id);

        if (!$actor->hasPermission($permission)) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengakses promosi.'
            );
        }

        return $actor;
    }

    private function loadUsageCount(Promotion $promotion): Promotion
    {
        $now = now();

        return $promotion->loadCount([
            'redemptions as redemptions_count' => function ($query) use ($now) {
                $query->where(function ($usageQuery) use ($now) {
                    $usageQuery
                        ->where('status', 'REDEEMED')
                        ->orWhere(function ($reservedQuery) use ($now) {
                            $reservedQuery
                                ->where('status', 'RESERVED')
                                ->where('reserved_until', '>', $now);
                        });
                });
            },
        ]);
    }

    private function promotionPayload(Promotion $promotion): array
    {
        return [
            'id' => $promotion->id,
            'code' => $promotion->code,
            'name' => $promotion->name,
            'description' => $promotion->description,
            'discount_type' => $promotion->discount_type,
            'discount_value' => (int) $promotion->discount_value,
            'max_discount' => $promotion->max_discount === null
                ? null
                : (int) $promotion->max_discount,
            'min_order_amount' => (int) $promotion->min_order_amount,
            'starts_at' => $promotion->starts_at?->toIso8601String(),
            'ends_at' => $promotion->ends_at?->toIso8601String(),
            'usage_limit' => $promotion->usage_limit,
            'redemption_count' => (int) ($promotion->redemptions_count ?? 0),
            'is_active' => (bool) $promotion->is_active,
            'created_at' => $promotion->created_at?->toIso8601String(),
            'updated_at' => $promotion->updated_at?->toIso8601String(),
        ];
    }

    private function writeAuditLog(
        int $actorId,
        string $action,
        Promotion $promotion,
        array $metadata
    ): void {
        AuditLog::create([
            'user_id' => $actorId,
            'action' => $action,
            'entity_type' => 'PROMOTION',
            'entity_id' => $promotion->id,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
