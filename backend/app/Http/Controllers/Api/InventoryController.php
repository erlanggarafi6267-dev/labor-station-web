<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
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
            ->orderBy('name')
            ->orderBy('id');

        $ingredients = $query
            ->paginate($validated['per_page'] ?? 15)
            ->withQueryString();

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
        if (is_string($request->input('name'))) {
            $request->merge([
                'name' => trim($request->input('name')),
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150', 'unique:ingredients,name'],
            'unit' => ['required', 'string', 'max:30'],
            'current_stock' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:99999999999.999'],
            'minimum_stock' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:99999999999.999'],
        ]);

        $ingredient = DB::transaction(function () use ($validated, $request) {
            $ingredient = Ingredient::create([
                'name' => trim($validated['name']),
                'unit' => trim($validated['unit']),
                'current_stock' => $validated['current_stock'] ?? '0.000',
                'minimum_stock' => $validated['minimum_stock'],
                'is_active' => true,
            ]);

            $initialStockMilli = $this->toMilliUnits(
                (string) ($validated['current_stock'] ?? '0.000')
            );
            $initialStock = $this->fromMilliUnits($initialStockMilli);

            if ($initialStockMilli > 0) {
                $movement = StockMovement::create([
                    'ingredient_id' => $ingredient->id,
                    'user_id' => $request->user()->id,
                    'type' => 'IN',
                    'quantity' => $initialStock,
                    'stock_before' => '0.000',
                    'stock_after' => $initialStock,
                    'reason' => 'Stok awal bahan baku',
                    'movement_at' => now(),
                ]);

                AuditLog::create([
                    'user_id' => $request->user()->id,
                    'action' => 'INVENTORY_STOCK_MOVEMENT_RECORDED',
                    'entity_type' => 'INGREDIENT',
                    'entity_id' => $ingredient->id,
                    'metadata' => [
                        'movement_id' => $movement->id,
                        'type' => 'IN',
                        'quantity' => $initialStock,
                        'stock_before' => '0.000',
                        'stock_after' => $initialStock,
                        'reason' => 'Stok awal bahan baku',
                    ],
                    'created_at' => now(),
                ]);
            }

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'INVENTORY_CREATED',
                'entity_type' => 'INGREDIENT',
                'entity_id' => $ingredient->id,
                'metadata' => [
                    'name' => $ingredient->name,
                    'unit' => $ingredient->unit,
                    'current_stock' => (string) $ingredient->current_stock,
                    'minimum_stock' => (string) $ingredient->minimum_stock,
                ],
                'created_at' => now(),
            ]);

            return $ingredient;
        });

        return response()->json([
            'message' => 'Bahan baku berhasil ditambahkan.',
            'data' => $ingredient->refresh(),
        ], 201);
    }

    /**
     * Memperbarui informasi bahan baku.
     * Perubahan stok hanya boleh melalui endpoint pergerakan stok.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        if (is_string($request->input('name'))) {
            $request->merge([
                'name' => trim($request->input('name')),
            ]);
        }

        $ingredient = DB::transaction(function () use ($request, $id) {
            $ingredient = Ingredient::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $validated = $request->validate([
                'name' => [
                    'required',
                    'string',
                    'max:150',
                    Rule::unique('ingredients', 'name')->ignore($ingredient->id),
                ],
                'unit' => ['required', 'string', 'max:30'],
                'minimum_stock' => [
                    'required',
                    'numeric',
                    'decimal:0,3',
                    'min:0',
                    'max:99999999999.999',
                ],
                'is_active' => ['required', 'boolean'],
            ]);

            $before = [
                'name' => $ingredient->name,
                'unit' => $ingredient->unit,
                'minimum_stock' => (string) $ingredient->minimum_stock,
                'is_active' => (bool) $ingredient->is_active,
            ];

            $ingredient->update([
                'name' => trim($validated['name']),
                'unit' => trim($validated['unit']),
                'minimum_stock' => $validated['minimum_stock'],
                'is_active' => $validated['is_active'],
            ]);

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'INVENTORY_UPDATED',
                'entity_type' => 'INGREDIENT',
                'entity_id' => $ingredient->id,
                'metadata' => [
                    'before' => $before,
                    'after' => [
                        'name' => $ingredient->name,
                        'unit' => $ingredient->unit,
                        'minimum_stock' => (string) $ingredient->minimum_stock,
                        'is_active' => (bool) $ingredient->is_active,
                    ],
                ],
                'created_at' => now(),
            ]);

            return $ingredient;
        });

        return response()->json([
            'message' => 'Informasi bahan baku berhasil diperbarui.',
            'data' => $ingredient->refresh(),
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

            $ingredient->update([
                'is_active' => false,
            ]);

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'INVENTORY_DEACTIVATED',
                'entity_type' => 'INGREDIENT',
                'entity_id' => $ingredient->id,
                'metadata' => [
                    'name' => $ingredient->name,
                    'current_stock' => (string) $ingredient->current_stock,
                ],
                'created_at' => now(),
            ]);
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
                $request->input('type') === 'ADJUSTMENT' ? 'min:0' : 'gt:0',
                'decimal:0,3',
                'max:99999999999.999',
            ],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $movement = DB::transaction(function () use (
            $validated,
            $id,
            $request
        ) {
            $ingredient = Ingredient::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (!$ingredient->is_active) {
                abort(422, 'Bahan baku tidak aktif.');
            }

            // Use integer milli-units instead of binary floats so DECIMAL(14,3)
            // remains exact even close to its maximum supported value.
            $beforeMilli = $this->toMilliUnits((string) $ingredient->current_stock);
            $quantityMilli = $this->toMilliUnits((string) $validated['quantity']);
            $maximumStockMilli = 99999999999999;

            if ($validated['type'] === 'IN') {
                if ($quantityMilli > $maximumStockMilli - $beforeMilli) {
                    abort(422, 'Jumlah stok melebihi kapasitas penyimpanan.');
                }

                $afterMilli = $beforeMilli + $quantityMilli;
            } elseif ($validated['type'] === 'OUT') {
                if ($quantityMilli > $beforeMilli) {
                    abort(422, 'Stok tidak mencukupi untuk pengeluaran ini.');
                }

                $afterMilli = $beforeMilli - $quantityMilli;
            } else {
                // Untuk ADJUSTMENT, quantity adalah stok akhir hasil hitung fisik.
                $afterMilli = $quantityMilli;
            }

            if ($afterMilli > $maximumStockMilli) {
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
                'user_id' => $request->user()->id,
                'type' => $validated['type'],
                'quantity' => $quantity,
                'stock_before' => $before,
                'stock_after' => $after,
                'reason' => trim($validated['reason']),
                'movement_at' => now(),
            ]);

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'INVENTORY_STOCK_MOVEMENT_RECORDED',
                'entity_type' => 'INGREDIENT',
                'entity_id' => $ingredient->id,
                'metadata' => [
                    'movement_id' => $movement->id,
                    'type' => $validated['type'],
                    'quantity' => $quantity,
                    'stock_before' => $before,
                    'stock_after' => $after,
                    'reason' => trim($validated['reason']),
                ],
                'created_at' => now(),
            ]);

            return $movement;
        });

        return response()->json([
            'message' => 'Pergerakan stok berhasil dicatat.',
            'data' => $movement->load([
                'ingredient:id,name,unit',
                'user:id,name',
            ]),
        ], 201);
    }

    /**
     * Convert a validated non-negative DECIMAL(14,3) value to exact milli-units.
     */
    private function toMilliUnits(string $value): int
    {
        $value = trim($value);

        if (!preg_match('/^([0-9]+)(?:\\.([0-9]{1,3}))?$/D', $value, $matches)) {
            abort(422, 'Format jumlah stok tidak valid.');
        }

        // Strip leading zeroes before checking the DECIMAL(14,3) integer width.
        // This accepts equivalent numeric input such as "0001.500" without
        // weakening the 11-digit whole-number limit.
        $whole = ltrim($matches[1], '0');
        $whole = $whole === '' ? '0' : $whole;

        if (strlen($whole) > 11) {
            abort(422, 'Jumlah stok melebihi kapasitas penyimpanan.');
        }

        $fraction = str_pad($matches[2] ?? '', 3, '0');

        return ((int) $whole * 1000) + (int) $fraction;
    }

    /**
     * Format integer milli-units as a DECIMAL(14,3) string.
     */
    private function fromMilliUnits(int $value): string
    {
        return intdiv($value, 1000) . '.' . str_pad(
            (string) ($value % 1000),
            3,
            '0',
            STR_PAD_LEFT
        );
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
            'to' => [
                'nullable',
                'date',
                Rule::when($request->filled('from'), ['after_or_equal:from']),
            ],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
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
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 15)
            ->withQueryString();

        return response()->json([
            'message' => 'Riwayat pergerakan stok berhasil diambil.',
            'data' => $movements,
        ]);
    }
}