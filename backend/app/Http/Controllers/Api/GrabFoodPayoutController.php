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

class GrabFoodPayoutController extends Controller
{
    public function store(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'platform_deduction' => [
                'required',
                'integer',
                'min:0',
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
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if ($actor->role?->slug !== 'owner') {
                throw new AuthorizationException(
                    'Hanya Owner yang dapat mencatat pencairan GrabFood.'
                );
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

            // A PAID flag alone is not sufficient financial evidence.
            // Require the immutable payment record to match the order total and channel.
            $payment = $transaction->payment()->first();

            if (
                !$payment
                || (int) $payment->amount !== (int) $transaction->total
                || $payment->method !== 'GRAB_PLATFORM'
                || (int) $transaction->total <= 0
            ) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Catatan pembayaran GrabFood tidak valid untuk pencatatan payout.',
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

            if ($validated['platform_deduction'] > $transaction->total) {
                throw ValidationException::withMessages([
                    'platform_deduction' => [
                        'Potongan platform tidak boleh melebihi total transaksi.',
                    ],
                ]);
            }

            $transaction->update([
                'platform_deduction' => $validated['platform_deduction'],
                'net_payout' => $transaction->total - $validated['platform_deduction'],
                'payout_status' => 'PAID_OUT',
                'payout_date' => $validated['payout_date'] ?? now(),
            ]);

            // The payout state change and its audit event must commit atomically.
            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'GRABFOOD_PAYOUT_RECORDED',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'invoice_number' => $transaction->invoice_number,
                    'sales_channel' => $transaction->sales_channel,
                    'platform_deduction' => (int) $transaction->platform_deduction,
                    'net_payout' => (int) $transaction->net_payout,
                    'payout_date' => $transaction->payout_date?->toISOString(),
                    'payout_status' => $transaction->payout_status,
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
            'message' => 'Pencairan GrabFood berhasil dicatat.',
            'data' => $this->transactionPayload($transaction),
        ]);
    }

    /**
     * Hanya mengembalikan properti yang dibutuhkan antarmuka.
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
            'platform_deduction' => $transaction->platform_deduction,
            'net_payout' => $transaction->net_payout,
            'payout_status' => $transaction->payout_status,
            'payout_date' => $transaction->payout_date,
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
