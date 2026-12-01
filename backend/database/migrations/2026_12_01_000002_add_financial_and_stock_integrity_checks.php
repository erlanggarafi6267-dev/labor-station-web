<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // PostgreSQL production gets database-enforced financial and stock
        // invariants. SQLite remains the fast feature-test engine in CI.
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $constraints = [
            'ingredients' => [
                'ingredients_stock_non_negative_check' =>
                    'CHECK (current_stock >= 0 AND minimum_stock >= 0)',
            ],
            'product_prices' => [
                'product_prices_price_positive_check' =>
                    'CHECK (price > 0)',
            ],
            'transactions' => [
                'transactions_totals_consistent_check' =>
                    'CHECK (subtotal >= 0 AND discount >= 0 AND discount <= subtotal AND total = subtotal - discount)',
                'transactions_payout_amounts_consistent_check' =>
                    "CHECK (
                        (platform_deduction IS NULL AND net_payout IS NULL)
                        OR (
                            platform_deduction IS NOT NULL
                            AND net_payout IS NOT NULL
                            AND platform_deduction >= 0
                            AND platform_deduction <= total
                            AND net_payout >= 0
                            AND net_payout = total - platform_deduction
                        )
                    )",
            ],
            'transaction_items' => [
                'transaction_items_subtotal_consistent_check' =>
                    'CHECK (unit_price > 0 AND quantity > 0 AND subtotal::numeric = unit_price::numeric * quantity::numeric)',
            ],
            'payments' => [
                'payments_amount_and_cash_consistent_check' =>
                    "CHECK (
                        amount > 0
                        AND (
                            (cash_received IS NULL AND change_amount IS NULL)
                            OR (
                                method = 'CASH'
                                AND cash_received IS NOT NULL
                                AND change_amount IS NOT NULL
                                AND cash_received >= amount
                                AND change_amount = cash_received - amount
                            )
                        )
                    )",
            ],
            'expenses' => [
                'expenses_amount_positive_check' =>
                    'CHECK (amount > 0)',
            ],
            'refunds' => [
                'refunds_amount_positive_check' =>
                    'CHECK (amount > 0)',
            ],
            'transaction_stock_usage_items' => [
                'transaction_stock_usage_items_quantity_positive_check' =>
                    'CHECK (quantity > 0)',
            ],
            'stock_movements' => [
                'stock_movements_accounting_consistent_check' =>
                    "CHECK (
                        stock_before >= 0
                        AND stock_after >= 0
                        AND (
                            (type = 'IN' AND quantity > 0 AND stock_after = stock_before + quantity)
                            OR (type = 'OUT' AND quantity > 0 AND stock_after = stock_before - quantity)
                            OR (type = 'ADJUSTMENT' AND quantity >= 0 AND stock_after = quantity)
                        )
                    )",
            ],
        ];

        foreach ($constraints as $table => $tableConstraints) {
            foreach ($tableConstraints as $name => $definition) {
                DB::statement(
                    sprintf(
                        'ALTER TABLE "%s" ADD CONSTRAINT "%s" %s',
                        $table,
                        $name,
                        $definition
                    )
                );
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $constraints = [
            'ingredients' => ['ingredients_stock_non_negative_check'],
            'product_prices' => ['product_prices_price_positive_check'],
            'transactions' => ['transactions_payout_amounts_consistent_check', 'transactions_totals_consistent_check'],
            'transaction_items' => ['transaction_items_subtotal_consistent_check'],
            'payments' => ['payments_amount_and_cash_consistent_check'],
            'expenses' => ['expenses_amount_positive_check'],
            'refunds' => ['refunds_amount_positive_check'],
            'transaction_stock_usage_items' => ['transaction_stock_usage_items_quantity_positive_check'],
            'stock_movements' => ['stock_movements_accounting_consistent_check'],
        ];

        foreach ($constraints as $table => $names) {
            foreach ($names as $name) {
                DB::statement(
                    sprintf(
                        'ALTER TABLE "%s" DROP CONSTRAINT IF EXISTS "%s"',
                        $table,
                        $name
                    )
                );
            }
        }
    }
};
