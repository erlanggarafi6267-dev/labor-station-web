<?php

namespace App\Services;

use App\Models\CashShift;
use App\Models\CashMovement;
use App\Models\Payment;
use App\Models\Refund;
use Illuminate\Validation\ValidationException;

class CashDrawerLedger
{
    /**
     * Return the authoritative expected cash balance for a shift.
     * Cash sales add the net payment amount; refunds and OUT movements reduce it.
     */
    public function summary(CashShift $shift): array
    {
        $cashSales = $this->sumAmount(
            Payment::query()
                ->where('cash_shift_id', $shift->id)
                ->where('method', 'CASH')
        );
        $cashRefunds = $this->sumAmount(
            Refund::query()
                ->where('cash_shift_id', $shift->id)
                ->where('method', 'CASH')
        );
        $cashIn = $this->sumAmount(
            CashMovement::query()
                ->where('cash_shift_id', $shift->id)
                ->where('type', 'IN')
        );
        $cashOut = $this->sumAmount(
            CashMovement::query()
                ->where('cash_shift_id', $shift->id)
                ->where('type', 'OUT')
        );

        $expected = $this->safeAdd((int) $shift->opening_cash, $cashSales);
        $expected = $this->safeAdd($expected, $cashIn);

        if ($cashRefunds > $expected) {
            throw new \LogicException('Cash refunds exceed the available drawer balance.');
        }
        $expected -= $cashRefunds;

        if ($cashOut > $expected) {
            throw new \LogicException('Cash movements exceed the available drawer balance.');
        }
        $expected -= $cashOut;

        return [
            'opening_cash' => (int) $shift->opening_cash,
            'cash_sales' => $cashSales,
            'cash_refunds' => $cashRefunds,
            'cash_in' => $cashIn,
            'cash_out' => $cashOut,
            'expected_cash' => $expected,
        ];
    }

    public function assertCanAddCash(
        CashShift $shift,
        int $inflow,
        string $field = 'amount'
    ): void {
        $summary = $this->summary($shift);

        if ($inflow > PHP_INT_MAX - $summary['expected_cash']) {
            throw ValidationException::withMessages([
                $field => ['Penambahan kas melebihi kapasitas saldo laci.'],
            ]);
        }
    }

    public function assertSufficientCash(
        CashShift $shift,
        int $outflow,
        string $field = 'amount'
    ): void {
        $summary = $this->summary($shift);

        if ($outflow > $summary['expected_cash']) {
            throw ValidationException::withMessages([
                $field => ['Pengeluaran melebihi saldo kas laci yang tersedia.'],
            ]);
        }
    }

    private function sumAmount($query): int
    {
        $value = (string) ($query->sum('amount') ?? 0);

        if (
            !preg_match('/\A\d+\z/', $value)
            || strlen($value) > strlen((string) PHP_INT_MAX)
            || (
                strlen($value) === strlen((string) PHP_INT_MAX)
                && strcmp($value, (string) PHP_INT_MAX) > 0
            )
        ) {
            throw new \LogicException('Cash ledger amount exceeds integer capacity.');
        }

        return (int) $value;
    }

    private function safeAdd(int $left, int $right): int
    {
        if ($right > PHP_INT_MAX - $left) {
            throw new \LogicException('Cash drawer balance exceeds integer capacity.');
        }

        return $left + $right;
    }
}
