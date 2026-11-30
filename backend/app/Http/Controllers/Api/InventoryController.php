<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\StockQuantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InventoryController extends Controller
{
    /**
     * Menampilkan ringkasan dan daftar bahan baku.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeInventoryPermission($request, 'inventory.view');

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => [
                'nullable',
                Rule::in(['active', 'inactive', 'all']),
            ],
            'stock' => [
                'nullable',
                Rule::in(['low', 'normal', 'all']),
            ],
            'per_page' => [
                'nullable',
                'integer',
                'min:1',
                'max:100',
            ],
        ]);

        $query = Ingredient::query()
            ->when(
                !empty($validated['search']),
                fn ($builder) => $builder->whereRaw(
                    'LOWER(name) LIKE ?',
                    ['%' . mb_strtolower($validated['search']) . '%']
                )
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
        $this->authorizeInventoryPermission($request, 'inventory.manage');

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:150',
                'unique:ingredients,name',
            ],
            'unit' => [
                'required',
                'string',
                'max:30',
            ],
            'current_stock' => [
                'nullable',
                'numeric',
                'min:0',
                function ($attribute, $value, $fail) {
                    if (!$this->isValidStockValue($value)) {
                        $fail(
                            'Stok harus memiliki maksimal 11 digit sebelum koma '
                            . 'dan 3 digit sesudah koma.'
                        );
                    }
                },
            ],
            'minimum_stock' => [
                'required',
                'numeric',
                'min:0',
                function ($attribute, $value, $fail) {
                    if (!$this->isValidStockValue($value)) {
                        $fail(
                            'Minimum stok harus memiliki maksimal 11 digit '
                            . 'sebelum koma dan 3 digit sesudah koma.'
                        );
                    }
                },
            ],
        ]);

        $ingredient = DB::transaction(function () use (
            $validated,
            $request
        ) {
            $this->assertInventoryPermissionInTransaction($request, 'inventory.manage');

            $initialStock = $this->toMilliUnits(
                $validated['current_stock'] ?? '0'
            );

            $minimumStock = $this->toMilliUnits(
                $validated['minimum_stock']
            );

            $ingredient = Ingredient::create([
                'name' => trim($validated['name']),
                'unit' => trim($validated['unit']),
                'current_stock' => $this->formatMilliUnits($initialStock),
                'minimum_stock' => $this->formatMilliUnits($minimumStock),
                'is_active' => true,
            ]);

            if ($initialStock > 0) {
                StockMovement::create([
                    'ingredient_id' => $ingredient->id,
                    'user_id' => $request->user()->id,
                    'type' => 'IN',
                    'quantity' => $this->formatMilliUnits($initialStock),
                    'stock_before' => '0.000',
                    'stock_after' => $this->formatMilliUnits($initialStock),
                    'reason' => 'Stok awal bahan baku',
                    'movement_at' => now(),
                ]);
            }

            $this->writeAuditLog(
                $request,
                'CREATE_INGREDIENT',
                $ingredient,
                [
                    'after' => $this->ingredientSnapshot($ingredient),
                ]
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
     * Perubahan stok hanya melalui endpoint pergerakan stok.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->authorizeInventoryPermission($request, 'inventory.manage');

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:150',
                Rule::unique('ingredients', 'name')->ignore($id),
            ],
            'unit' => [
                'required',
                'string',
                'max:30',
            ],
            'minimum_stock' => [
                'required',
                'numeric',
                'min:0',
                function ($attribute, $value, $fail) {
                    if (!$this->isValidStockValue($value)) {
                        $fail(
                            'Minimum stok harus memiliki maksimal 11 digit '
                            . 'sebelum koma dan 3 digit sesudah koma.'
                        );
                    }
                },
            ],
            'is_active' => [
                'required',
                'boolean',
            ],
        ]);

        $ingredient = DB::transaction(function () use (
            $validated,
            $request,
            $id
        ) {
            $this->assertInventoryPermissionInTransaction($request, 'inventory.manage');

            $ingredient = Ingredient::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $requestedUnit = trim($validated['unit']);
            $hasStockHistory = $ingredient->stockMovements()->exists()
                || $this->toMilliUnits($ingredient->current_stock) > 0
                || $this->toMilliUnits($ingredient->minimum_stock) > 0;

            if ($requestedUnit !== $ingredient->unit && $hasStockHistory) {
                throw ValidationException::withMessages([
                    'unit' => [
                        'Satuan tidak dapat diubah setelah stok, batas minimum, atau riwayat pergerakan dikonfigurasi. Buat bahan baku baru untuk satuan berbeda.',
                    ],
                ]);
            }

            $before = $this->ingredientSnapshot($ingredient);

            $ingredient->update([
                'name' => trim($validated['name']),
                'unit' => $requestedUnit,
                'minimum_stock' => $this->formatMilliUnits(
                    $this->toMilliUnits($validated['minimum_stock'])
                ),
                'is_active' => $validated['is_active'],
            ]);

            $ingredient->refresh();

            $this->writeAuditLog(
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
     * Menonaktifkan bahan baku tanpa menghapus riwayatnya.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->authorizeInventoryPermission($request, 'inventory.manage');

        DB::transaction(function () use ($request, $id) {
            $this->assertInventoryPermissionInTransaction($request, 'inventory.manage');

            $ingredient = Ingredient::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (!$ingredient->is_active) {
                return;
            }

            $before = $this->ingredientSnapshot($ingredient);

            $ingredient->update([
                'is_active' => false,
            ]);

            $ingredient->refresh();

            $this->writeAuditLog(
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
     * IN         = stok masuk.
     * OUT        = stok keluar.
     * ADJUSTMENT = quantity menjadi stok akhir hasil hitung fisik.
     */
    public function move(Request $request, int $id): JsonResponse
    {
        $this->authorizeInventoryPermission($request, 'inventory.stock.manage');

        $validated = $request->validate([
            'type' => [
                'required',
                Rule::in(['IN', 'OUT', 'ADJUSTMENT']),
            ],
            'quantity' => [
                'required',
                'numeric',
                'min:0',
                function ($attribute, $value, $fail) use ($request) {
                    if (!$this->isValidStockValue($value)) {
                        $fail(
                            'Jumlah stok harus memiliki maksimal 11 digit '
                            . 'sebelum koma dan 3 digit sesudah koma.'
                        );

                        return;
                    }

                    if (
                        $request->input('type') !== 'ADJUSTMENT'
                        && $this->toMilliUnits($value) <= 0
                    ) {
                        $fail(
                            'Jumlah stok masuk atau keluar harus lebih besar dari nol.'
                        );
                    }
                },
            ],
            'reason' => [
                'required',
                'string',
                'max:2000',
            ],
        ]);

        $movement = DB::transaction(function () use (
            $validated,
            $id,
            $request
        ) {
            $this->assertInventoryPermissionInTransaction($request, 'inventory.stock.manage');

            $ingredient = Ingredient::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (!$ingredient->is_active) {
                throw ValidationException::withMessages([
                    'ingredient' => [
                        'Bahan baku tidak aktif.',
                    ],
                ]);
            }

            $before = $this->toMilliUnits(
                $ingredient->current_stock
            );

            $quantity = $this->toMilliUnits(
                $validated['quantity']
            );

            if ($validated['type'] === 'IN') {
                if (
                    $quantity >
                    StockQuantity::MAX_MILLI - $before
                ) {
                    throw ValidationException::withMessages([
                        'quantity' => [
                            'Stok akhir melebihi kapasitas database.',
                        ],
                    ]);
                }

                $after = $before + $quantity;
            } elseif ($validated['type'] === 'OUT') {
                if ($quantity > $before) {
                    throw ValidationException::withMessages([
                        'quantity' => [
                            'Stok tidak mencukupi untuk pengeluaran ini.',
                        ],
                    ]);
                }

                $after = $before - $quantity;
            } else {
                // Quantity pada ADJUSTMENT adalah stok akhir.
                $after = $quantity;
            }

            if (
                $after < 0 ||
                $after > StockQuantity::MAX_MILLI
            ) {
                throw ValidationException::withMessages([
                    'quantity' => [
                        'Hasil pergerakan stok berada di luar kapasitas database.',
                    ],
                ]);
            }

            $beforeFormatted = $this->formatMilliUnits($before);
            $afterFormatted = $this->formatMilliUnits($after);
            $quantityFormatted = $this->formatMilliUnits($quantity);

            $ingredient->update([
                'current_stock' => $afterFormatted,
            ]);

            return StockMovement::create([
                'ingredient_id' => $ingredient->id,
                'user_id' => $request->user()->id,
                'type' => $validated['type'],
                'quantity' => $quantityFormatted,
                'stock_before' => $beforeFormatted,
                'stock_after' => $afterFormatted,
                'reason' => trim($validated['reason']),
                'movement_at' => now(),
            ]);
        });

        return response()->json([
            'message' => 'Pergerakan stok berhasil dicatat.',
            'data' => $this->movementPayload($movement->load([
                'ingredient:id,name,unit',
                'user:id,name',
            ])),
        ], 201);
    }

    /**
     * Menampilkan riwayat pergerakan stok.
     */
    public function movements(Request $request): JsonResponse
    {
        $this->authorizeInventoryPermission($request, 'inventory.view');

        $validated = $request->validate([
            'ingredient_id' => [
                'nullable',
                'integer',
                'exists:ingredients,id',
            ],
            'type' => [
                'nullable',
                Rule::in(['IN', 'OUT', 'ADJUSTMENT']),
            ],
            'search' => [
                'nullable',
                'string',
                'max:150',
            ],
            'from' => [
                'nullable',
                'date',
            ],
            'to' => [
                'nullable',
                'date',
                'after_or_equal:from',
            ],
            'per_page' => [
                'nullable',
                'integer',
                'min:1',
                'max:100',
            ],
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
                fn ($query) => $query->where(
                    'type',
                    $validated['type']
                )
            )
            ->when(
                !empty($validated['search']),
                function ($query) use ($validated) {
                    $search = $validated['search'];

                    $query->whereHas(
                        'ingredient',
                        fn ($ingredientQuery) => $ingredientQuery->whereRaw(
                            'LOWER(name) LIKE ?',
                            ['%' . mb_strtolower($search) . '%']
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
            $movements->getCollection()->map(
                fn (StockMovement $movement) => $this->movementPayload($movement)
            )
        );

        return response()->json([
            'message' => 'Riwayat pergerakan stok berhasil diambil.',
            'data' => $movements,
        ]);
    }

    /**
     * Memastikan angka sesuai kapasitas DECIMAL(14,3).
     */
    private function isValidStockValue(mixed $value): bool
    {
        return StockQuantity::parse($value) !== null;
    }

    /**
     * Mengubah angka desimal menjadi satuan 0,001.
     */
    private function toMilliUnits(mixed $value): int
    {
        $parsed = StockQuantity::parse($value);

        if ($parsed === null) {
            throw ValidationException::withMessages([
                'quantity' => [
                    'Format angka stok tidak valid.',
                ],
            ]);
        }

        return $parsed;
    }

    /**
     * Mengubah satuan 0,001 menjadi format desimal database.
     */
    private function formatMilliUnits(int $value): string
    {
        return StockQuantity::format($value);
    }

    /**
     * Snapshot informasi bahan untuk audit log.
     */
    private function ingredientSnapshot(Ingredient $ingredient): array
    {
        return [
            'id' => $ingredient->id,
            'name' => $ingredient->name,
            'unit' => $ingredient->unit,
            'current_stock' => $ingredient->current_stock,
            'minimum_stock' => $ingredient->minimum_stock,
            'is_active' => $ingredient->is_active,
        ];
    }

    /**
     * Mencatat aktivitas ke audit log.
     */
    private function writeAuditLog(
        Request $request,
        string $action,
        Ingredient $ingredient,
        array $metadata = []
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
     * Memastikan permission tetap berlaku sampai operasi tulis selesai.
     * Pemanggil wajib berada di dalam DB::transaction().
     */
    private function assertInventoryPermissionInTransaction(
        Request $request,
        string $permission
    ): void {
        $actor = User::query()
            ->with('role')
            ->lockForUpdate()
            ->findOrFail($request->user()->id);

        if (!$actor->hasPermission($permission)) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengakses inventaris.'
            );
        }
    }

    /**
     * Revalidasi permission inventaris dari identitas user di database.
     */
    private function authorizeInventoryPermission(
        Request $request,
        string $permission
    ): void {
        $actorId = (int) $request->user()->id;

        $authorized = DB::transaction(function () use (
            $actorId,
            $permission
        ): bool {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            return $actor->hasPermission($permission);
        });

        if (!$authorized) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengakses inventaris.'
            );
        }
    }

    /**
     * Stable API contract for ingredient records.
     */
    private function ingredientPayload(Ingredient $ingredient): array
    {
        return [
            'id' => $ingredient->id,
            'name' => $ingredient->name,
            'unit' => $ingredient->unit,
            'current_stock' => $ingredient->current_stock,
            'minimum_stock' => $ingredient->minimum_stock,
            'is_active' => (bool) $ingredient->is_active,
        ];
    }

    /**
     * Stable API contract for stock movement history.
     */
    private function movementPayload(StockMovement $movement): array
    {
        return [
            'id' => $movement->id,
            'type' => $movement->type,
            'quantity' => $movement->quantity,
            'stock_before' => $movement->stock_before,
            'stock_after' => $movement->stock_after,
            'reason' => $movement->reason,
            'movement_at' => $movement->movement_at,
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


}
