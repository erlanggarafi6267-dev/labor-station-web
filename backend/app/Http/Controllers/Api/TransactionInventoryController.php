<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\StockMovement;
use App\Models\Transaction;
use App\Models\TransactionInventoryConsumption;
use App\Models\TransactionIngredientUsage;
use App\Models\User;
use App\Support\StockQuantity;
use App\Support\StockCost;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransactionInventoryController extends Controller
{
    /**
     * Owner menyelesaikan pesanan lunas sambil mencatat pemakaian aktual.
     *
     * Request usages boleh berupa array kosong untuk mengonfirmasi bahwa
     * pesanan tidak menggunakan bahan baku yang perlu dikurangi.
     */
    public function complete(Request $request, string $id): JsonResponse
    {
        $this->authorizeOwnerRequest($request);

        $validated = $request->validate([
            'usages' => ['present', 'array', 'max:500'],
            'usages.*.transaction_item_id' => [
                'required',
                'integer',
                'min:1',
            ],
            'usages.*.ingredient_id' => [
                'required',
                'integer',
                'min:1',
            ],
            'usages.*.quantity' => [
                'required',
                'string',
                'regex:/\A\d{1,11}(?:\.\d{1,3})?\z/',
            ],
        ]);

        $actorId = (int) $request->user()->id;

        $result = DB::transaction(function () use (
            $validated,
            $id,
            $actorId
        ): array {
            // Lock order is actor -> transaction -> transaction items -> ingredients.
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->role || $actor->role->slug !== 'owner') {
                throw new AuthorizationException(
                    'Hanya Owner yang dapat menyelesaikan pesanan dan mencatat pemakaian stok.'
                );
            }

            $transaction = Transaction::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $legacyUsageExists = $transaction->stockUsage()->exists();
            $refundExists = $transaction->refund()->exists();
            $existingConsumption = TransactionInventoryConsumption::query()
                ->withCount('usages')
                ->where('transaction_id', $transaction->id)
                ->first();

            if ($legacyUsageExists && $existingConsumption) {
                abort(409, 'Transaksi memiliki dua jenis catatan pemakaian stok. Perlu rekonsiliasi manual.');
            }

            if ($refundExists) {
                throw ValidationException::withMessages([
                    'transaction' => ['Transaksi yang sudah direfund tidak dapat diselesaikan.'],
                ]);
            }

            if ($legacyUsageExists) {
                abort(409, 'Pemakaian stok legacy sudah tercatat untuk transaksi ini.');
            }

            if ($existingConsumption) {
                if (
                    $transaction->order_status !== 'COMPLETED'
                    || $transaction->payment_status !== 'PAID'
                ) {
                    abort(409, 'Catatan konsumsi inventaris tidak konsisten dengan status transaksi.');
                }

                return [
                    'transaction_id' => $transaction->id,
                    'invoice_number' => $transaction->invoice_number,
                    'order_status' => 'COMPLETED',
                    'payment_status' => 'PAID',
                    'completed_at' => $transaction->completed_at,
                    'consumption_id' => $existingConsumption->id,
                    'usage_count' => (int) $existingConsumption->usages_count,
                    'already_completed' => true,
                ];
            }

            if (
                $transaction->order_status !== 'READY'
                || $transaction->payment_status !== 'PAID'
            ) {
                throw ValidationException::withMessages([
                    'transaction' => [
                        'Hanya pesanan READY yang sudah PAID yang dapat diselesaikan.',
                    ],
                ]);
            }

            $payment = $transaction->payment()->first();
            $validPaymentMethod = $transaction->sales_channel === 'GRABFOOD'
                ? $payment?->method === 'GRAB_PLATFORM'
                : in_array($payment?->method, ['CASH', 'QRIS', 'TRANSFER'], true);

            if (
                !$payment
                || (int) $payment->amount !== (int) $transaction->total
                || (int) $transaction->total <= 0
                || !$validPaymentMethod
            ) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Catatan pembayaran tidak valid untuk penyelesaian pesanan.',
                    ],
                ]);
            }

            $usageInput = $validated['usages'];
            $normalizedUsages = [];
            $itemIds = [];
            $ingredientIds = [];
            $pairKeys = [];
            $totalsByIngredient = [];

            foreach ($usageInput as $index => $line) {
                $quantityMilli = $this->toMilliUnits($line['quantity']);

                if ($quantityMilli <= 0) {
                    throw ValidationException::withMessages([
                        "usages.{$index}.quantity" => [
                            'Jumlah pemakaian harus lebih besar dari nol.',
                        ],
                    ]);
                }

                $itemId = (int) $line['transaction_item_id'];
                $ingredientId = (int) $line['ingredient_id'];
                $pairKey = $itemId . ':' . $ingredientId;

                if (isset($pairKeys[$pairKey])) {
                    throw ValidationException::withMessages([
                        'usages' => [
                            'Bahan baku yang sama tidak boleh dicatat dua kali untuk satu item transaksi.',
                        ],
                    ]);
                }

                $pairKeys[$pairKey] = true;
                $itemIds[$itemId] = $itemId;
                $ingredientIds[$ingredientId] = $ingredientId;

                $totalsByIngredient[$ingredientId] =
                    ($totalsByIngredient[$ingredientId] ?? 0) + $quantityMilli;

                if ($totalsByIngredient[$ingredientId] > StockQuantity::MAX_MILLI) {
                    throw ValidationException::withMessages([
                        'usages' => [
                            'Total pemakaian bahan baku melebihi kapasitas database.',
                        ],
                    ]);
                }

                $normalizedUsages[] = [
                    'transaction_item_id' => $itemId,
                    'ingredient_id' => $ingredientId,
                    'quantity_milli' => $quantityMilli,
                ];
            }

            // Lock all catalog transaction items and use their immutable
            // sale-time recipe snapshots. Current recipes must never rewrite history.
            $items = $transaction->items()
                ->where('item_type', 'CATALOG')
                ->whereNotNull('product_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($itemIds as $itemId) {
                if (!$items->has($itemId)) {
                    throw ValidationException::withMessages([
                        'usages' => [
                            'Item pemakaian tidak termasuk item katalog transaksi yang dipilih.',
                        ],
                    ]);
                }
            }

            $recipeIngredientIds = [];
            foreach ($items as $item) {
                $snapshot = $item->recipe_snapshot ?? [];
                if (!is_array($snapshot)) {
                    abort(409, 'Snapshot resep transaksi tidak valid. Perlu rekonsiliasi data.');
                }

                foreach ($snapshot as $snapshotLine) {
                    if (!is_array($snapshotLine)) {
                        abort(409, 'Baris snapshot resep transaksi tidak valid.');
                    }

                    $expectedTemperatureKey = $item->temperature
                        ? strtoupper((string) $item->temperature)
                        : 'ALL';
                    if (($snapshotLine['temperature_key'] ?? null) !== $expectedTemperatureKey) {
                        abort(409, 'Varian suhu pada snapshot resep tidak sesuai dengan item transaksi.');
                    }

                    $expectedTemperatureKey = $item->temperature
                        ? strtoupper((string) $item->temperature)
                        : 'ALL';
                    if (($snapshotLine['temperature_key'] ?? null) !== $expectedTemperatureKey) {
                        abort(409, 'Varian suhu pada snapshot resep tidak sesuai dengan item transaksi.');
                    }

                    $ingredientId = (int) ($snapshotLine['ingredient_id'] ?? 0);
                    $unitSnapshot = (string) ($snapshotLine['unit_snapshot'] ?? '');
                    $quantityPerUnit = StockQuantity::parse(
                        (string) ($snapshotLine['quantity_per_unit'] ?? '')
                    );

                    if (
                        $ingredientId <= 0
                        || $unitSnapshot === ''
                        || $quantityPerUnit === null
                        || $quantityPerUnit <= 0
                    ) {
                        abort(409, 'Snapshot resep transaksi tidak lengkap atau rusak.');
                    }

                    $recipeIngredientIds[$ingredientId] = $ingredientId;
                }
            }

            foreach ($recipeIngredientIds as $ingredientId) {
                $ingredientIds[$ingredientId] = $ingredientId;
            }

            // Lock ingredient rows in deterministic ascending order to reduce deadlocks.
            $ingredients = empty($ingredientIds)
                ? collect()
                : Ingredient::query()
                    ->whereIn('id', array_values($ingredientIds))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            if ($ingredients->count() !== count($ingredientIds)) {
                throw ValidationException::withMessages([
                    'usages' => [
                        'Satu atau lebih bahan baku tidak ditemukan.',
                    ],
                ]);
            }

            foreach ($items as $item) {
                foreach (($item->recipe_snapshot ?? []) as $snapshotLine) {
                    $ingredient = $ingredients->get((int) $snapshotLine['ingredient_id']);

                    if (!$ingredient || !$ingredient->is_active) {
                        throw ValidationException::withMessages([
                            'recipes' => [
                                'Bahan pada snapshot resep tidak aktif atau tidak tersedia. Transaksi tidak dapat diselesaikan.',
                            ],
                        ]);
                    }

                    if ($ingredient->unit !== (string) $snapshotLine['unit_snapshot']) {
                        throw ValidationException::withMessages([
                            'recipes' => [
                                "Satuan bahan {$ingredient->name} berubah sejak transaksi dibuat. Periksa dan rekonsiliasi stok sebelum menyelesaikan transaksi.",
                            ],
                        ]);
                    }
                }
            }

            foreach ($ingredients as $ingredient) {
                if (!$ingredient->is_active) {
                    throw ValidationException::withMessages([
                        'usages' => [
                            "Bahan baku {$ingredient->name} sudah tidak aktif.",
                        ],
                    ]);
                }

                $availableMilli = $this->toMilliUnits(
                    (string) $ingredient->current_stock
                );

                if (($totalsByIngredient[$ingredient->id] ?? 0) > $availableMilli) {
                    throw ValidationException::withMessages([
                        'usages' => [
                            "Stok bahan baku {$ingredient->name} tidak mencukupi.",
                        ],
                    ]);
                }
            }

            $now = now();

            // Header is written even for an empty list: zero consumption is an
            // explicit Owner decision and makes retries idempotent.
            $consumption = TransactionInventoryConsumption::create([
                'transaction_id' => $transaction->id,
                'recorded_by' => $actor->id,
                'recorded_at' => $now,
            ]);

            usort($normalizedUsages, function (array $left, array $right): int {
                return ($left['ingredient_id'] <=> $right['ingredient_id'])
                    ?: ($left['transaction_item_id'] <=> $right['transaction_item_id']);
            });

            $runningStock = [];
            foreach ($ingredients as $ingredient) {
                $runningStock[$ingredient->id] = $this->toMilliUnits(
                    (string) $ingredient->current_stock
                );
            }

            $movementIds = [];
            $usageCount = 0;

            foreach ($normalizedUsages as $line) {
                $ingredient = $ingredients->get($line['ingredient_id']);
                $item = $items->get($line['transaction_item_id']);

                $before = $runningStock[$ingredient->id];
                $after = $before - $line['quantity_milli'];

                $unitCostSnapshotCents = StockCost::parseMoneyCents(
                    $ingredient->average_unit_cost
                );

                try {
                    $lineCostSnapshotCents = $unitCostSnapshotCents === null
                        ? null
                        : StockCost::calculateLineCostCents(
                            $line['quantity_milli'],
                            $unitCostSnapshotCents
                        );
                } catch (\OverflowException) {
                    throw ValidationException::withMessages([
                        'usages' => [
                            'Biaya pemakaian bahan baku melebihi batas perhitungan yang aman.',
                        ],
                    ]);
                }

                $movement = StockMovement::create([
                    'ingredient_id' => $ingredient->id,
                    'transaction_id' => $transaction->id,
                    'user_id' => $actor->id,
                    'type' => 'OUT',
                    'quantity' => $this->formatMilliUnits($line['quantity_milli']),
                    'stock_before' => $this->formatMilliUnits($before),
                    'stock_after' => $this->formatMilliUnits($after),
                    'reason' => 'Pemakaian transaksi ' . $transaction->invoice_number
                        . ' / item #' . $item->id,
                    'movement_at' => $now,
                ]);

                TransactionIngredientUsage::create([
                    'consumption_id' => $consumption->id,
                    'transaction_item_id' => $item->id,
                    'transaction_item_name_snapshot' => $item->product_name_snapshot,
                    'temperature_snapshot' => $item->temperature,
                    'ingredient_id' => $ingredient->id,
                    'stock_movement_id' => $movement->id,
                    'quantity' => $this->formatMilliUnits($line['quantity_milli']),
                    'unit_snapshot' => $ingredient->unit,
                    'unit_cost_snapshot_cents' => $unitCostSnapshotCents,
                    'line_cost_snapshot_cents' => $lineCostSnapshotCents,
                ]);

                $runningStock[$ingredient->id] = $after;
                $movementIds[] = $movement->id;
                $usageCount++;
            }

            foreach ($ingredients as $ingredient) {
                if (!isset($totalsByIngredient[$ingredient->id])) {
                    continue;
                }

                $ingredient->update([
                    'current_stock' => $this->formatMilliUnits(
                        $runningStock[$ingredient->id]
                    ),
                ]);
            }

            $transaction->update([
                'order_status' => 'COMPLETED',
                'completed_at' => $now,
            ]);

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'TRANSACTION_INVENTORY_CONSUMED',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'consumption_id' => $consumption->id,
                    'usage_count' => $usageCount,
                    'stock_movement_ids' => $movementIds,
                    'zero_usage_confirmed' => $usageCount === 0,
                ],
                'created_at' => $now,
            ]);

            return [
                'transaction_id' => $transaction->id,
                'invoice_number' => $transaction->invoice_number,
                'order_status' => 'COMPLETED',
                'payment_status' => 'PAID',
                'completed_at' => $now,
                'consumption_id' => $consumption->id,
                'usage_count' => $usageCount,
                'already_completed' => false,
            ];
        }, 3);

        return response()->json([
            'message' => 'Pesanan diselesaikan dan pemakaian stok berhasil dicatat.',
            'data' => $result,
        ]);
    }

    /**
     * Returns recipe-based consumption suggestions for an Owner to review.
     * This endpoint is read-only and never changes stock.
     */
    public function suggestions(Request $request, string $id): JsonResponse
    {
        $actorId = (int) $request->user()->id;

        $result = DB::transaction(function () use ($actorId, $id): array {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if ($actor->role?->slug !== 'owner') {
                throw new AuthorizationException(
                    'Hanya Owner yang dapat melihat saran pemakaian resep.'
                );
            }

            $transaction = Transaction::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                $transaction->refund()->exists()
                || $transaction->stockUsage()->exists()
                || $transaction->inventoryConsumption()->exists()
            ) {
                throw ValidationException::withMessages([
                    'transaction' => [
                        'Transaksi sudah direfund atau memiliki catatan pemakaian stok.',
                    ],
                ]);
            }

            if (
                $transaction->order_status !== 'READY'
                || $transaction->payment_status !== 'PAID'
            ) {
                throw ValidationException::withMessages([
                    'transaction' => [
                        'Saran resep hanya tersedia untuk transaksi READY dan PAID.',
                    ],
                ]);
            }

            $payment = $transaction->payment()->first();
            $validPaymentMethod = $transaction->sales_channel === 'GRABFOOD'
                ? $payment?->method === 'GRAB_PLATFORM'
                : in_array($payment?->method, ['CASH', 'QRIS', 'TRANSFER'], true);

            if (
                !$payment
                || (int) $payment->amount !== (int) $transaction->total
                || (int) $transaction->total <= 0
                || !$validPaymentMethod
            ) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Catatan pembayaran tidak valid untuk pengambilan saran resep.',
                    ],
                ]);
            }

            $items = $transaction->items()
                ->where('item_type', 'CATALOG')
                ->whereNotNull('product_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $ingredientIds = [];
            $snapshotByItem = [];
            $itemsWithoutSnapshot = [];

            foreach ($items as $item) {
                $snapshot = $item->recipe_snapshot ?? [];
                if (!is_array($snapshot)) {
                    abort(409, 'Snapshot resep transaksi tidak valid. Perlu rekonsiliasi data.');
                }

                if ($snapshot === []) {
                    $itemsWithoutSnapshot[] = [
                        'transaction_item_id' => $item->id,
                        'product_name' => $item->product_name_snapshot,
                    ];
                    continue;
                }

                foreach ($snapshot as $snapshotLine) {
                    if (!is_array($snapshotLine)) {
                        abort(409, 'Baris snapshot resep transaksi tidak valid.');
                    }

                    $ingredientId = (int) ($snapshotLine['ingredient_id'] ?? 0);
                    $unitSnapshot = (string) ($snapshotLine['unit_snapshot'] ?? '');
                    $quantityPerUnit = StockQuantity::parse(
                        (string) ($snapshotLine['quantity_per_unit'] ?? '')
                    );

                    if (
                        $ingredientId <= 0
                        || $unitSnapshot === ''
                        || $quantityPerUnit === null
                        || $quantityPerUnit <= 0
                    ) {
                        abort(409, 'Snapshot resep transaksi tidak lengkap atau rusak.');
                    }

                    $ingredientIds[$ingredientId] = $ingredientId;
                }

                $snapshotByItem[$item->id] = $snapshot;
            }

            $ingredients = empty($ingredientIds)
                ? collect()
                : Ingredient::query()
                    ->whereIn('id', array_values($ingredientIds))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            if ($ingredients->count() !== count($ingredientIds)) {
                throw ValidationException::withMessages([
                    'recipes' => ['Satu atau lebih bahan pada snapshot resep tidak ditemukan.'],
                ]);
            }

            $suggestions = [];
            foreach ($items as $item) {
                foreach ($snapshotByItem[$item->id] ?? [] as $snapshotLine) {
                    $ingredientId = (int) $snapshotLine['ingredient_id'];
                    $ingredient = $ingredients->get($ingredientId);
                    $unitSnapshot = (string) $snapshotLine['unit_snapshot'];
                    $perUnitMilli = StockQuantity::parse(
                        (string) $snapshotLine['quantity_per_unit']
                    );
                    $itemQuantity = (int) $item->quantity;

                    if (!$ingredient || !$ingredient->is_active) {
                        throw ValidationException::withMessages([
                            'recipes' => [
                                'Bahan pada snapshot resep tidak aktif atau tidak tersedia. Perbarui data inventaris sebelum menyelesaikan transaksi.',
                            ],
                        ]);
                    }

                    if ($ingredient->unit !== $unitSnapshot) {
                        throw ValidationException::withMessages([
                            'recipes' => [
                                "Satuan bahan {$ingredient->name} berubah sejak transaksi dibuat. Periksa dan rekonsiliasi stok sebelum menyelesaikan transaksi.",
                            ],
                        ]);
                    }

                    if (
                        $perUnitMilli === null
                        || $perUnitMilli <= 0
                        || $itemQuantity <= 0
                        || $perUnitMilli > intdiv(StockQuantity::MAX_MILLI, $itemQuantity)
                    ) {
                        throw ValidationException::withMessages([
                            'recipes' => [
                                'Jumlah snapshot resep melebihi kapasitas kuantitas inventaris.',
                            ],
                        ]);
                    }

                    $suggestedMilli = $perUnitMilli * $itemQuantity;
                    $unitCostCents = StockCost::parseMoneyCents($ingredient->average_unit_cost);

                    try {
                        $estimatedLineCostCents = $unitCostCents === null
                            ? null
                            : StockCost::calculateLineCostCents(
                                $suggestedMilli,
                                $unitCostCents
                            );
                    } catch (\\OverflowException) {
                        throw ValidationException::withMessages([
                            'cost' => [
                                'Estimasi biaya pemakaian bahan baku melebihi batas perhitungan yang aman.',
                            ],
                        ]);
                    }

                    $suggestions[] = [
                        'transaction_item_id' => $item->id,
                        'product_name' => $item->product_name_snapshot,
                        'temperature' => $item->temperature,
                        'item_quantity' => $itemQuantity,
                        'ingredient_id' => $ingredientId,
                        'ingredient_name' => (string) ($snapshotLine['ingredient_name_snapshot'] ?? $ingredient->name),
                        'unit' => $unitSnapshot,
                        'current_stock' => $ingredient->current_stock,
                        'quantity_per_unit' => StockQuantity::format($perUnitMilli),
                        'quantity' => StockQuantity::format($suggestedMilli),
                        'average_unit_cost' => StockCost::formatMoneyCents($unitCostCents),
                        'estimated_line_cost' => StockCost::formatMoneyCents($estimatedLineCostCents),
                        'cost_known' => $unitCostCents !== null && $estimatedLineCostCents !== null,
                    ];
                }
            }

            return [
                'transaction_id' => $transaction->id,
                'invoice_number' => $transaction->invoice_number,
                'suggestions' => $suggestions,
                'has_recipe' => $suggestions !== [],
                'suggestion_count' => count($suggestions),
                'items_without_recipe_snapshot' => $itemsWithoutSnapshot,
            ];
        }, 3);

        return response()->json([
            'message' => $result['has_recipe']
                ? 'Saran pemakaian dihitung dari snapshot resep saat transaksi dibuat. Owner tetap wajib mengonfirmasi pemakaian aktual.'
                : 'Transaksi tidak memiliki snapshot resep saat penjualan. Pemakaian dapat dicatat manual atau dikonfirmasi nol.',
            'data' => $result,
        ]);
    }

    private function authorizeOwnerRequest(Request $request): void
    {
        $actor = User::query()
            ->with('role')
            ->findOrFail($request->user()->id);

        if ($actor->role?->slug !== 'owner') {
            throw new AuthorizationException(
                'Hanya Owner yang dapat menyelesaikan pesanan dan mencatat pemakaian stok.'
            );
        }
    }

    private function toMilliUnits(string $value): int
    {
        $parsed = StockQuantity::parse($value);

        if ($parsed === null) {
            throw ValidationException::withMessages([
                'usages' => [
                    'Format jumlah pemakaian bahan baku tidak valid.',
                ],
            ]);
        }

        return $parsed;
    }

    private function formatMilliUnits(int $value): string
    {
        return StockQuantity::format($value);
    }
}
