<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CashShift;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashDrawerLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    public function store(Request $request, string $id, CashDrawerLedger $cashLedger): JsonResponse
    {
        $validated = $request->validate([
            'method' => [
                'required',
                'in:CASH,QRIS,TRANSFER,GRAB_PLATFORM',
            ],
            'cash_received' => [
                'nullable',
                'required_if:method,CASH',
                'prohibited_unless:method,CASH',
                'integer',
                'min:0',
                'max:' . PHP_INT_MAX,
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
            $actorId,
            $cashLedger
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
            $cashShift = null;

            if ($validated['method'] === 'CASH') {
                if (!$actor->hasPermission('cash_shift.manage')) {
                    abort(403, 'Kamu tidak memiliki izin menggunakan laci kas.');
                }

                $cashShift = CashShift::query()
                    ->where('cashier_id', $actor->id)
                    ->where('status', 'OPEN')
                    ->lockForUpdate()
                    ->first();

                if (!$cashShift) {
                    throw ValidationException::withMessages([
                        'cash_shift' => [
                            'Buka shift kasir terlebih dahulu sebelum menerima pembayaran tunai.',
                        ],
                    ]);
                }

                $cashLedger->assertCanAddCash($cashShift, $total, 'cash_shift');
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

            $payment = $transaction->payment()->create([
                'verified_by' => $actor->id,
                'cash_shift_id' => $cashShift?->id,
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

            // Persist the financial audit event in the same transaction as payment.
            // Never copy payment reference numbers or credentials into audit metadata.
            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'TRANSACTION_PAYMENT_RECORDED',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'payment_id' => $payment->id,
                    'cash_shift_id' => $payment->cash_shift_id,
                    'cash_shift_number' => $cashShift?->shift_number,
                    'invoice_number' => $transaction->invoice_number,
                    'sales_channel' => $transaction->sales_channel,
                    'method' => $payment->method,
                    'amount' => (int) $payment->amount,
                    'cash_received' => $payment->cash_received === null
                        ? null
                        : (int) $payment->cash_received,
                    'change_amount' => $payment->change_amount === null
                        ? null
                        : (int) $payment->change_amount,
                ],
                'created_at' => now(),
            ]);

            return $transaction;
        });

        $transaction->load([
            'items:id,transaction_id,product_id,item_type,temperature,product_name_snapshot,unit_price,quantity,subtotal',
            'payment:id,transaction_id,verified_by,cash_shift_id,method,amount,cash_received,change_amount,reference_number,paid_at',
            'user:id,name',
        ]);

        return response()->json([
            'message' => 'Pembayaran berhasil dicatat.',
            'data' => $this->transactionPayload($transaction),
        ], 201);
    }

    /**
     * Allowlist response untuk mencegah atribut internal model ikut terekspos.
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
                'cash_shift_id' => $transaction->payment->cash_shift_id,
                'method' => $transaction->payment->method,
                'amount' => $transaction->payment->amount,
                'cash_received' => $transaction->payment->cash_received,
                'change_amount' => $transaction->payment->change_amount,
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