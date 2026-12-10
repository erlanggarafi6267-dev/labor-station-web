<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Transaction;
use Illuminate\Support\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GrabFoodPayoutController extends Controller
{
    /**
     * Mencatat pencairan dana GrabFood.
     */
    public function store(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'platform_deduction' => [
                'required',
                'integer',
                'min:0',
                'max:' . PHP_INT_MAX,
            ],
            'payout_date' => [
                'nullable',
                'date',
                'before_or_equal:today',
            ],
        ]);

        $transaction = DB::transaction(function () use (
            $id,
            $validated,
            $request
        ) {
            $transaction = Transaction::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if ($transaction->sales_channel !== 'GRABFOOD') {
                throw ValidationException::withMessages([
                    'transaction' => [
                        'Pencairan hanya berlaku untuk transaksi GrabFood.',
                    ],
                ]);
            }

            if ($transaction->payment_status !== 'PAID') {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Pembayaran pelanggan GrabFood belum dikonfirmasi.',
                    ],
                ]);
            }

            // Treat the payment record as the financial source of truth as well
            // as the denormalized status flag. Refuse payouts for inconsistent rows.
            $payment = $transaction->payment()
                ->lockForUpdate()
                ->first();

            if (
                !$payment ||
                $payment->method !== 'GRAB_PLATFORM' ||
                $payment->amount !== $transaction->total ||
                !$payment->paid_at
            ) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Catatan pembayaran GrabFood tidak ada atau tidak sesuai dengan total transaksi.',
                    ],
                ]);
            }

            $payoutDate = isset($validated['payout_date'])
                ? Carbon::parse($validated['payout_date'])
                : now();

            if (
                $payoutDate->toDateString() <
                $payment->paid_at->toDateString()
            ) {
                throw ValidationException::withMessages([
                    'payout_date' => [
                        'Tanggal pencairan tidak boleh lebih awal dari tanggal pembayaran GrabFood.',
                    ],
                ]);
            }

            if ($transaction->payout_status !== 'PENDING') {
                throw ValidationException::withMessages([
                    'payout' => [
                        'Transaksi tidak memiliki pencairan berstatus PENDING.',
                    ],
                ]);
            }

            if (
                $validated['platform_deduction'] >
                $transaction->total
            ) {
                throw ValidationException::withMessages([
                    'platform_deduction' => [
                        'Potongan platform tidak boleh melebihi total transaksi.',
                    ],
                ]);
            }

            $netPayout = $transaction->total
                - $validated['platform_deduction'];

            $transaction->update([
                'platform_deduction' =>
                    $validated['platform_deduction'],

                'net_payout' => $netPayout,

                'payout_status' => 'PAID_OUT',

                'payout_date' => $payoutDate,
            ]);

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'RECORD_GRABFOOD_PAYOUT',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'total' => $transaction->total,
                    'platform_deduction' => $validated['platform_deduction'],
                    'net_payout' => $netPayout,
                    'payout_status_before' => 'PENDING',
                    'payout_status_after' => 'PAID_OUT',
                ],
                'created_at' => now(),
            ]);

            return $transaction;
        });

        return response()->json([
            'message' => 'Pencairan GrabFood berhasil dicatat.',
            'data' => $transaction->load([
                'items',
                'payment',
                'user:id,name',
            ]),
        ]);
    }
}