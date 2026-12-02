<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CashierShift;
use App\Models\CashDrawerMovement;
use App\Models\Ingredient;
use App\Models\StockMovement;
use App\Models\Transaction;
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

            if (
                $amount <= 0 ||
                $amount !== (int) $transaction->total ||
                !in_array($payment->method, ['CASH', 'QRIS', 'TRANSFER'], true)
            ) {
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

            $cashierShift = CashierShift::query()
                ->where('user_id', $actor->id)
                ->where('status', 'OPEN')
                ->lockForUpdate()
                ->first();

            if (!$cashierShift) {
                throw ValidationException::withMessages([
                    'shift' => [
                        'Buka shift kasir terlebih dahulu sebelum memproses refund tunai.',
                    ],
                ]);
            }

            $availableCash = \App\Support\CashDrawerBalance::calculate($cashierShift);
            if ($amount > $availableCash) {
                throw ValidationException::withMessages([
                    'cash' => [
                        'Saldo kas laci tidak mencukupi untuk membayar refund tunai.',
                    ],
                ]);
            }

            $refundedAt = now();

            $refund = $transaction->refund()->create([
                'processed_by' => $actor->id,
                'cashier_shift_id' => $cashierShift->id,
                'amount' => $amount,
                'method' => 'CASH',
                'reason' => $reason,
                'refunded_at' => $refundedAt,
            ]);

            CashDrawerMovement::create([
                'cashier_shift_id' => $cashierShift->id,
                'user_id' => $actor->id,
                'refund_id' => $refund->id,
                'type' => 'OUT',
                'amount' => $amount,
                'reason' => 'Refund tunai invoice ' . $transaction->invoice_number,
                'movement_at' => $refundedAt,
            ]);

            $transaction->update([
                'payment_status' => 'REFUNDED',
            ]);

            $usage = $transaction->stockUsage()
                ->with(['items.stockMovement'])
                ->first();

            $usageItems = $usage?->items ?? collect();
            $restoredItemCount = 0;

            if ($usageItems->isNotEmpty()) {
                $ingredientIds = $usageItems
                    ->pluck('ingredient_id')
                    ->unique()
                    ->sort()
                    ->values();

                $ingredients = Ingredient::query()
                    ->whereIn('id', $ingredientIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($usageItems->sortBy('ingredient_id') as $usageItem) {
                    $originalMovement = $usageItem->stockMovement;
                    $ingredient = $ingredients->get($usageItem->ingredient_id);

                    if (
                        !$originalMovement ||
                        $originalMovement->type !== 'OUT' ||
                        (int) $originalMovement->transaction_id !== (int) $transaction->id ||
                        !$ingredient
                    ) {
                        throw ValidationException::withMessages([
                            'stock' => [
                                'Data pemakaian bahan tidak konsisten. Refund dibatalkan agar stok tidak salah.',
                            ],
                        ]);
                    }

                    $before = $this->toMilliUnits($ingredient->current_stock);
                    $quantity = $this->toMilliUnits($usageItem->quantity);
                    $movementQuantity = $this->toMilliUnits(
                        $originalMovement->quantity
                    );

                    /*
                     * Treat the usage record and its source OUT movement as
                     * one immutable accounting fact. Never restore stock from
                     * mismatched or already-reversed ledger data.
                     */
                    if (
                        (int) $originalMovement->ingredient_id !== (int) $usageItem->ingredient_id ||
                        $originalMovement->refund_id !== null ||
                        $originalMovement->reverses_movement_id !== null ||
                        $movementQuantity === null ||
                        $movementQuantity !== $quantity
                    ) {
                        throw ValidationException::withMessages([
                            'stock' => [
                                'Catatan pergerakan stok tidak cocok dengan pemakaian bahan. Refund dibatalkan.',
                            ],
                        ]);
                    }

                    if (
                        $before === null ||
                        $quantity === null ||
                        ($before + $quantity) > 99999999999999
                    ) {
                        throw ValidationException::withMessages([
                            'stock' => [
                                'Pemulihan stok melebihi kapasitas penyimpanan.',
                            ],
                        ]);
                    }

                    $after = $before + $quantity;
                    $ingredient->update([
                        'current_stock' => $this->formatMilliUnits($after),
                    ]);

                    StockMovement::create([
                        'ingredient_id' => $ingredient->id,
                        'transaction_id' => $transaction->id,
                        'refund_id' => $refund->id,
                        'reverses_movement_id' => $originalMovement->id,
                        'user_id' => $actor->id,
                        'type' => 'IN',
                        'quantity' => $this->formatMilliUnits($quantity),
                        'stock_before' => $this->formatMilliUnits($before),
                        'stock_after' => $this->formatMilliUnits($after),
                        'reason' => 'Pemulihan stok refund invoice ' . $transaction->invoice_number,
                        'movement_at' => now(),
                    ]);

                    $restoredItemCount++;
                }
            }

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'TRANSACTION_REFUNDED',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'refund_id' => $refund->id,
                    'cashier_shift_id' => $cashierShift->id,
                    'invoice_number' => $transaction->invoice_number,
                    'amount' => $amount,
                    'method' => 'CASH',
                    'reason' => $refund->reason,
                    'original_payment_method' => $payment->method,
                    'stock_restored' => $restoredItemCount > 0,
                    'stock_restored_item_count' => $restoredItemCount,
                ],
                'created_at' => now(),
            ]);

            return $refund;
        });

        return response()->json([
            'message' => 'Refund tunai berhasil dicatat.',
            'data' => $refund->load('processor:id,name'),
        ], 201);
    }

    private function toMilliUnits(mixed $value): ?int
    {
        $value = trim((string) $value);

        if (!preg_match('/^(\\d{1,11})(?:\\.(\\d{1,3}))?$/', $value, $matches)) {
            return null;
        }

        $whole = (int) $matches[1];
        $fraction = (int) str_pad($matches[2] ?? '', 3, '0');

        return ($whole * 1000) + $fraction;
    }

    private function formatMilliUnits(int $value): string
    {
        return intdiv($value, 1000) . '.' . str_pad(
            (string) ($value % 1000),
            3,
            '0',
            STR_PAD_LEFT
        );
    }
}