<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\StockMovement;
use App\Models\Refund;
use App\Models\Transaction;
use App\Models\TransactionIngredientRestoration;
use App\Models\TransactionIngredientUsage;
use App\Models\TransactionInventoryConsumption;
use App\Models\TransactionInventoryRestoration;
use App\Models\User;
use App\Support\StockQuantity;
use App\Support\StockCost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RefundController extends Controller
{
    public function store(Request $request, string $id): JsonResponse
    {
        // Deny before validating the refund reason to prevent unauthorized
        // callers from probing accepted input constraints.
        $preflightActor = User::query()
            ->with('role')
            ->findOrFail((int) $request->user()->id);

        if (!$preflightActor->hasPermission('transaction.refund')) {
            abort(403, 'Kamu tidak memiliki izin untuk memproses refund.');
        }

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

            $legacyUsage = $transaction->stockUsage()
                ->with(['items.stockMovement'])
                ->lockForUpdate()
                ->first();

            $inventoryConsumption = TransactionInventoryConsumption::query()
                ->where('transaction_id', $transaction->id)
                ->lockForUpdate()
                ->first();

            if ($legacyUsage && $inventoryConsumption) {
                abort(409, 'Transaksi memiliki catatan pemakaian stok legacy dan inventaris baru. Refund diblokir untuk rekonsiliasi manual.');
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

            $usageItems = $legacyUsage?->items ?? collect();
            $restoredItemCount = 0;
            $inventoryRestorationId = null;

            if ($inventoryConsumption) {
                $usageRecords = TransactionIngredientUsage::query()
                    ->where('consumption_id', $inventoryConsumption->id)
                    ->orderBy('ingredient_id')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $transactionItems = $transaction->items()
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $movementIds = $usageRecords->pluck('stock_movement_id')->filter()->unique()->values();
                $originalMovements = empty($movementIds->all())
                    ? collect()
                    : StockMovement::query()
                        ->whereIn('id', $movementIds)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                $ingredientIds = $usageRecords
                    ->pluck('ingredient_id')
                    ->unique()
                    ->sort()
                    ->values();

                $ingredients = $ingredientIds->isEmpty()
                    ? collect()
                    : Ingredient::query()
                        ->whereIn('id', $ingredientIds)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                $runningStock = [];
                $runningAverageCostCents = [];

                foreach ($usageRecords as $usageRecord) {
                    $ingredient = $ingredients->get($usageRecord->ingredient_id);
                    $originalMovement = $originalMovements->get($usageRecord->stock_movement_id);
                    $transactionItem = $transactionItems->get($usageRecord->transaction_item_id);
                    $quantity = $this->toMilliUnits($usageRecord->quantity);
                    $movementQuantity = $originalMovement
                        ? $this->toMilliUnits($originalMovement->quantity)
                        : null;
                    $unitCostSnapshotCents = $usageRecord->unit_cost_snapshot_cents === null
                        ? null
                        : (int) $usageRecord->unit_cost_snapshot_cents;
                    $lineCostSnapshotCents = $usageRecord->line_cost_snapshot_cents === null
                        ? null
                        : (int) $usageRecord->line_cost_snapshot_cents;
                    $costSnapshotValid = ($unitCostSnapshotCents === null)
                        === ($lineCostSnapshotCents === null);

                    if (
                        $costSnapshotValid
                        && $unitCostSnapshotCents !== null
                        && ($unitCostSnapshotCents < 0 || $lineCostSnapshotCents < 0)
                    ) {
                        $costSnapshotValid = false;
                    }

                    if ($costSnapshotValid && $unitCostSnapshotCents !== null && $quantity !== null) {
                        try {
                            $costSnapshotValid = StockCost::calculateLineCostCents(
                                $quantity,
                                $unitCostSnapshotCents
                            ) === $lineCostSnapshotCents;
                        } catch (\OverflowException) {
                            $costSnapshotValid = false;
                        }
                    }

                    if (
                        !$ingredient
                        || !$originalMovement
                        || !$transactionItem
                        || $usageRecord->transaction_item_name_snapshot !== $transactionItem->product_name_snapshot
                        || $usageRecord->temperature_snapshot !== $transactionItem->temperature
                        || $originalMovement->type !== 'OUT'
                        || (int) $originalMovement->transaction_id !== (int) $transaction->id
                        || (int) $originalMovement->ingredient_id !== (int) $usageRecord->ingredient_id
                        || $originalMovement->refund_id !== null
                        || $originalMovement->reverses_movement_id !== null
                        || $quantity === null
                        || $quantity <= 0
                        || $movementQuantity !== $quantity
                        || $usageRecord->unit_snapshot !== $ingredient->unit
                        || !$costSnapshotValid
                        || TransactionIngredientRestoration::query()
                            ->where('usage_id', $usageRecord->id)
                            ->exists()
                    ) {
                        throw ValidationException::withMessages([
                            'stock' => [
                                'Snapshot pemakaian inventaris tidak konsisten atau satuan bahan berubah. Refund dibatalkan agar stok tidak salah.',
                            ],
                        ]);
                    }

                    $runningStock[$ingredient->id] ??= $this->toMilliUnits($ingredient->current_stock);
                    if (!array_key_exists($ingredient->id, $runningAverageCostCents)) {
                        $existingCostRaw = $ingredient->getRawOriginal('average_unit_cost');
                        $existingCostCents = StockCost::parseMoneyCents($existingCostRaw);

                        if ($existingCostRaw !== null && $existingCostCents === null) {
                            throw ValidationException::withMessages([
                                'stock' => ['Cost basis bahan baku tidak valid; refund dibatalkan sampai data direkonsiliasi.'],
                            ]);
                        }

                        $runningAverageCostCents[$ingredient->id] = $existingCostCents;
                    }

                    if ($runningStock[$ingredient->id] === null) {
                        throw ValidationException::withMessages([
                            'stock' => ['Saldo bahan baku tidak valid; refund dibatalkan.'],
                        ]);
                    }

                    if ($unitCostSnapshotCents === null) {
                        // The returned stock has no trustworthy historical cost.
                        // Never value it using a later average established after the sale.
                        $runningAverageCostCents[$ingredient->id] = null;
                    } else {
                        try {
                            $runningAverageCostCents[$ingredient->id] = StockCost::weightedAverageCostCents(
                                $runningStock[$ingredient->id],
                                $runningAverageCostCents[$ingredient->id],
                                $quantity,
                                $unitCostSnapshotCents
                            );
                        } catch (\OverflowException) {
                            throw ValidationException::withMessages([
                                'stock' => [
                                    'Pemulihan biaya persediaan melebihi batas perhitungan yang aman.',
                                ],
                            ]);
                        }
                    }

                    if (
                        $runningStock[$ingredient->id] === null
                        || ($runningStock[$ingredient->id] + $quantity) > StockQuantity::MAX_MILLI
                    ) {
                        throw ValidationException::withMessages([
                            'stock' => ['Pemulihan stok melebihi kapasitas penyimpanan.'],
                        ]);
                    }

                    $runningStock[$ingredient->id] += $quantity;
                }

                $restoration = TransactionInventoryRestoration::create([
                    'transaction_id' => $transaction->id,
                    'refund_id' => $refund->id,
                    'restored_by' => $actor->id,
                    'restored_at' => now(),
                ]);
                $inventoryRestorationId = $restoration->id;

                $movementRunningStock = [];
                foreach ($ingredients as $ingredient) {
                    $movementRunningStock[$ingredient->id] = $this->toMilliUnits(
                        $ingredient->current_stock
                    );
                }

                foreach ($usageRecords as $usageRecord) {
                    $ingredient = $ingredients->get($usageRecord->ingredient_id);
                    $originalMovement = $originalMovements->get($usageRecord->stock_movement_id);
                    $quantity = $this->toMilliUnits($usageRecord->quantity);
                    // Re-read each ledger row's own immutable COGS snapshot.
                    // The validation pass above iterates separately; reusing its
                    // last loop variables would copy one ingredient's cost to all restorations.
                    $unitCostSnapshotCents = $usageRecord->unit_cost_snapshot_cents === null
                        ? null
                        : (int) $usageRecord->unit_cost_snapshot_cents;
                    $lineCostSnapshotCents = $usageRecord->line_cost_snapshot_cents === null
                        ? null
                        : (int) $usageRecord->line_cost_snapshot_cents;
                    $before = $movementRunningStock[$ingredient->id];
                    $after = $before + $quantity;
                    $movementRunningStock[$ingredient->id] = $after;

                    $movement = StockMovement::create([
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

                    TransactionIngredientRestoration::create([
                        'restoration_id' => $restoration->id,
                        'usage_id' => $usageRecord->id,
                        'stock_movement_id' => $movement->id,
                        'quantity' => $this->formatMilliUnits($quantity),
                        'unit_snapshot' => $usageRecord->unit_snapshot,
                        'unit_cost_snapshot_cents' => $unitCostSnapshotCents,
                        'line_cost_snapshot_cents' => $lineCostSnapshotCents,
                    ]);

                    $restoredItemCount++;
                }

                foreach ($ingredients as $ingredient) {
                    if (!isset($runningStock[$ingredient->id])) {
                        continue;
                    }

                    $ingredient->update([
                        'current_stock' => $this->formatMilliUnits($runningStock[$ingredient->id]),
                        'average_unit_cost' => StockCost::formatMoneyCents(
                            $runningAverageCostCents[$ingredient->id] ?? null
                        ),
                    ]);
                }
            } elseif ($usageItems->isNotEmpty()) {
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
                        ($before + $quantity) > StockQuantity::MAX_MILLI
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
                    'invoice_number' => $transaction->invoice_number,
                    'amount' => $amount,
                    'method' => 'CASH',
                    'reason' => $refund->reason,
                    'original_payment_method' => $payment->method,
                    'stock_restored' => $restoredItemCount > 0,
                    'stock_restored_item_count' => $restoredItemCount,
                    'inventory_restoration_id' => $inventoryRestorationId,
                    'inventory_consumption_recorded' => $inventoryConsumption !== null,
                ],
                'created_at' => now(),
            ]);

            return $refund;
        });

        return response()->json([
            'message' => 'Refund tunai berhasil dicatat.',
            'data' => $this->refundPayload($refund->load('processor:id,name')),
        ], 201);
    }


    /**
     * Stable public response contract; internal transaction and actor keys stay private.
     *
     * @return array<string, mixed>
     */
    private function refundPayload(Refund $refund): array
    {
        return [
            'id' => $refund->id,
            'amount' => $refund->amount,
            'method' => $refund->method,
            'reason' => $refund->reason,
            'refunded_at' => $refund->refunded_at?->toIso8601String(),
            'created_at' => $refund->created_at?->toIso8601String(),
            'processor' => $refund->relationLoaded('processor') && $refund->processor ? [
                'id' => $refund->processor->id,
                'name' => $refund->processor->name,
            ] : null,
        ];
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