<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderStatusController extends Controller
{
    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'order_status' => [
                'required',
                'in:PREPARING,READY,COMPLETED,CANCELLED',
            ],
        ]);

        $actorId = (int) $request->user()->id;

        $transaction = DB::transaction(function () use (
            $validated,
            $id,
            $actorId
        ) {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('transaction.status.update')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk memperbarui status pesanan.'
                );
            }

            $transaction = Transaction::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $currentStatus = $transaction->order_status;
            $newStatus = $validated['order_status'];

            if ($newStatus === 'COMPLETED') {
                throw ValidationException::withMessages([
                    'order_status' => [
                        'Penyelesaian pesanan wajib menggunakan endpoint Owner agar pemakaian stok tercatat secara atomik.',
                    ],
                ]);
            }

            $allowedTransitions = [
                'NEW' => ['PREPARING', 'CANCELLED'],
                'PREPARING' => ['READY'],
                'READY' => ['COMPLETED'],
                'COMPLETED' => [],
                'CANCELLED' => [],
            ];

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

            if (
                $newStatus === 'COMPLETED' &&
                $transaction->payment_status !== 'PAID'
            ) {
                throw ValidationException::withMessages([
                    'order_status' => [
                        'Pesanan hanya dapat diselesaikan setelah pembayaran berstatus PAID.',
                    ],
                ]);
            }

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

            $updates = ['order_status' => $newStatus];

            if ($newStatus === 'COMPLETED') {
                $updates['completed_at'] = now();
            }

            if ($newStatus === 'CANCELLED') {
                $updates['cancelled_at'] = now();
            }

            $transaction->update($updates);

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'TRANSACTION_STATUS_CHANGED',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'invoice_number' => $transaction->invoice_number,
                    'from_status' => $currentStatus,
                    'to_status' => $newStatus,
                ],
                'created_at' => now(),
            ]);

            return $transaction;
        });

        $transaction->load([
            'items:id,transaction_id,product_id,item_type,temperature,product_name_snapshot,unit_price,quantity,subtotal',
            'payment:id,transaction_id,method,amount,cash_received,change_amount,paid_at',
            'user:id,name',
        ]);

        return response()->json([
            'message' => 'Status pesanan berhasil diperbarui.',
            'data' => $this->transactionPayload($transaction),
        ]);
    }

    /**
     * Respons explicit allowlist agar atribut internal tidak terserialisasi.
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
            'completed_at' => $transaction->completed_at,
            'cancelled_at' => $transaction->cancelled_at,
            'created_at' => $transaction->created_at,
            'updated_at' => $transaction->updated_at,
            'items' => $transaction->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'item_type' => $item->item_type,
                'temperature' => $item->temperature,
                'product_name_snapshot' => $item->product_name_snapshot,
                'unit_price' => $item->unit_price,
                'quantity' => $item->quantity,
                'subtotal' => $item->subtotal,
            ])->values(),
            'payment' => $transaction->payment ? [
                'id' => $transaction->payment->id,
                'method' => $transaction->payment->method,
                'amount' => $transaction->payment->amount,
                'cash_received' => $transaction->payment->cash_received,
                'change_amount' => $transaction->payment->change_amount,
                'paid_at' => $transaction->payment->paid_at,
            ] : null,
            'user' => $transaction->user ? [
                'id' => $transaction->user->id,
                'name' => $transaction->user->name,
            ] : null,
        ];
    }
}
