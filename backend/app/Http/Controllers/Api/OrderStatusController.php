<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderStatusController extends Controller
{
    /**
     * Memperbarui status pesanan.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'order_status' => [
                'required',
                'in:PREPARING,READY,COMPLETED,CANCELLED',
            ],
        ]);

        $transaction = DB::transaction(function () use ($validated, $id, $request) {

            $transaction = Transaction::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $currentStatus = $transaction->order_status;
            $newStatus = $validated['order_status'];

            // Aturan perpindahan status pesanan.
            $allowedTransitions = [
                'NEW' => ['PREPARING', 'CANCELLED'],
                'PREPARING' => ['READY'],
                'READY' => ['COMPLETED'],
                'COMPLETED' => [],
                'CANCELLED' => [],
            ];

            // Validasi perpindahan status.
            if (!in_array(
                $newStatus,
                $allowedTransitions[$currentStatus] ?? [],
                true
            )) {
                throw ValidationException::withMessages([
                    'order_status' => [
                        "Status tidak dapat diubah dari {$currentStatus} menjadi {$newStatus}.",
                    ],
                ]);
            }

            // Transaksi lunas tidak boleh dibatalkan tanpa proses refund.
            if (
                $newStatus === 'CANCELLED' &&
                $transaction->payment_status === 'PAID'
            ) {
                throw ValidationException::withMessages([
                    'order_status' => [
                        'Transaksi yang sudah lunas tidak dapat dibatalkan melalui fitur ini.',
                    ],
                ]);
            }

            $updates = [
                'order_status' => $newStatus,
            ];

            // Simpan waktu penyelesaian.
            if ($newStatus === 'COMPLETED') {
                $updates['completed_at'] = now();
            }

            // Simpan waktu pembatalan.
            if ($newStatus === 'CANCELLED') {
                $updates['cancelled_at'] = now();
            }

            $transaction->update($updates);

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'UPDATE_ORDER_STATUS',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'before' => $currentStatus,
                    'after' => $newStatus,
                ],
                'created_at' => now(),
            ]);

            return $transaction;
        });

        $transaction->load([
            'items:id,transaction_id,product_id,item_type,temperature,product_name_snapshot,unit_price,quantity,subtotal',
            'items.product:id,name,sku,image_path',
            'payment:id,transaction_id,method,amount,reference_number,paid_at',
            'user:id,name',
        ]);

        return response()->json([
            'message' => 'Status pesanan berhasil diperbarui.',
            'data' => $this->transactionPayload($transaction),
        ]);
    }

    /**
     * Keep the status endpoint response aligned with the transaction API allowlist.
     */
    private function transactionPayload(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'invoice_number' => $transaction->invoice_number,
            'customer_name' => $transaction->customer_name,
            'sales_channel' => $transaction->sales_channel,
            'order_status' => $transaction->order_status,
            'payment_status' => $transaction->payment_status,
            'subtotal' => $transaction->subtotal,
            'discount' => $transaction->discount,
            'total' => $transaction->total,
            'notes' => $transaction->notes,
            'completed_at' => $transaction->completed_at?->toISOString(),
            'cancelled_at' => $transaction->cancelled_at?->toISOString(),
            'platform_deduction' => $transaction->platform_deduction,
            'net_payout' => $transaction->net_payout,
            'payout_status' => $transaction->payout_status,
            'payout_date' => $transaction->payout_date?->toISOString(),
            'created_at' => $transaction->created_at?->toISOString(),
            'updated_at' => $transaction->updated_at?->toISOString(),
            'items' => $transaction->items->map(fn ($item) => [
                'id' => $item->id,
                'item_type' => $item->item_type,
                'temperature' => $item->temperature,
                'product_name_snapshot' => $item->product_name_snapshot,
                'unit_price' => $item->unit_price,
                'quantity' => $item->quantity,
                'subtotal' => $item->subtotal,
                'product' => $item->product ? [
                    'id' => $item->product->id,
                    'name' => $item->product->name,
                    'sku' => $item->product->sku,
                    'image_path' => $item->product->image_path,
                ] : null,
            ])->values(),
            'payment' => $transaction->payment ? [
                'id' => $transaction->payment->id,
                'method' => $transaction->payment->method,
                'amount' => $transaction->payment->amount,
                'reference_number' => $transaction->payment->reference_number,
                'paid_at' => $transaction->payment->paid_at?->toISOString(),
            ] : null,
            'user' => $transaction->user ? [
                'id' => $transaction->user->id,
                'name' => $transaction->user->name,
            ] : null,
        ];
    }
}