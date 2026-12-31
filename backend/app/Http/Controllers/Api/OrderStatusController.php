<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\AuditLog;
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
                'action' => 'ORDER_STATUS_CHANGED',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'invoice_number' => $transaction->invoice_number,
                    'from' => $currentStatus,
                    'to' => $newStatus,
                ],
                'created_at' => now(),
            ]);

            return $transaction;
        });

        return response()->json([
            'message' => 'Status pesanan berhasil diperbarui.',
            // Status mutation permission does not grant transaction.view.
            'data' => [
                'id' => $transaction->id,
                'order_status' => $transaction->order_status,
            ],
        ]);
    }
}