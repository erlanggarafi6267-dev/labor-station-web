<?php

namespace App\\Support;

use App\\Models\\Ingredient;
use App\\Models\\StockMovement;
use Illuminate\\Support\\Facades\\DB;

final class InventoryStockLedgerReconciler
{
    /**
     * Compare the persisted stock balance with the append-only movement
     * chain. This operation is deliberately read-only.
     *
     * Movement IDs are the write-order key. movement_at can be backdated
     * (for example, when a receipt is entered with its actual received date).
     *
     * @return array{
     *     total_ingredients:int,
     *     tracked_ingredients:int,
     *     untracked_ingredients:int,
     *     movements_checked:int,
     *     chain_breaks:int,
     *     current_stock_mismatches:int,
     *     invalid_movements:int,
     *     issues:array<int, array<string, int|string|null>>
     * }
     */
    public function reconcile(?int $ingredientId = null): array
    {
        return DB::transaction(function () use ($ingredientId): array {
            if (DB::getDriverName() === 'pgsql') {
                // A consistent point-in-time view prevents false positives while
                // legitimate stock movements are being committed concurrently.
                DB::statement(
                    'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY'
                );
            }

            $ingredients = Ingredient::query()
                ->when(
                    $ingredientId !== null,
                    fn ($query) => $query->whereKey($ingredientId)
                )
                ->orderBy('id')
                ->get(['id', 'name', 'current_stock'])
                ->keyBy('id');

            $states = [];
            $issues = [];
            $movementCount = 0;
            $chainBreaks = 0;
            $currentStockMismatches = 0;
            $invalidMovements = 0;

            StockMovement::query()
                ->when(
                    $ingredientId !== null,
                    fn ($query) => $query->where('ingredient_id', $ingredientId)
                )
                ->select([
                    'id',
                    'ingredient_id',
                    'type',
                    'quantity',
                    'stock_before',
                    'stock_after',
                ])
                ->orderBy('id')
                ->lazyById(1000)
                ->each(function (StockMovement $movement) use (
                    &$states,
                    &$issues,
                    &$movementCount,
                    &$chainBreaks,
                    &$invalidMovements,
                    $ingredients
                ): void {
                    $movementCount++;
                    $key = (int) $movement->ingredient_id;
                    $ingredient = $ingredients->get($key);

                    if ($ingredient === null) {
                        return;
                    }

                    $before = StockQuantity::parse((string) $movement->stock_before);
                    $quantity = StockQuantity::parse((string) $movement->quantity);
                    $after = StockQuantity::parse((string) $movement->stock_after);

                    if (!isset($states[$key])) {
                        $states[$key] = [
                            'first_movement_id' => (int) $movement->id,
                            'previous_after' => null,
                            'last_movement_id' => null,
                            'last_after' => null,
                        ];
                    }

                    if (
                        $states[$key]['previous_after'] !== null
                        && $before !== $states[$key]['previous_after']
                    ) {
                        $chainBreaks++;
                        $issues[] = [
                            'code' => 'MOVEMENT_CHAIN_BREAK',
                            'ingredient_id' => $key,
                            'ingredient_name' => (string) $ingredient->name,
                            'movement_id' => (int) $movement->id,
                            'expected_stock_before' => StockQuantity::format(
                                $states[$key]['previous_after']
                            ),
                            'actual_stock_before' => $before === null
                                ? (string) $movement->stock_before
                                : StockQuantity::format($before),
                        ];
                    }

                    $expectedAfter = null;
                    if ($before !== null && $quantity !== null && $after !== null) {
                        $expectedAfter = match ($movement->type) {
                            'IN' => $quantity > 0
                                && $quantity <= StockQuantity::MAX_MILLI - $before
                                ? $before + $quantity
                                : null,
                            'OUT' => $quantity > 0 && $quantity <= $before
                                ? $before - $quantity
                                : null,
                            // For ADJUSTMENT, quantity records the resulting balance.
                            'ADJUSTMENT' => $quantity,
                            default => null,
                        };
                    }

                    if (
                        $before === null
                        || $quantity === null
                        || $after === null
                        || $expectedAfter === null
                        || $expectedAfter !== $after
                    ) {
                        $invalidMovements++;
                        $issues[] = [
                            'code' => 'INVALID_MOVEMENT_ARITHMETIC',
                            'ingredient_id' => $key,
                            'ingredient_name' => (string) $ingredient->name,
                            'movement_id' => (int) $movement->id,
                            'movement_type' => (string) $movement->type,
                            'expected_stock_after' => $expectedAfter === null
                                ? null
                                : StockQuantity::format($expectedAfter),
                            'actual_stock_after' => $after === null
                                ? (string) $movement->stock_after
                                : StockQuantity::format($after),
                        ];
                    }

                    $states[$key]['previous_after'] = $after;
                    $states[$key]['last_movement_id'] = (int) $movement->id;
                    $states[$key]['last_after'] = $after;
                });

            $trackedIngredients = 0;
            $untrackedIngredients = 0;

            foreach ($ingredients as $ingredient) {
                $key = (int) $ingredient->id;
                $currentStock = StockQuantity::parse((string) $ingredient->current_stock);
                $state = $states[$key] ?? null;

                if ($state === null) {
                    if ($currentStock !== 0) {
                        $untrackedIngredients++;
                        $issues[] = [
                            'code' => 'UNTRACKED_OPENING_BALANCE',
                            'ingredient_id' => $key,
                            'ingredient_name' => (string) $ingredient->name,
                            'movement_id' => null,
                            'current_stock' => $currentStock === null
                                ? (string) $ingredient->current_stock
                                : StockQuantity::format($currentStock),
                        ];
                    }

                    continue;
                }

                $trackedIngredients++;

                if (
                    $currentStock === null
                    || $state['last_after'] === null
                    || $currentStock !== $state['last_after']
                ) {
                    $currentStockMismatches++;
                    $issues[] = [
                        'code' => 'CURRENT_STOCK_MISMATCH',
                        'ingredient_id' => $key,
                        'ingredient_name' => (string) $ingredient->name,
                        'movement_id' => $state['last_movement_id'],
                        'ledger_stock' => $state['last_after'] === null
                            ? null
                            : StockQuantity::format($state['last_after']),
                        'current_stock' => $currentStock === null
                            ? (string) $ingredient->current_stock
                            : StockQuantity::format($currentStock),
                    ];
                }
            }

            return [
                'total_ingredients' => $ingredients->count(),
                'tracked_ingredients' => $trackedIngredients,
                'untracked_ingredients' => $untrackedIngredients,
                'movements_checked' => $movementCount,
                'chain_breaks' => $chainBreaks,
                'current_stock_mismatches' => $currentStockMismatches,
                'invalid_movements' => $invalidMovements,
                'issues' => $issues,
            ];
        });
    }
}
