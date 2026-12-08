<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\User;
use App\Support\StockQuantity;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockOpnameController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeInventoryPermission($request, 'inventory.view');

        $validated = $request->validate([
            'status' => ['nullable', 'in:DRAFT,FINALIZED,CANCELLED,ALL'],
            'search' => ['nullable', 'string', 'max:50'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $opnames = StockOpname::query()
            ->with('creator:id,name')
            ->withCount([
                'items',
                'items as adjusted_count' => fn ($query) => $query->whereNotNull('stock_movement_id'),
            ])
            ->when(
                isset($validated['status']) && $validated['status'] !== 'ALL',
                fn ($query) => $query->where('status', $validated['status'])
            )
            ->when(
                !empty($validated['search']),
                function ($query) use ($validated) {
                    $pattern = '%' . mb_strtolower(trim($validated['search'])) . '%';
                    $query->whereRaw('LOWER(opname_number) LIKE ?', [$pattern]);
                }
            )
            ->orderByDesc('counted_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        $opnames->setCollection(
            $opnames->getCollection()->map(
                fn (StockOpname $opname) => $this->opnamePayload($opname)
            )
        );

        return response()->json([
            'message' => 'Riwayat stock opname berhasil diambil.',
            'data' => $opnames,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->authorizeInventoryPermission($request, 'inventory.view');

        $opname = StockOpname::query()
            ->with([
                'creator:id,name',
                'items.stockMovement:id,type,quantity,stock_before,stock_after,movement_at',
            ])
            ->withCount('items')
            ->findOrFail($id);

        return response()->json([
            'message' => 'Detail stock opname berhasil diambil.',
            'data' => $this->opnamePayload($opname, true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeInventoryPermission($request, 'inventory.stock.manage');

        $validated = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'counted_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.ingredient_id' => [
                'required',
                'integer',
                'min:1',
                'distinct',
                'exists:ingredients,id',
            ],
            'items.*.counted_quantity' => [
                'required',
                'string',
                'max:15',
                function ($attribute, $value, $fail) {
                    if (StockQuantity::parse($value) === null) {
                        $fail('Hasil hitung fisik harus berupa angka non-negatif dengan maksimal 3 desimal.');
                    }
                },
            ],
        ]);

        $preparedItems = [];
        foreach ($validated['items'] as $index => $line) {
            $countedMilli = StockQuantity::parse($line['counted_quantity']);
            if ($countedMilli === null) {
                throw ValidationException::withMessages([
                    'items.' . $index . '.counted_quantity' => [
                        'Hasil hitung fisik tidak valid.',
                    ],
                ]);
            }

            $preparedItems[] = [
                'ingredient_id' => (int) $line['ingredient_id'],
                'counted_milli' => $countedMilli,
            ];
        }

        usort(
            $preparedItems,
            fn (array $left, array $right): int => $left['ingredient_id'] <=> $right['ingredient_id']
        );

        $countedAt = Carbon::parse($validated['counted_at']);
        $notes = isset($validated['notes']) ? trim($validated['notes']) : null;
        if ($notes === '') {
            $notes = null;
        }

        $actorId = (int) $request->user()->id;

        $requestHash = hash('sha256', json_encode([
            'actor_id' => $actorId,
            'counted_at' => $countedAt->toIso8601String(),
            'notes' => $notes,
            'items' => $preparedItems,
        ], JSON_THROW_ON_ERROR));

        $idempotencyKey = $validated['idempotency_key'];

        try {
            $opname = DB::transaction(function () use (
                $actorId,
                $preparedItems,
                $countedAt,
                $notes,
                $requestHash,
                $idempotencyKey
            ): StockOpname {
                $actor = $this->lockAuthorizedActor($actorId);

                $existing = StockOpname::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    if (!hash_equals($existing->request_hash, $requestHash)) {
                        abort(409, 'Idempotency key sudah digunakan untuk stock opname yang berbeda.');
                    }

                    return $this->loadOpname($existing->id);
                }

                $ingredientIds = array_column($preparedItems, 'ingredient_id');
                $ingredients = Ingredient::query()
                    ->whereIn('id', $ingredientIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($ingredients->count() !== count($ingredientIds)) {
                    throw ValidationException::withMessages([
                        'items' => ['Satu atau lebih bahan baku tidak ditemukan.'],
                    ]);
                }

                foreach ($ingredients as $ingredient) {
                    if (!$ingredient->is_active) {
                        throw ValidationException::withMessages([
                            'items' => ['Bahan baku nonaktif tidak dapat dimasukkan ke stock opname.'],
                        ]);
                    }

                    if (StockQuantity::parse((string) $ingredient->current_stock) === null) {
                        throw ValidationException::withMessages([
                            'items' => ['Saldo sistem salah satu bahan baku tidak valid.'],
                        ]);
                    }
                }

                $opname = StockOpname::create([
                    'opname_number' => 'OPN-' . Str::upper((string) Str::ulid()),
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'status' => 'DRAFT',
                    'created_by' => $actor->id,
                    'notes' => $notes,
                    'counted_at' => $countedAt,
                ]);

                foreach ($preparedItems as $line) {
                    /** @var Ingredient $ingredient */
                    $ingredient = $ingredients->get($line['ingredient_id']);
                    $systemMilli = StockQuantity::parse((string) $ingredient->current_stock);
                    $countedMilli = $line['counted_milli'];
                    $differenceMilli = $countedMilli - $systemMilli;

                    StockOpnameItem::create([
                        'stock_opname_id' => $opname->id,
                        'ingredient_id' => $ingredient->id,
                        'ingredient_name_snapshot' => $ingredient->name,
                        'unit_snapshot' => $ingredient->unit,
                        'system_quantity' => StockQuantity::format($systemMilli),
                        'counted_quantity' => StockQuantity::format($countedMilli),
                        'difference_quantity' => $this->formatSignedQuantity($differenceMilli),
                    ]);
                }

                AuditLog::create([
                    'user_id' => $actor->id,
                    'action' => 'CREATE_STOCK_OPNAME',
                    'entity_type' => 'STOCK_OPNAME',
                    'entity_id' => $opname->id,
                    'metadata' => [
                        'opname_number' => $opname->opname_number,
                        'items_count' => count($preparedItems),
                        'status' => 'DRAFT',
                    ],
                    'created_at' => now(),
                ]);

                return $this->loadOpname($opname->id);
            }, 3);
        } catch (QueryException $exception) {
            // The idempotency fallback reads an existing opname after the
            // failed transaction; permission may have changed in the meantime.
            $this->authorizeInventoryPermission($request, 'inventory.stock.manage');

            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if (!in_array($sqlState, ['23000', '23505'], true)) {
                throw $exception;
            }

            $existing = StockOpname::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if (!$existing) {
                throw $exception;
            }

            if (!hash_equals($existing->request_hash, $requestHash)) {
                abort(409, 'Idempotency key sudah digunakan untuk stock opname yang berbeda.');
            }

            $opname = $this->loadOpname($existing->id);
        }

        return response()->json([
            'message' => 'Draft stock opname berhasil dibuat. Saldo stok belum diubah.',
            'data' => $this->opnamePayload($opname, true),
        ], 201);
    }

    public function finalize(Request $request, int $id): JsonResponse
    {
        $this->authorizeInventoryPermission($request, 'inventory.stock.manage');
        $actorId = (int) $request->user()->id;

        $opname = DB::transaction(function () use ($actorId, $id): StockOpname {
            $actor = $this->lockAuthorizedActor($actorId);

            $opname = StockOpname::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if ($opname->status === 'FINALIZED') {
                return $this->loadOpname($opname->id);
            }

            if ($opname->status !== 'DRAFT') {
                throw ValidationException::withMessages([
                    'status' => ['Hanya draft stock opname yang dapat difinalisasi.'],
                ]);
            }

            $items = StockOpnameItem::query()
                ->where('stock_opname_id', $opname->id)
                ->orderBy('ingredient_id')
                ->get();

            $ingredientIds = $items->pluck('ingredient_id')->all();
            $ingredients = Ingredient::query()
                ->whereIn('id', $ingredientIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($ingredients->count() !== count($ingredientIds)) {
                abort(409, 'Bahan baku berubah atau tidak lagi tersedia. Batalkan dan buat stock opname baru.');
            }

            $adjustedCount = 0;
            $costBasisInvalidations = [];

            foreach ($items as $item) {
                /** @var Ingredient|null $ingredient */
                $ingredient = $ingredients->get($item->ingredient_id);

                if (!$ingredient || !$ingredient->is_active) {
                    abort(409, 'Bahan baku nonaktif atau tidak tersedia. Stock opname tidak dapat difinalisasi.');
                }

                if ($ingredient->unit !== $item->unit_snapshot) {
                    abort(409, 'Satuan bahan baku berubah sejak draft dibuat. Batalkan draft dan lakukan hitung ulang.');
                }

                $currentMilli = StockQuantity::parse((string) $ingredient->current_stock);
                $snapshotMilli = StockQuantity::parse((string) $item->system_quantity);
                $countedMilli = StockQuantity::parse((string) $item->counted_quantity);

                if (
                    $currentMilli === null
                    || $snapshotMilli === null
                    || $countedMilli === null
                    || $currentMilli !== $snapshotMilli
                ) {
                    abort(409, 'Saldo stok berubah sejak draft dibuat. Batalkan draft dan lakukan hitung ulang.');
                }

                $differenceMilli = $countedMilli - $currentMilli;

                if ($differenceMilli !== 0) {
                    $movement = StockMovement::create([
                        'ingredient_id' => $ingredient->id,
                        'user_id' => $actor->id,
                        'type' => 'ADJUSTMENT',
                        'quantity' => StockQuantity::format($countedMilli),
                        'stock_before' => StockQuantity::format($currentMilli),
                        'stock_after' => StockQuantity::format($countedMilli),
                        'reason' => 'Stock opname ' . $opname->opname_number
                            . ' — ' . $item->ingredient_name_snapshot,
                        'movement_at' => now(),
                    ]);

                    // A positive stock-opname variance has no verified acquisition
                    // price. Invalidate an existing average cost rather than valuing
                    // the newly discovered stock at an unsupported historical cost.
                    $costBasisBefore = $ingredient->average_unit_cost;
                    $costBasisInvalidated = $differenceMilli > 0
                        && $costBasisBefore !== null;

                    $ingredient->update([
                        'current_stock' => StockQuantity::format($countedMilli),
                        ...($costBasisInvalidated ? ['average_unit_cost' => null] : []),
                    ]);

                    if ($costBasisInvalidated) {
                        $costBasisInvalidations[] = [
                            'ingredient_id' => $ingredient->id,
                            'cost_basis_before' => $costBasisBefore,
                            'cost_basis_after' => null,
                            'difference_quantity' => $this->formatSignedQuantity($differenceMilli),
                        ];
                    }

                    $item->update([
                        'stock_movement_id' => $movement->id,
                        'difference_quantity' => $this->formatSignedQuantity($differenceMilli),
                    ]);

                    $adjustedCount++;
                }
            }

            $opname->update([
                'status' => 'FINALIZED',
                'finalized_at' => now(),
            ]);

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'FINALIZE_STOCK_OPNAME',
                'entity_type' => 'STOCK_OPNAME',
                'entity_id' => $opname->id,
                'metadata' => [
                    'opname_number' => $opname->opname_number,
                    'items_count' => $items->count(),
                    'adjusted_count' => $adjustedCount,
                    'cost_basis_invalidated_count' => count($costBasisInvalidations),
                    'cost_basis_invalidations' => $costBasisInvalidations,
                    'status' => 'FINALIZED',
                ],
                'created_at' => now(),
            ]);

            return $this->loadOpname($opname->id);
        }, 3);

        return response()->json([
            'message' => 'Stock opname berhasil difinalisasi dan selisih stok telah dicatat.',
            'data' => $this->opnamePayload($opname, true),
        ]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->authorizeInventoryPermission($request, 'inventory.stock.manage');
        $actorId = (int) $request->user()->id;

        $opname = DB::transaction(function () use ($actorId, $id): StockOpname {
            $actor = $this->lockAuthorizedActor($actorId);

            $opname = StockOpname::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if ($opname->status === 'CANCELLED') {
                return $this->loadOpname($opname->id);
            }

            if ($opname->status !== 'DRAFT') {
                throw ValidationException::withMessages([
                    'status' => ['Stock opname yang sudah difinalisasi tidak dapat dibatalkan.'],
                ]);
            }

            $opname->update([
                'status' => 'CANCELLED',
                'cancelled_at' => now(),
            ]);

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'CANCEL_STOCK_OPNAME',
                'entity_type' => 'STOCK_OPNAME',
                'entity_id' => $opname->id,
                'metadata' => [
                    'opname_number' => $opname->opname_number,
                    'status' => 'CANCELLED',
                ],
                'created_at' => now(),
            ]);

            return $this->loadOpname($opname->id);
        }, 3);

        return response()->json([
            'message' => 'Draft stock opname dibatalkan. Saldo stok tidak berubah.',
            'data' => $this->opnamePayload($opname, true),
        ]);
    }

    private function lockAuthorizedActor(int $actorId): User
    {
        $actor = User::query()
            ->with('role')
            ->lockForUpdate()
            ->findOrFail($actorId);

        if (!$actor->hasPermission('inventory.stock.manage')) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengelola stock opname.'
            );
        }

        return $actor;
    }

    private function authorizeInventoryPermission(
        Request $request,
        string $permission
    ): void {
        $actorId = (int) $request->user()->id;

        $authorized = DB::transaction(function () use ($actorId, $permission): bool {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            return $actor->hasPermission($permission);
        });

        if (!$authorized) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengakses stock opname.'
            );
        }
    }

    private function loadOpname(int $id): StockOpname
    {
        return StockOpname::query()
            ->with([
                'creator:id,name',
                'items.stockMovement:id,type,quantity,stock_before,stock_after,movement_at',
            ])
            ->withCount('items')
            ->findOrFail($id);
    }

    private function opnamePayload(
        StockOpname $opname,
        bool $includeItems = false
    ): array {
        $payload = [
            'id' => $opname->id,
            'opname_number' => $opname->opname_number,
            'status' => $opname->status,
            'notes' => $opname->notes,
            'counted_at' => $opname->counted_at?->toIso8601String(),
            'finalized_at' => $opname->finalized_at?->toIso8601String(),
            'cancelled_at' => $opname->cancelled_at?->toIso8601String(),
            'created_by' => $opname->relationLoaded('creator') && $opname->creator
                ? [
                    'id' => $opname->creator->id,
                    'name' => $opname->creator->name,
                ]
                : null,
            'items_count' => (int) ($opname->items_count ?? 0),
            'adjusted_count' => $opname->relationLoaded('items')
                ? $opname->items->whereNotNull('stock_movement_id')->count()
                : (int) ($opname->adjusted_count ?? 0),
        ];

        if ($includeItems && $opname->relationLoaded('items')) {
            $payload['items'] = $opname->items->map(
                function (StockOpnameItem $item): array {
                    return [
                        'id' => $item->id,
                        'ingredient_id' => $item->ingredient_id,
                        'ingredient_name' => $item->ingredient_name_snapshot,
                        'unit' => $item->unit_snapshot,
                        'system_quantity' => $item->system_quantity,
                        'counted_quantity' => $item->counted_quantity,
                        'difference_quantity' => $item->difference_quantity,
                        'stock_movement' => $item->relationLoaded('stockMovement')
                            && $item->stockMovement
                                ? [
                                    'id' => $item->stockMovement->id,
                                    'type' => $item->stockMovement->type,
                                    'quantity' => $item->stockMovement->quantity,
                                    'stock_before' => $item->stockMovement->stock_before,
                                    'stock_after' => $item->stockMovement->stock_after,
                                    'movement_at' => $item->stockMovement->movement_at,
                                ]
                                : null,
                    ];
                }
            )->values()->all();
        }

        return $payload;
    }

    private function formatSignedQuantity(int $milli): string
    {
        $sign = $milli < 0 ? '-' : '';
        $absolute = abs($milli);

        return $sign . StockQuantity::format($absolute);
    }
}
