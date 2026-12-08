<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = [
        'transaction_inventory_consumptions',
        'transaction_ingredient_usages',
        'transaction_inventory_restorations',
        'transaction_ingredient_restorations',
        'transaction_stock_usages',
        'transaction_stock_usage_items',
        'payments',
        'refunds',
        'stock_receipts',
        'stock_receipt_items',
    ];

    public function up(): void
    {
        // Eloquent guards protect normal application writes on every driver.
        // PostgreSQL triggers also prevent direct SQL/query-builder mutation
        // across inventory consumption, payment, refund, and receipt ledgers.
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_inventory_usage_ledger_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                RAISE EXCEPTION 'Inventory usage ledger records are immutable'
                    USING ERRCODE = '55000';
            END;
            $function$;
        SQL);

        foreach (self::TABLES as $table) {
            $trigger = 'iul_' . $table . '_mut';
            DB::unprepared(sprintf(
                'CREATE TRIGGER "%s" BEFORE UPDATE OR DELETE ON "%s" '
                . 'FOR EACH ROW EXECUTE FUNCTION prevent_inventory_usage_ledger_mutation()',
                $trigger,
                $table
            ));
            DB::unprepared(sprintf(
                'CREATE TRIGGER "%s" BEFORE TRUNCATE ON "%s" '
                . 'FOR EACH STATEMENT EXECUTE FUNCTION prevent_inventory_usage_ledger_mutation()',
                $trigger . '_trunc',
                $table
            ));
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_transaction_item_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                RAISE EXCEPTION 'Transaction item records are immutable'
                    USING ERRCODE = '55000';
            END;
            $function$;
        SQL);

        DB::unprepared(
            'CREATE TRIGGER "ti_immutable_mut" BEFORE UPDATE OR DELETE ON "transaction_items" '
            . 'FOR EACH ROW EXECUTE FUNCTION prevent_transaction_item_mutation()'
        );
        DB::unprepared(
            'CREATE TRIGGER "ti_immutable_trunc" BEFORE TRUNCATE ON "transaction_items" '
            . 'FOR EACH STATEMENT EXECUTE FUNCTION prevent_transaction_item_mutation()'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::TABLES as $table) {
            $trigger = 'iul_' . $table . '_mut';
            DB::unprepared(sprintf(
                'DROP TRIGGER IF EXISTS "%s" ON "%s"',
                $trigger . '_trunc',
                $table
            ));
            DB::unprepared(sprintf(
                'DROP TRIGGER IF EXISTS "%s" ON "%s"',
                $trigger,
                $table
            ));
        }

        DB::unprepared('DROP TRIGGER IF EXISTS "ti_immutable_trunc" ON "transaction_items"');
        DB::unprepared('DROP TRIGGER IF EXISTS "ti_immutable_mut" ON "transaction_items"');
        DB::unprepared(
            'DROP FUNCTION IF EXISTS prevent_transaction_item_mutation()'
        );

        DB::unprepared(
            'DROP FUNCTION IF EXISTS prevent_inventory_usage_ledger_mutation()'
        );
    }
};
