<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CashShift;
use App\Models\Ingredient;
use App\Models\StockMovement;
use App\Models\Transaction;
use App\Models\TransactionInventoryRestoration;
use App\Models\TransactionIngredientRestoration;
use App\Models\TransactionIngredientUsage;
use App\Models\User;
use App\Support\StockQuantity;
use App\Services\CashDrawerLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RefundController extends Controller
{
    public function store(Request $request, string $id, CashDrawerLedger $cashLedger): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $reason = trim($validated['reason']);

        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages([
                'reason' => [
                    'Alasan refund minimal 3 karakter setelah spasi dihapus.',
                ],
            ]);
        }

        $actorId = (int) $request->user()->id;

        $refund = DB::transaction(function () use (
            $actorId,
            $id,
            $reason,
            $cashLedger
        ) {
            // Lock order is actor -> transaction -> usage rows -> ingredients.
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('transaction.refund')) {
                abort(403, 'Kamu tidak memiliki izin untuk memproses refund.');
            }

            $transaction = Transaction::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $payment = $transaction->payment()->first();

            if ($transaction->sales_channel !== 'OFFLINE') {
                throw ValidationException::withMessages([
                    'transaction' => [
                        'Refund transaksi GRABFOOD ditangani langsung oleh Grab.',
                    ],
                ]);
            }

            if ($transaction->payment_status !== 'PAID') {
                throw ValidationException::withMessages([
                    'transaction' => [
                        'Hanya transaksi dengan pembayaran PAID yang dapat direfund.',
                    ],
                ]);
            }

            if (!$payment) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Catatan pembayaran asli tidak ditemukan.',
                    ],
                ]);
            }

            $amount = (int) $payment->amount;

            if ($amount <= 0 || $amount !== (int) $transaction->total) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Nominal pembayaran tidak valid untuk full refund.',
                    ],
                ]);
            }

            if ($transaction->refund()->exists()) {
                throw ValidationException::withMessages([
                    'refund' => [
                        'Transaksi ini sudah pernah direfund.',
                    ],
                ]);
            }

            if (!$actor->hasPermission('cash_shift.manage')) {
                abort(403, 'Kamu tidak memiliki izin menggunakan laci kas untuk refund.');
            }

            $cashShift = CashShift::query()
                ->where('cashier_id', $actor->id)
                ->where('status', 'OPEN')
                ->lockForUpdate()
                ->first();

            if (!$cashShift) {
                throw ValidationException::withMessages([
                    'cash_shift' => [
                        'Buka shift kasir terlebih dahulu sebelum mengeluarkan refund tunai.',
                    ],
                ]);
            }

            $cashLedger->assertSufficientCash($cashShift, $amount, 'cash_shift');

            $refund = $transaction->refund()->create([
                'processed_by' => $actor->id,
                'cash_shift_id' => $cashShift->id,
                'amount' => $amount,
                'method' => 'CASH',
                'reason' => $reason,
                'refunded_at' => now(),
            ]);

            // Keep the completed order lifecycle unchanged; only payment state changes.
            $transaction->update([
                'payment_status' => 'REFUNDED',
            ]);

            // Restore only immutable usage snapshots; never read current recipes.
            $consumption = $transaction->inventoryConsumption()->first();
            $usages = $consumption
                ? TransactionIngredientUsage::query()
                    ->where('consumption_id', $consumption->id)
                    ->orderBy('ingredient_id')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                : collect();

            $ingredientIds = $usages->pluck('ingredient_id')
                ->unique()
                ->sort()
                ->values()
                ->all();

            $ingredients = empty($ingredientIds)
                ? collect()
                : Ingredient::query()
                    ->whereIn('id', $ingredientIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            if ($ingredients->count() !== count($ingredientIds)) {
                throw ValidationException::withMessages([
                    'inventory' => [
                        'Riwayat bahan baku untuk refund tidak lengkap.',
                    ],
                ]);
            }

            $totalsByIngredient = [];
            foreach ($usages as $usage) {
                $quantityMilli = $this->toMilliUnits((string) $usage->quantity);
                $ingredientId = (int) $usage->ingredient_id;
                $totalsByIngredient[$ingredientId] =
                    ($totalsByIngredient[$ingredientId] ?? 0) + $quantityMilli;

                if ($totalsByIngredient[$ingredientId] > StockQuantity::MAX_MILLI) {
                    throw ValidationException::withMessages([
                        'inventory' => [
                            'Total stok yang dikembalikan melebihi kapasitas database.',
                        ],
                    ]);
                }
            }

            $runningStock = [];
            foreach ($ingredients as $ingredient) {
                $currentMilli = $this->toMilliUnits(
                    (string) $ingredient->current_stock
                );

                if (
                    ($totalsByIngredient[$ingredient->id] ?? 0)
                    > StockQuantity::MAX_MILLI - $currentMilli
                ) {
                    throw ValidationException::withMessages([
                        'inventory' => [
                            "Stok bahan baku {$ingredient->name} melebihi kapasitas database setelah refund.",
                        ],
                    ]);
                }

                $runningStock[$ingredient->id] = $currentMilli;
            }

            $restoredAt = now();

            // A header is always recorded, including zero-usage/no-consumption cases.
            $restoration = TransactionInventoryRestoration::create([
                'transaction_id' => $transaction->id,
                'refund_id' => $refund->id,
                'restored_by' => $actor->id,
                'restored_at' => $restoredAt,
            ]);

            $restoredMovementIds = [];
            foreach ($usages as $usage) {
                $ingredient = $ingredients->get($usage->ingredient_id);
                $quantityMilli = $this->toMilliUnits((string) $usage->quantity);
                $before = $runningStock[$ingredient->id];
                $after = $before + $quantityMilli;

                $movement = StockMovement::create([
                    'ingredient_id' => $ingredient->id,
                    'user_id' => $actor->id,
                    'type' => 'IN',
                    'quantity' => $this->formatMilliUnits($quantityMilli),
                    'stock_before' => $this->formatMilliUnits($before),
                    'stock_after' => $this->formatMilliUnits($after),
                    'reason' => 'Pengembalian stok refund ' . $transaction->invoice_number
                        . ' / pemakaian #' . $usage->id,
                    'movement_at' => $restoredAt,
                ]);

                TransactionIngredientRestoration::create([
                    'restoration_id' => $restoration->id,
                    'usage_id' => $usage->id,
                    'stock_movement_id' => $movement->id,
                    'quantity' => $usage->quantity,
                    'unit_snapshot' => $usage->unit_snapshot,
                ]);

                $runningStock[$ingredient->id] = $after;
                $restoredMovementIds[] = $movement->id;
            }

            foreach ($ingredients as $ingredient) {
                $ingredient->update([
                    'current_stock' => $this->formatMilliUnits(
                        $runningStock[$ingredient->id]
                    ),
                ]);
            }

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'TRANSACTION_REFUNDED',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'refund_id' => $refund->id,
                    'cash_shift_id' => $cashShift->id,
                    'cash_shift_number' => $cashShift->shift_number,
                    'invoice_number' => $transaction->invoice_number,
                    'amount' => $amount,
                    'method' => 'CASH',
                    'reason' => $refund->reason,
                    'original_payment_method' => $payment->method,
                    'stock_restored' => $usages->isNotEmpty(),
                    'inventory_restoration_id' => $restoration->id,
                    'restored_usage_count' => $usages->count(),
                    'restored_stock_movement_ids' => $restoredMovementIds,
                ],
                'created_at' => $restoredAt,
            ]);

            return $refund;
        }, 3);

        $refund->load('processor:id,name');

        return response()->json([
            'message' => 'Refund tunai berhasil dicatat.',
            'data' => [
                'id' => $refund->id,
                'amount' => $refund->amount,
                'cash_shift_id' => $refund->cash_shift_id,
                'method' => $refund->method,
                'reason' => $refund->reason,
                'refunded_at' => $refund->refunded_at,
                'processor' => $refund->processor ? [
                    'id' => $refund->processor->id,
                    'name' => $refund->processor->name,
                ] : null,
            ],
        ], 201);
    }

    private function toMilliUnits(string $value): int
    {
        $parsed = StockQuantity::parse($value);

        if ($parsed === null) {
            throw ValidationException::withMessages([
                'inventory' => [
                    'Format jumlah stok pada snapshot tidak valid.',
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
