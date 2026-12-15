<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Transaction;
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
            'reference_number' => [
                'nullable',
                'string',
                'max:100',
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

            // Validasi status pesanan
            if ($transaction->order_status === 'CANCELLED') {
                throw ValidationException::withMessages([
                    'transaction' => [
                        'Transaksi yang dibatalkan tidak dapat dibayar.',
                    ],
                ]);
            }

            // Validasi channel dan metode pembayaran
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

            // Validasi status pembayaran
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

            if ($transaction->total <= 0) {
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

            // Simpan pembayaran
            $transaction->payment()->create([
                'verified_by' => $request->user()->id,
                'method' => $validated['method'],
                'amount' => $transaction->total,
                'reference_number' =>
                    $validated['reference_number'] ?? null,
                'paid_at' => now(),
            ]);

            // Pembayaran pelanggan sudah selesai.
            // Pencairan GrabFood tetap diproses terpisah.
            $transaction->update([
                'payment_status' => 'PAID',
            ]);

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'RECORD_PAYMENT',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'payment_id' => $transaction->payment()->value('id'),
                    'method' => $validated['method'],
                    'amount' => $transaction->total,
                    'payment_status_before' => 'UNPAID',
                    'payment_status_after' => 'PAID',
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
            'message' => 'Pembayaran berhasil dicatat.',
            'data' => $this->transactionPayload($transaction),
        ], 201);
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