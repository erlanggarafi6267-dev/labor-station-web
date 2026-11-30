<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\StockMovement;
use App\Models\Transaction;
use App\Models\TransactionInventoryRestoration;
use App\Models\TransactionIngredientRestoration;
use App\Models\TransactionIngredientUsage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RefundController extends Controller
{
    public function store(Request $request, string $id): JsonResponse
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
            $reason
        ) {
            /*
             * Lock actor terlebih dahulu.
             * Pengaturan permission juga mengunci row user target.
             */
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            /*
             * Recheck permission di dalam transaksi.
             * Jangan hanya mengandalkan pemeriksaan middleware.
             */
            if (!$actor->hasPermission('transaction.refund')) {
                abort(403, 'Kamu tidak memiliki izin untuk memproses refund.');
            }

            /*
             * Lock transaksi setelah actor.
             * PaymentController menggunakan urutan yang sama.
             */
            $transaction = Transaction::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
             * Payment tidak boleh berubah selama transaksi refund
             * karena row transaksi sudah dikunci dan semua jalur
             * pembayaran harus mengunci row transaksi yang sama.
             */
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

            $refund = $transaction->refund()->create([
                'processed_by' => $actor->id,
                'amount' => $amount,
                'method' => 'CASH',
                'reason' => $reason,
                'refunded_at' => now(),
            ]);

            $transaction->update([
                'payment_status' => 'REFUNDED',
            ]);

            // Restore only immutable usage snapshots from this transaction.
            // Never recalculate from current product or recipe configuration.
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

                if ($totalsByIngredient[$ingredientId] > self::MAX_STOCK_MILLI) {
                    throw ValidationException::withMessages([
                        'inventory' => [
                            'Total stok yang dikembalikan melebihi kapasitas database.',
                        ],
                    ]);
                }
            }

            $runningStock = [];
            foreach ($ingredients as $ingredient) {
                $currentMilli = $this->toMilliUnits((string) $ingredient->current_stock);

                if (
                    ($totalsByIngredient[$ingredient->id] ?? 0)
                    > self::MAX_STOCK_MILLI - $currentMilli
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
            // A restoration header is recorded even for transactions with no
            // consumption snapshot or an explicitly confirmed zero usage.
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
                'created_at' => now(),
            ]);

            return $refund;
        });

        $refund->load('processor:id,name');

        return response()->json([
            'message' => 'Refund tunai berhasil dicatat.',
            'data' => [
                'id' => $refund->id,
                'amount' => $refund->amount,
                'method' => $refund->method,
                'reason' => $refund->reason,
                'refunded_at' => $refund->refunded_at,
                'processor' => $refund->processor ? [
                    'id' => $refund->processor->id,
                    'name' => $refund->processor->name,
                ] : null,
            ],
        ], 201);
        private const MAX_STOCK_MILLI = 99999999999999;

    private function toMilliUnits(string $value): int
    {
        if (!preg_match('/\\A(\\d{1,11})(?:\\.(\\d{1,3}))?\\z/', $value, $matches)) {
            throw ValidationException::withMessages([
                'inventory' => [
                    'Format jumlah stok pada snapshot tidak valid.',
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
}