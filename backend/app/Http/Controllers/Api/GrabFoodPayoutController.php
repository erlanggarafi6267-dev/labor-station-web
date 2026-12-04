<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Transaction;
use App\Models\User;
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
        // Owner-only accounting endpoint: deny before validation to avoid
        // exposing accepted payout fields or their constraints to staff users.
        $preflightActor = User::query()
            ->with('role')
            ->findOrFail((int) $request->user()->id);

        if ($preflightActor->role?->slug !== 'owner') {
            abort(403, 'Hanya Owner yang dapat mencatat pencairan GrabFood.');
        }

        $validated = $request->validate([
            'platform_deduction' => [
                'required',
                'integer',
                'min:0',
                'max:9223372036854775807',
            ],
            'payout_date' => [
                'nullable',
                'date',
            ],
        ]);

        $actorId = (int) $request->user()->id;

        $transaction = DB::transaction(function () use (
            $id,
            $validated,
            $actorId
        ) {
            /*
             * Recheck role under a user-row lock. The route middleware
             * remains the first authorization layer, not the only one.
             */
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if ($actor->role?->slug !== 'owner') {
                abort(403, 'Hanya Owner yang dapat mencatat pencairan GrabFood.');
            }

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

            // A PAID flag alone is not an accounting proof. Require the
            // recorded platform payment and exact transaction amount.
            $payment = $transaction->payment()->first();

            if (
                !$payment ||
                $payment->method !== 'GRAB_PLATFORM' ||
                (int) $payment->amount !== (int) $transaction->total
            ) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Catatan pembayaran GrabFood tidak cocok dengan total transaksi.',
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

            $payoutDate = $validated['payout_date'] ?? now();

            $transaction->update([
                'platform_deduction' =>
                    $validated['platform_deduction'],

                'net_payout' => $netPayout,

                'payout_status' => 'PAID_OUT',

                'payout_date' => $payoutDate,
            ]);

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'GRABFOOD_PAYOUT_RECORDED',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'invoice_number' => $transaction->invoice_number,
                    'platform_deduction' => $validated['platform_deduction'],
                    'net_payout' => $netPayout,
                    'payout_date' => $payoutDate,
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

        $transaction->getRelation('payment')?->makeVisible([
            'cash_received',
            'change_amount',
            'verified_by',
        ]);

        return response()->json([
            'message' => 'Pencairan GrabFood berhasil dicatat.',
            'data' => $transaction,
        ]);
    }
}