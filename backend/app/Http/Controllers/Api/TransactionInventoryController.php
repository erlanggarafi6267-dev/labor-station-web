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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransactionInventoryController extends Controller
{
    private const MAX_STOCK_MILLI = 99999999999999;

    /**
     * Owner menyelesaikan pesanan lunas sambil mencatat pemakaian aktual.
     *
     * Request usages boleh berupa array kosong untuk mengonfirmasi bahwa
     * pesanan tidak menggunakan bahan baku yang perlu dikurangi.
     */
    public function complete(Request $request, string $id): JsonResponse
    {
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

            if (
                !$payment
                || (int) $payment->amount !== (int) $transaction->total
                || (int) $transaction->total <= 0
            ) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Catatan pembayaran tidak valid untuk penyelesaian pesanan.',
                    ],
                ]);
            }

            if ($transaction->inventoryConsumption()->exists()) {
                throw ValidationException::withMessages([
                    'usages' => [
                        'Keputusan pemakaian stok untuk transaksi ini sudah tercatat.',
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

                if ($totalsByIngredient[$ingredientId] > self::MAX_STOCK_MILLI) {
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

            $items = empty($itemIds)
                ? collect()
                : $transaction->items()
                    ->whereIn('id', array_values($itemIds))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            if ($items->count() !== count($itemIds)) {
                throw ValidationException::withMessages([
                    'usages' => [
                        'Item pemakaian tidak termasuk dalam transaksi yang dipilih.',
                    ],
                ]);
            }

            foreach ($items as $item) {
                if ($item->item_type !== 'CATALOG' || !$item->product_id) {
                    throw ValidationException::withMessages([
                        'usages' => [
                            'Pemakaian bahan baku hanya dapat dikaitkan dengan item katalog.',
                        ],
                    ]);
                }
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

                if ($totalsByIngredient[$ingredient->id] > $availableMilli) {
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
            ];
        }, 3);

        return response()->json([
            'message' => 'Pesanan diselesaikan dan pemakaian stok berhasil dicatat.',
            'data' => $result,
        ]);
    }

    private function toMilliUnits(string $value): int
    {
        if (!preg_match('/\A(\d{1,11})(?:\.(\d{1,3}))?\z/', $value, $matches)) {
            throw ValidationException::withMessages([
                'usages' => [
                    'Format jumlah pemakaian bahan baku tidak valid.',
                ],
            ]);
        }

        $whole = (int) $matches[1];
        $fraction = str_pad($matches[2] ?? '', 3, '0');

        return ($whole * 1000) + (int) $fraction;
    }

    private function formatMilliUnits(int $value): string
    {
        $whole = intdiv($value, 1000);
        $fraction = $value % 1000;

        return $whole . '.' . str_pad(
            (string) $fraction,
            3,
            '0',
            STR_PAD_LEFT
        );
    }
}
