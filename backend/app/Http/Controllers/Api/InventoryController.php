<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    /**
     * Ringkasan dan daftar bahan baku.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
            'stock' => ['nullable', Rule::in(['low', 'normal', 'all'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Ingredient::query()
            ->when(
                !empty($validated['search']),
                fn ($builder) => $builder->whereLike('name', '%' . $validated['search'] . '%')
            )
            ->when(
                ($validated['status'] ?? 'active') !== 'all',
                fn ($builder) => $builder->where(
                    'is_active',
                    ($validated['status'] ?? 'active') === 'active'
                )
            )
            ->when(
                ($validated['stock'] ?? 'all') === 'low',
                fn ($builder) => $builder->whereColumn(
                    'current_stock',
                    '<=',
                    'minimum_stock'
                )
            )
            ->when(
                ($validated['stock'] ?? 'all') === 'normal',
                fn ($builder) => $builder->whereColumn(
                    'current_stock',
                    '>',
                    'minimum_stock'
                )
            )
            ->orderBy('name');

        $ingredients = $query
            ->paginate($validated['per_page'] ?? 15)
            ->withQueryString();

        $ingredients->setCollection(
            $ingredients->getCollection()->map(
                fn (Ingredient $ingredient) => $this->ingredientPayload($ingredient)
            )
        );

        $summary = [
            'total' => Ingredient::where('is_active', true)->count(),
            'low_stock' => Ingredient::where('is_active', true)
                ->whereColumn('current_stock', '<=', 'minimum_stock')
                ->count(),
            'out_of_stock' => Ingredient::where('is_active', true)
                ->where('current_stock', '<=', 0)
                ->count(),
            'inactive' => Ingredient::where('is_active', false)->count(),
        ];

        return response()->json([
            'message' => 'Data inventaris berhasil diambil.',
            'summary' => $summary,
            'data' => $ingredients,
        ]);
    }

    /**
     * Menambahkan bahan baku.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150', 'unique:ingredients,name'],
            'unit' => ['required', 'string', 'max:30'],
            'current_stock' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:99999999999.999'],
            'minimum_stock' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:99999999999.999'],
        ]);

        // Creating master data and recording an opening stock balance are
        // separate capabilities. A master-data manager may create an empty
        // ingredient, but a positive opening balance requires stock permission.
        $initialStock = (string) ($validated['current_stock'] ?? '0.000');

        $ingredient = DB::transaction(function () use ($validated, $request, $initialStock) {
            // Serialize opening-stock authorization with permission updates.
            // UserPermissionController locks this same user row before changing grants.
            $actor = $request->user()->newQuery()
                ->lockForUpdate()
                ->findOrFail($request->user()->id);

            if (
                $this->toMilliUnits($initialStock) > 0 &&
                !$actor->hasPermission('inventory.stock.manage')
            ) {
                abort(response()->json([
                    'message' => 'Kamu tidak memiliki izin untuk mencatat stok awal.',
                    'required_permission' => 'inventory.stock.manage',
                ], 403));
            }

            $ingredient = Ingredient::create([
                'name' => trim($validated['name']),
                'unit' => trim($validated['unit']),
                'current_stock' => $validated['current_stock'] ?? 0,
                'minimum_stock' => $validated['minimum_stock'],
                'is_active' => true,
            ]);

            $initialStock = (string) ($validated['current_stock'] ?? '0.000');

            if ($this->toMilliUnits($initialStock) > 0) {
                StockMovement::create([
                    'ingredient_id' => $ingredient->id,
                    'user_id' => $request->user()->id,
                    'type' => 'IN',
                    'quantity' => $initialStock,
                    'stock_before' => '0.000',
                    'stock_after' => $ingredient->current_stock,
                    'reason' => 'Stok awal bahan baku',
                    'movement_at' => now(),
                ]);
            }

            $this->writeInventoryAudit(
                $request,
                'CREATE_INGREDIENT',
                $ingredient,
                ['after' => $this->ingredientSnapshot($ingredient)]
            );

            return $ingredient;
        });

        return response()->json([
            'message' => 'Bahan baku berhasil ditambahkan.',
            'data' => $this->ingredientPayload($ingredient->refresh()),
        ], 201);
    }

    /**
     * Memperbarui informasi bahan baku.
     * Perubahan stok hanya boleh melalui endpoint pergerakan stok.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $ingredient = Ingredient::findOrFail($id);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:150',
                Rule::unique('ingredients', 'name')->ignore($ingredient->id),
            ],
            'unit' => ['required', 'string', 'max:30'],
            'minimum_stock' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:99999999999.999'],
            'is_active' => ['required', 'boolean'],
        ]);

        $ingredient = DB::transaction(function () use ($id, $validated, $request) {
            $ingredient = Ingredient::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $before = $this->ingredientSnapshot($ingredient);

            $ingredient->update([
                'name' => trim($validated['name']),
                'unit' => trim($validated['unit']),
                'minimum_stock' => $validated['minimum_stock'],
                'is_active' => $validated['is_active'],
            ]);

            $ingredient->refresh();

            $this->writeInventoryAudit(
                $request,
                'UPDATE_INGREDIENT',
                $ingredient,
                [
                    'before' => $before,
                    'after' => $this->ingredientSnapshot($ingredient),
                ]
            );

            return $ingredient;
        });

        return response()->json([
            'message' => 'Informasi bahan baku berhasil diperbarui.',
            'data' => $this->ingredientPayload($ingredient),
        ]);
    }

    /**
     * Menonaktifkan bahan baku.
     * Bahan tidak dihapus agar riwayat stok tetap aman.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        DB::transaction(function () use ($id, $request) {
            $ingredient = Ingredient::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $before = $this->ingredientSnapshot($ingredient);

            $ingredient->update([
                'is_active' => false,
            ]);

            $this->writeInventoryAudit(
                $request,
                'DEACTIVATE_INGREDIENT',
                $ingredient,
                [
                    'before' => $before,
                    'after' => $this->ingredientSnapshot($ingredient),
                ]
            );
        });

        return response()->json([
            'message' => 'Bahan baku berhasil dinonaktifkan.',
        ]);
    }

    /**
     * Mencatat stok masuk, keluar, atau penyesuaian.
     *
     * type:
     * IN        = stok masuk
     * OUT       = stok keluar
     * ADJUSTMENT = penyesuaian ke jumlah stok akhir
     */
    public function move(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(['IN', 'OUT', 'ADJUSTMENT'])],
            'quantity' => [
                'required',
                'numeric',
                'decimal:0,3',
                Rule::when(
                    $request->input('type') === 'ADJUSTMENT',
                    ['min:0'],
                    ['gt:0']
                ),
                'max:99999999999.999',
            ],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        Validator::make(
            ['idempotency_key' => $request->header('Idempotency-Key')],
            ['idempotency_key' => ['required', 'uuid']]
        )->validate();

        $idempotencyKey = strtolower((string) $request->header('Idempotency-Key'));
        $userId = $request->user()->id;
        $requestHash = hash(
            'sha256',
            json_encode([
                'ingredient_id' => $id,
                'payload' => $validated,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
        );

        try {
            $movement = DB::transaction(function () use (
                $validated,
                $id,
                $request,
                $idempotencyKey,
                $requestHash,
                $userId
            ) {
                DB::table('stock_movement_idempotency_keys')->insert([
                    'user_id' => $userId,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'stock_movement_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $ingredient = Ingredient::query()
                    ->lockForUpdate()
                    ->findOrFail($id);

                if (!$ingredient->is_active) {
                    abort(422, 'Bahan baku tidak aktif.');
                }

                // Integer thousandths keep DECIMAL(14,3) calculations exact.
                $beforeMilli = $this->toMilliUnits($ingredient->current_stock);
                $quantityMilli = $this->toMilliUnits($validated['quantity']);

                if ($validated['type'] === 'IN') {
                    $afterMilli = $beforeMilli + $quantityMilli;
                } elseif ($validated['type'] === 'OUT') {
                    if ($quantityMilli > $beforeMilli) {
                        abort(422, 'Stok tidak mencukupi untuk pengeluaran ini.');
                    }

                    $afterMilli = $beforeMilli - $quantityMilli;
                } else {
                    // ADJUSTMENT quantity represents the physically counted final stock.
                    $afterMilli = $quantityMilli;
                }

                if ($afterMilli > 99999999999999) {
                    abort(422, 'Jumlah stok melebihi kapasitas penyimpanan.');
                }

                $before = $this->fromMilliUnits($beforeMilli);
                $quantity = $this->fromMilliUnits($quantityMilli);
                $after = $this->fromMilliUnits($afterMilli);

                $ingredient->update([
                    'current_stock' => $after,
                ]);

                $movement = StockMovement::create([
                    'ingredient_id' => $ingredient->id,
                    'user_id' => $userId,
                    'type' => $validated['type'],
                    'quantity' => $quantity,
                    'stock_before' => $before,
                    'stock_after' => $after,
                    'reason' => trim($validated['reason']),
                    'movement_at' => now(),
                ]);

                AuditLog::create([
                    'user_id' => $userId,
                    'action' => 'RECORD_STOCK_MOVEMENT',
                    'entity_type' => 'STOCK_MOVEMENT',
                    'entity_id' => $movement->id,
                    'metadata' => [
                        'ingredient_id' => $ingredient->id,
                        'type' => $validated['type'],
                        'quantity' => $quantity,
                        'stock_before' => $before,
                        'stock_after' => $after,
                        'reason' => trim($validated['reason']),
                    ],
                    'created_at' => now(),
                ]);

                DB::table('stock_movement_idempotency_keys')
                    ->where('user_id', $userId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->update([
                        'stock_movement_id' => $movement->id,
                        'updated_at' => now(),
                    ]);

                return $movement;
            });
        } catch (QueryException $exception) {
            $record = DB::table('stock_movement_idempotency_keys')
                ->where('user_id', $userId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if (!$record) {
                throw $exception;
            }

            if (!hash_equals((string) $record->request_hash, $requestHash)) {
                return response()->json([
                    'message' => 'Idempotency key sudah digunakan untuk pergerakan stok yang berbeda.',
                    'code' => 'IDEMPOTENCY_KEY_PAYLOAD_MISMATCH',
                ], 409);
            }

            if (!$record->stock_movement_id) {
                return response()->json([
                    'message' => 'Pergerakan stok dengan key ini belum memiliki hasil yang dapat diputar ulang.',
                    'code' => 'IDEMPOTENCY_RESULT_UNAVAILABLE',
                ], 409);
            }

            $movement = StockMovement::query()
                ->with(['ingredient:id,name,unit', 'user:id,name'])
                ->findOrFail($record->stock_movement_id);

            return response()->json([
                'message' => 'Pergerakan stok berhasil dicatat.',
                'data' => $this->stockMovementPayload($movement),
            ], 201)->header('Idempotency-Replayed', 'true');
        }

        return response()->json([
            'message' => 'Pergerakan stok berhasil dicatat.',
            'data' => $this->stockMovementPayload($movement->load([
                'ingredient:id,name,unit',
                'user:id,name',
            ])),
        ], 201)->header('Idempotency-Replayed', 'false');
    }

    /**
     * Explicit public contract for stock movement responses.
     */
    private function stockMovementPayload(StockMovement $movement): array
    {
        return [
            'id' => $movement->id,
            'type' => $movement->type,
            'quantity' => $movement->quantity,
            'stock_before' => $movement->stock_before,
            'stock_after' => $movement->stock_after,
            'reason' => $movement->reason,
            'movement_at' => $movement->movement_at?->toISOString(),
            'created_at' => $movement->created_at?->toISOString(),
            'ingredient' => $movement->relationLoaded('ingredient') && $movement->ingredient ? [
                'id' => $movement->ingredient->id,
                'name' => $movement->ingredient->name,
                'unit' => $movement->ingredient->unit,
            ] : null,
            'user' => $movement->relationLoaded('user') && $movement->user ? [
                'id' => $movement->user->id,
                'name' => $movement->user->name,
            ] : null,
        ];
    }

    /**
     * Stable public contract for ingredient master-data responses.
     */
    private function ingredientPayload(Ingredient $ingredient): array
    {
        return [
            'id' => $ingredient->id,
            'name' => $ingredient->name,
            'unit' => $ingredient->unit,
            'current_stock' => $ingredient->current_stock,
            'minimum_stock' => $ingredient->minimum_stock,
            'is_active' => $ingredient->is_active,
            'created_at' => $ingredient->created_at?->toISOString(),
            'updated_at' => $ingredient->updated_at?->toISOString(),
        ];
    }

    private function toMilliUnits(string|int|float $value): int
    {
        $value = (string) $value;

        if (!preg_match('/^(\d+)(?:\.(\d{1,3}))?$/D', $value, $matches)) {
            throw new \InvalidArgumentException('Invalid decimal stock value.');
        }

        $whole = (int) $matches[1];
        $fraction = (int) str_pad($matches[2] ?? '', 3, '0');

        return ($whole * 1000) + $fraction;
    }

    private function fromMilliUnits(int $value): string
    {
        return intdiv($value, 1000) . '.' . str_pad(
            (string) ($value % 1000),
            3,
            '0',
            STR_PAD_LEFT
        );
    }

    private function ingredientSnapshot(Ingredient $ingredient): array
    {
        return [
            'name' => $ingredient->name,
            'unit' => $ingredient->unit,
            'current_stock' => $ingredient->current_stock,
            'minimum_stock' => $ingredient->minimum_stock,
            'is_active' => $ingredient->is_active,
        ];
    }

    private function writeInventoryAudit(
        Request $request,
        string $action,
        Ingredient $ingredient,
        array $metadata
    ): void {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'entity_type' => 'INGREDIENT',
            'entity_id' => $ingredient->id,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }

    /**
     * Riwayat pergerakan stok.
     */
    public function movements(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ingredient_id' => ['nullable', 'integer', 'exists:ingredients,id'],
            'type' => ['nullable', Rule::in(['IN', 'OUT', 'ADJUSTMENT'])],
            'search' => ['nullable', 'string', 'max:150'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $movements = StockMovement::query()
            ->with([
                'ingredient:id,name,unit',
                'user:id,name',
            ])
            ->when(
                !empty($validated['ingredient_id']),
                fn ($query) => $query->where(
                    'ingredient_id',
                    $validated['ingredient_id']
                )
            )
            ->when(
                !empty($validated['type']),
                fn ($query) => $query->where('type', $validated['type'])
            )
            ->when(
                !empty($validated['search']),
                function ($query) use ($validated) {
                    $search = $validated['search'];

                    $query->whereHas(
                        'ingredient',
                        fn ($ingredientQuery) => $ingredientQuery->whereLike(
                            'name',
                            '%' . $search . '%'
                        )
                    );
                }
            )
            ->when(
                !empty($validated['from']),
                fn ($query) => $query->whereDate(
                    'movement_at',
                    '>=',
                    $validated['from']
                )
            )
            ->when(
                !empty($validated['to']),
                fn ($query) => $query->whereDate(
                    'movement_at',
                    '<=',
                    $validated['to']
                )
            )
            ->latest('movement_at')
            ->paginate($validated['per_page'] ?? 15)
            ->withQueryString();

        $movements->setCollection(
            $movements->getCollection()->map(fn (StockMovement $movement) => $this->stockMovementPayload($movement))
        );

        return response()->json([
            'message' => 'Riwayat pergerakan stok berhasil diambil.',
            'data' => $movements,
        ]);
    }
}