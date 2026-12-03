<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductRecipe;
use App\Models\StockMovement;
use App\Models\Transaction;
use App\Models\TransactionInventoryConsumption;
use App\Models\TransactionIngredientUsage;
use App\Models\User;
use App\Support\StockQuantity;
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

            // Lock all transaction items so recipe variants are checked even
            // when the Owner explicitly confirms zero usage.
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

            $productIds = $items->pluck('product_id')
                ->unique()
                ->sort()
                ->values()
                ->all();

            $products = empty($productIds)
                ? collect()
                : Product::withTrashed()
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            if ($products->count() !== count($productIds)) {
                throw ValidationException::withMessages([
                    'usages' => ['Produk dari satu atau lebih item transaksi tidak ditemukan.'],
                ]);
            }

            $recipes = empty($productIds)
                ? collect()
                : ProductRecipe::query()
                    ->with('ingredient:id,name,unit,is_active')
                    ->whereIn('product_id', $productIds)
                    ->orderBy('product_id')
                    ->orderBy('temperature_key')
                    ->orderBy('ingredient_id')
                    ->get()
                    ->groupBy('product_id');

            $recipeIngredientIds = [];
            foreach ($items as $item) {
                $temperatureKey = $item->temperature
                    ? strtoupper((string) $item->temperature)
                    : 'ALL';

                $productRecipes = $recipes->get($item->product_id, collect())
                    ->where('temperature_key', $temperatureKey);

                foreach ($productRecipes as $recipe) {
                    $ingredient = $recipe->ingredient;
                    if (!$ingredient || !$ingredient->is_active) {
                        throw ValidationException::withMessages([
                            'recipes' => [
                                'Bahan pada resep tidak aktif atau tidak tersedia. Perbarui resep sebelum menyelesaikan transaksi.',
                            ],
                        ]);
                    }

                    if ($recipe->unit_snapshot !== $ingredient->unit) {
                        throw ValidationException::withMessages([
                            'recipes' => [
                                "Satuan bahan {$ingredient->name} berubah sejak resep disimpan. Perbarui resep sebelum menyelesaikan transaksi.",
                            ],
                        ]);
                    }

                    $recipeIngredientIds[$ingredient->id] = $ingredient->id;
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

            $productIds = $items->pluck('product_id')
                ->unique()
                ->sort()
                ->values()
                ->all();

            // Lock products in deterministic order so recipe replacement cannot
            // interleave with a suggestion read for the same product.
            $products = empty($productIds)
                ? collect()
                : Product::withTrashed()
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            $recipes = empty($productIds)
                ? collect()
                : ProductRecipe::query()
                    ->with('ingredient:id,name,unit,current_stock,is_active')
                    ->whereIn('product_id', $productIds)
                    ->orderBy('product_id')
                    ->orderBy('temperature_key')
                    ->orderBy('ingredient_id')
                    ->get()
                    ->groupBy('product_id');

            $suggestions = [];

            foreach ($items as $item) {
                $product = $products->get($item->product_id);

                if (!$product) {
                    throw ValidationException::withMessages([
                        'recipes' => ['Produk pada transaksi tidak ditemukan. Periksa data katalog sebelum menyelesaikan transaksi.'],
                    ]);
                }

                $temperatureKey = $item->temperature
                    ? strtoupper((string) $item->temperature)
                    : 'ALL';

                $productRecipes = $recipes->get($product->id, collect())
                    ->where('temperature_key', $temperatureKey);

                foreach ($productRecipes as $recipe) {
                    $ingredient = $recipe->ingredient;

                    if (!$ingredient || !$ingredient->is_active) {
                        throw ValidationException::withMessages([
                            'recipes' => [
                                'Bahan pada resep tidak aktif atau tidak tersedia. Perbarui resep sebelum menyelesaikan transaksi.',
                            ],
                        ]);
                    }

                    if ($recipe->unit_snapshot !== $ingredient->unit) {
                        throw ValidationException::withMessages([
                            'recipes' => [
                                "Satuan bahan {$ingredient->name} berubah sejak resep disimpan. Perbarui resep sebelum menyelesaikan transaksi.",
                            ],
                        ]);
                    }

                    $perUnitMilli = $this->toMilliUnits(
                        (string) $recipe->quantity_per_unit
                    );

                    if ($perUnitMilli <= 0) {
                        throw ValidationException::withMessages([
                            'recipes' => ['Jumlah per unit pada resep tidak valid. Perbarui resep produk.'],
                        ]);
                    }

                    $itemQuantity = (int) $item->quantity;

                    if (
                        $itemQuantity <= 0
                        || $perUnitMilli > intdiv(
                            StockQuantity::MAX_MILLI,
                            $itemQuantity
                        )
                    ) {
                        throw ValidationException::withMessages([
                            'recipes' => [
                                'Jumlah saran resep untuk item '
                                . $item->product_name_snapshot
                                . ' melebihi kapasitas kuantitas inventaris.',
                            ],
                        ]);
                    }

                    $suggestedMilli = $perUnitMilli * $itemQuantity;

                    $suggestions[] = [
                        'transaction_item_id' => $item->id,
                        'product_id' => $product->id,
                        'product_name' => $item->product_name_snapshot,
                        'temperature' => $item->temperature,
                        'item_quantity' => $itemQuantity,
                        'ingredient_id' => $ingredient->id,
                        'ingredient_name' => $ingredient->name,
                        'unit' => $ingredient->unit,
                        'current_stock' => $ingredient->current_stock,
                        'quantity_per_unit' => StockQuantity::format($perUnitMilli),
                        'quantity' => StockQuantity::format($suggestedMilli),
                    ];
                }
            }

            return [
                'transaction_id' => $transaction->id,
                'invoice_number' => $transaction->invoice_number,
                'suggestions' => $suggestions,
                'has_recipe' => $suggestions !== [],
                'suggestion_count' => count($suggestions),
            ];
        }, 3);

        return response()->json([
            'message' => $result['has_recipe']
                ? 'Saran resep berhasil dihitung. Owner tetap wajib mengonfirmasi pemakaian aktual.'
                : 'Belum ada resep aktif untuk item transaksi ini. Pemakaian dapat dicatat manual atau dikonfirmasi nol.',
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
