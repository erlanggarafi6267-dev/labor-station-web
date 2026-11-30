<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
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

        $actorId = (int) $request->user()->id;

        $transaction = DB::transaction(function () use (
            $validated,
            $id,
            $actorId
        ) {
            /*
             * SECURITY:
             * Lock user terlebih dahulu agar perubahan permission
             * tersinkronisasi dengan proses perubahan status.
             */
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            /*
             * SECURITY:
             * Verifikasi ulang permission di dalam transaksi.
             * Jangan hanya mengandalkan middleware.
             */
            if (!$actor->hasPermission('transaction.status.update')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk memperbarui status pesanan.'
                );
            }

            /*
             * Lock transaksi setelah actor berhasil diverifikasi.
             */
            $transaction = Transaction::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $currentStatus = $transaction->order_status;
            $newStatus = $validated['order_status'];

            if ($transaction->payment_status === 'REFUNDED') {
                throw ValidationException::withMessages([
                    'order_status' => [
                        'Status pesanan tidak dapat diubah setelah transaksi direfund.',
                    ],
                ]);
            }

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

            // Pesanan hanya dapat diselesaikan setelah pembayaran terkonfirmasi PAID.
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

            return $transaction;
        });

        $transaction->load([
            'items:id,transaction_id,product_id,item_type,temperature,product_name_snapshot,unit_price,quantity,subtotal',
            'payment:id,transaction_id,method,amount,paid_at',
            'user:id,name',
        ]);

        // Batasi response status untuk kebutuhan UI operasional.
        $transaction->makeHidden([
            'user_id',
            'notes',
            'platform_deduction',
            'net_payout',
            'payout_status',
            'payout_date',
        ]);
        $transaction->payment?->makeHidden([
            'transaction_id',
            'verified_by',
        ]);

        return response()->json([
            'message' => 'Status pesanan berhasil diperbarui.',
            'data' => $transaction,
        ]);
    }
}