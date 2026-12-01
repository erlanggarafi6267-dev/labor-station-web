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

        // Keep preparation options and transaction item kinds valid even
        // when rows are written outside the HTTP validation layer.
        DB::statement(
            "ALTER TABLE transaction_items
             ADD CONSTRAINT transaction_items_item_type_check
             CHECK (item_type IN ('CATALOG', 'MANUAL'))"
        );

        DB::statement(
            "ALTER TABLE transaction_items
             ADD CONSTRAINT transaction_items_temperature_check
             CHECK (temperature IS NULL OR temperature IN ('HOT', 'ICED'))"
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            'ALTER TABLE transaction_items
             DROP CONSTRAINT IF EXISTS transaction_items_temperature_check'
        );

        DB::statement(
            'ALTER TABLE transaction_items
             DROP CONSTRAINT IF EXISTS transaction_items_item_type_check'
        );
    }
};
