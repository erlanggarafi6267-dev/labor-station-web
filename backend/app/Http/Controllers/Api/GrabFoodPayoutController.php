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
                'before_or_equal:now',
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

            if ($payoutDate->lessThan($payment->paid_at)) {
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

        $transaction->load([
            'items:id,transaction_id,product_id,item_type,temperature,product_name_snapshot,unit_price,quantity,subtotal',
            'items.product:id,name,sku,image_path',
            'payment:id,transaction_id,method,amount,reference_number,paid_at',
            'user:id,name',
        ]);

        return response()->json([
            'message' => 'Pencairan GrabFood berhasil dicatat.',
            'data' => $this->transactionPayload($transaction),
        ]);
    }

    /**
     * Keep financial action responses explicit; never serialize raw models.
     *
     * @return array<string, mixed>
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
                'paid_at' => $transaction->payment->paid_at,
            ] : null,
            'user' => $transaction->user ? [
                'id' => $transaction->user->id,
                'name' => $transaction->user->name,
            ] : null,
        ];
    }

}