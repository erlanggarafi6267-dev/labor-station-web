<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Promotion;
use App\Models\PromotionRedemption;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    public function store(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'method' => [
                'required',
                'in:CASH,QRIS,TRANSFER,GRAB_PLATFORM',
            ],
            'cash_received' => [
                'nullable',
                'required_if:method,CASH',
                'integer',
                'min:0',
                'max:9223372036854775807',
            ],
            'reference_number' => [
                'nullable',
                'string',
                'max:100',
            ],
        ]);

        $actorId = (int) $request->user()->id;

        $transaction = DB::transaction(function () use (
            $id,
            $validated,
            $actorId
        ) {
            /*
             * Lock actor terlebih dahulu.
             * Urutan ini disamakan dengan RefundController dan
             * UserPermissionController untuk sinkronisasi RBAC.
             */
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            /*
             * Periksa ulang permission dari database.
             * Middleware tetap menjadi lapisan otorisasi pertama.
             */
            if (!$actor->hasPermission('transaction.payment')) {
                abort(403, 'Kamu tidak memiliki izin untuk memproses pembayaran.');
            }

            /*
             * Lock transaksi setelah actor.
             */
            $transaction = Transaction::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if ($transaction->order_status === 'CANCELLED') {
                throw ValidationException::withMessages([
                    'transaction' => [
                        'Transaksi yang dibatalkan tidak dapat dibayar.',
                    ],
                ]);
            }

            if (
                $transaction->sales_channel === 'GRABFOOD' &&
                $validated['method'] !== 'GRAB_PLATFORM'
            ) {
                throw ValidationException::withMessages([
                    'method' => [
                        'Transaksi GrabFood harus menggunakan GRAB_PLATFORM.',
                    ],
                ]);
            }

            if (
                $transaction->sales_channel === 'OFFLINE' &&
                $validated['method'] === 'GRAB_PLATFORM'
            ) {
                throw ValidationException::withMessages([
                    'method' => [
                        'Metode GRAB_PLATFORM hanya untuk transaksi GrabFood.',
                    ],
                ]);
            }

            if ($transaction->payment_status === 'PAID') {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Transaksi ini sudah dibayar.',
                    ],
                ]);
            }

            if ($transaction->payment_status !== 'UNPAID') {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Status pembayaran transaksi tidak valid.',
                    ],
                ]);
            }

            $total = (int) $transaction->total;

            if ($total <= 0) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Total transaksi harus lebih dari nol.',
                    ],
                ]);
            }

            if ($transaction->payment()->exists()) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Catatan pembayaran untuk transaksi ini sudah ada.',
                    ],
                ]);
            }

            $cashReceived = null;
            $changeAmount = null;

            if ($validated['method'] === 'CASH') {
                $cashReceived = (int) $validated['cash_received'];

                if ($cashReceived < $total) {
                    throw ValidationException::withMessages([
                        'cash_received' => [
                            'Uang yang diterima kurang dari total pembayaran.',
                        ],
                    ]);
                }

                $changeAmount = $cashReceived - $total;
            }

            if ($transaction->promotion_id !== null) {
                $redemption = PromotionRedemption::query()
                    ->where('transaction_id', $transaction->id)
                    ->lockForUpdate()
                    ->first();

                if (!$redemption || $redemption->status !== 'RESERVED') {
                    throw ValidationException::withMessages([
                        'promotion_code' => [
                            'Reservasi promosi untuk transaksi ini tidak valid atau sudah digunakan.',
                        ],
                    ]);
                }

                $now = now();

                // An active reservation is honored even if the promotion is
                // edited or reaches its end time while the cashier is paying.
                // If the reservation expired, revalidate availability first.
                if (
                    $redemption->reserved_until === null
                    || $redemption->reserved_until->lte($now)
                ) {
                    $promotion = Promotion::query()
                        ->lockForUpdate()
                        ->findOrFail($transaction->promotion_id);

                    if (
                        !$promotion->is_active
                        || $now->lt($promotion->starts_at)
                        || ($promotion->ends_at && $now->gt($promotion->ends_at))
                    ) {
                        throw ValidationException::withMessages([
                            'promotion_code' => [
                                'Reservasi promosi telah kedaluwarsa dan kode tidak lagi berlaku.',
                            ],
                        ]);
                    }

                    $activeUsageCount = PromotionRedemption::query()
                        ->where('promotion_id', $promotion->id)
                        ->where('id', '!=', $redemption->id)
                        ->where(function ($usageQuery) use ($now) {
                            $usageQuery
                                ->where('status', 'REDEEMED')
                                ->orWhere(function ($reservedQuery) use ($now) {
                                    $reservedQuery
                                        ->where('status', 'RESERVED')
                                        ->where('reserved_until', '>', $now);
                                });
                        })
                        ->count();

                    if (
                        $promotion->usage_limit !== null
                        && $activeUsageCount >= (int) $promotion->usage_limit
                    ) {
                        throw ValidationException::withMessages([
                            'promotion_code' => [
                                'Kuota promosi sudah digunakan oleh transaksi lain.',
                            ],
                        ]);
                    }
                }

                $redemption->update([
                    'status' => 'REDEEMED',
                    'reserved_until' => null,
                    'redeemed_at' => $now,
                ]);
            }

            $payment = $transaction->payment()->create([
                'verified_by' => $actor->id,
                'method' => $validated['method'],
                'amount' => $total,
                'cash_received' => $cashReceived,
                'change_amount' => $changeAmount,
                'reference_number' => $validated['reference_number'] ?? null,
                'paid_at' => now(),
            ]);

            $transaction->update([
                'payment_status' => 'PAID',
            ]);

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'TRANSACTION_PAYMENT_RECORDED',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'invoice_number' => $transaction->invoice_number,
                    'payment_id' => $payment->id,
                    'method' => $payment->method,
                    'amount' => $payment->amount,
                    'cash_received' => $payment->cash_received,
                    'change_amount' => $payment->change_amount,
                    'promotion_id' => $transaction->promotion_id,
                    'promotion_code' => $transaction->promotion_code_snapshot,
                    'discount' => $transaction->discount,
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

            // A cashier who just recorded a CASH payment needs the server-
            // calculated change for the customer receipt. Keep the verifier
            // identity private and keep tender fields hidden for non-cash
            // payment methods and all other transaction read endpoints.
            if ($payment?->method === 'CASH') {
                $payment->makeVisible([
                    'cash_received',
                    'change_amount',
                ]);
            }

            $payment?->makeHidden(['verified_by']);
        }

        return response()->json([
            'message' => 'Pembayaran berhasil dicatat.',
            'data' => $transaction,
        ], 201);
    }
}