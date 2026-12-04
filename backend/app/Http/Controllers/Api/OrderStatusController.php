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
    /**
     * Memperbarui status pesanan.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        // Authorization precedes validation, including the special COMPLETED
        // transition response, to prevent unauthorized payload probing.
        $preflightActor = User::query()
            ->with('role')
            ->findOrFail((int) $request->user()->id);

        if (!$preflightActor->hasPermission('transaction.status.update')) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk memperbarui status pesanan.'
            );
        }

        $validated = $request->validate([
            'order_status' => [
                'required',
                'in:PREPARING,READY,COMPLETED,CANCELLED',
            ],
        ]);

        if ($validated['order_status'] === 'COMPLETED') {
            throw ValidationException::withMessages([
                'order_status' => [
                    'Status COMPLETED hanya dapat ditetapkan melalui penyelesaian pesanan yang mencatat pemakaian inventaris.',
                ],
            ]);
        }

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

            // A refunded order is financially closed. Keep its original
            // fulfillment status for history, but never allow preparation
            // or any later lifecycle transition after the refund.
            if (
                $transaction->payment_status === 'REFUNDED' ||
                $transaction->refund()->exists()
            ) {
                throw ValidationException::withMessages([
                    'order_status' => [
                        'Pesanan yang sudah direfund tidak dapat diproses lagi.',
                    ],
                ]);
            }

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

            // Completion requires both the PAID state and its matching
            // immutable payment record, not a status flag by itself.
            if ($newStatus === 'COMPLETED') {
                if ($transaction->payment_status !== 'PAID') {
                    throw ValidationException::withMessages([
                        'order_status' => [
                            'Pesanan hanya dapat diselesaikan setelah pembayaran berstatus PAID.',
                        ],
                    ]);
                }

                $payment = $transaction->payment()->first();
                $expectedMethod = $transaction->sales_channel === 'GRABFOOD'
                    ? 'GRAB_PLATFORM'
                    : null;

                if (
                    !$payment ||
                    (int) $payment->amount !== (int) $transaction->total ||
                    ($expectedMethod !== null && $payment->method !== $expectedMethod) ||
                    ($expectedMethod === null && $payment->method === 'GRAB_PLATFORM')
                ) {
                    throw ValidationException::withMessages([
                        'order_status' => [
                            'Catatan pembayaran tidak valid untuk menyelesaikan pesanan.',
                        ],
                    ]);
                }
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
                'user_id' => $actor->id,
                'action' => 'UPDATE_TRANSACTION_STATUS',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'invoice_number' => $transaction->invoice_number,
                    'before' => $currentStatus,
                    'after' => $newStatus,
                ],
                'created_at' => now(),
            ]);

            return $transaction;
        });

        $transaction->load([
            'items',
            'payment',
            'user:id,name',
        ]);

        $isOwner = User::query()
            ->whereKey($actorId)
            ->whereHas('role', fn ($query) => $query->where('slug', 'owner'))
            ->exists();

        $payment = $transaction->getRelation('payment');

        if ($isOwner) {
            $payment?->makeVisible([
                'cash_received',
                'change_amount',
                'verified_by',
            ]);
        } else {
            $transaction->makeHidden([
                'platform_deduction',
                'net_payout',
                'payout_status',
                'payout_date',
            ]);

            $payment?->makeHidden([
                'cash_received',
                'change_amount',
                'verified_by',
            ]);
        }

        return response()->json([
            'message' => 'Status pesanan berhasil diperbarui.',
            'data' => $transaction,
        ]);
    }
}