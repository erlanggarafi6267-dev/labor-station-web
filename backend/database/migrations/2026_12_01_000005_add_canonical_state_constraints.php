<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $constraints = [
            'transactions' => [
                'transactions_sales_channel_check' =>
                    "CHECK (sales_channel IN ('OFFLINE', 'GRABFOOD'))",
                'transactions_order_status_check' =>
                    "CHECK (order_status IN ('NEW', 'PREPARING', 'READY', 'COMPLETED', 'CANCELLED'))",
                'transactions_payment_status_check' =>
                    "CHECK (payment_status IN ('UNPAID', 'PAID', 'REFUNDED'))",
                'transactions_payout_status_check' =>
                    "CHECK (payout_status IS NULL OR payout_status IN ('PENDING', 'PAID_OUT'))",
            ],
            'payments' => [
                'payments_method_check' =>
                    "CHECK (method IN ('CASH', 'QRIS', 'TRANSFER', 'GRAB_PLATFORM'))",
            ],
            'product_prices' => [
                'product_prices_sales_channel_check' =>
                    "CHECK (sales_channel IN ('OFFLINE', 'GRABFOOD'))",
            ],
            'products' => [
                'products_offline_status_check' =>
                    "CHECK (offline_status IN ('AVAILABLE', 'UNAVAILABLE'))",
                'products_grabfood_status_check' =>
                    "CHECK (grabfood_status IN ('AVAILABLE', 'UNAVAILABLE'))",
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
            'transactions' => [
                'transactions_payout_status_check',
                'transactions_payment_status_check',
                'transactions_order_status_check',
                'transactions_sales_channel_check',
            ],
            'payments' => ['payments_method_check'],
            'product_prices' => ['product_prices_sales_channel_check'],
            'products' => [
                'products_grabfood_status_check',
                'products_offline_status_check',
            ],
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
