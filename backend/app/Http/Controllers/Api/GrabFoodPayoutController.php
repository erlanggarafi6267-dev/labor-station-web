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
            /*
             * Kunci actor dan validasi ulang role dari database.
             * Middleware role:owner tetap menjadi lapisan pertama.
             */
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if ($actor->role?->slug !== 'owner') {
                abort(403, 'Hanya Owner yang dapat mencatat pencairan GrabFood.');
            }

            /*
             * Kunci transaksi agar dua request payout tidak dapat
             * memproses transaksi yang sama secara bersamaan.
             */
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

            /*
             * Status PAID saja tidak cukup. Pastikan catatan pembayaran
             * benar-benar ada dan nominalnya sama dengan total transaksi.
             */
            $payment = $transaction->payment()->first();

            if (
                !$payment ||
                $payment->method !== 'GRAB_PLATFORM' ||
                !$payment->paid_at ||
                (int) $payment->amount <= 0 ||
                (int) $payment->amount !== (int) $transaction->total
            ) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Catatan pembayaran tidak ditemukan atau nominalnya tidak sesuai dengan total transaksi.',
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
                (int) $transaction->total
            ) {
                throw ValidationException::withMessages([
                    'platform_deduction' => [
                        'Potongan platform tidak boleh melebihi total transaksi.',
                    ],
                ]);
            }

            $netPayout = (int) $transaction->total
                - (int) $validated['platform_deduction'];

            $payoutDate = $validated['payout_date'] ?? now();

            $transaction->update([
                'platform_deduction' => $validated['platform_deduction'],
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
                    'payment_id' => $payment->id,
                    'gross_amount' => (int) $transaction->total,
                    'platform_deduction' => (int) $validated['platform_deduction'],
                    'net_payout' => $netPayout,
                    'payout_date' => $payoutDate,
                ],
                'created_at' => now(),
            ]);

            return $transaction;
        });

        $transaction->load([
            'items:id,transaction_id,product_id,item_type,temperature,product_name_snapshot,unit_price,quantity,subtotal',
            'payment:id,transaction_id,method,amount,paid_at',
            'user:id,name',
        ]);

        // Informasi payout tetap tersedia untuk Owner, sedangkan
        // identitas internal dan catatan transaksi tidak ikut diekspos.
        $transaction->makeHidden([
            'user_id',
            'notes',
        ]);
        $transaction->payment?->makeHidden([
            'transaction_id',
            'verified_by',
            'reference_number',
            'cash_received',
            'change_amount',
        ]);

        return response()->json([
            'message' => 'Pencairan GrabFood berhasil dicatat.',
            'data' => $transaction,
        ]);
    }
}
