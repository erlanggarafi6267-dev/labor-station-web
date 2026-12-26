<?php

namespace App\Support;

use App\Models\CashierShift;
use Illuminate\Validation\ValidationException;

final class CashDrawerBalance
{
    public const MAX_CASH = 9223372036854775807;

    public static function calculate(CashierShift $shift): int
    {
        $balance = (int) $shift->opening_cash;

        foreach (
            $shift->payments()
                ->where('method', 'CASH')
                ->orderBy('id')
                ->cursor() as $payment
        ) {
            $amount = (int) $payment->amount;

            if ($amount > self::MAX_CASH - $balance) {
                throw ValidationException::withMessages([
                    'cash' => ['Akumulasi kas melebihi kapasitas penyimpanan.'],
                ]);
            }

            $balance += $amount;
        }

        foreach ($shift->movements()->orderBy('id')->cursor() as $movement) {
            $amount = (int) $movement->amount;

            if ($movement->type === 'IN') {
                if ($amount > self::MAX_CASH - $balance) {
                    throw ValidationException::withMessages([
                        'cash' => ['Akumulasi kas melebihi kapasitas penyimpanan.'],
                    ]);
                }

                $balance += $amount;
                continue;
            }

            if ($movement->type !== 'OUT' || $amount > $balance) {
                throw ValidationException::withMessages([
                    'cash' => ['Ledger kas menunjukkan saldo negatif atau jenis pergerakan tidak valid.'],
                ]);
            }

            $balance -= $amount;
        }

        return $balance;
    }
}
