<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Eloquent guards cover normal application writes in every driver.
        // PostgreSQL additionally protects the ledger from direct SQL and
        // query-builder UPDATE/DELETE/TRUNCATE operations.
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_stock_movement_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                RAISE EXCEPTION 'Stock movements are immutable'
                    USING ERRCODE = '55000';
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS stock_movements_prevent_mutation ON stock_movements;
            DROP TRIGGER IF EXISTS stock_movements_prevent_truncate ON stock_movements;

            CREATE TRIGGER stock_movements_prevent_mutation
            BEFORE UPDATE OR DELETE ON stock_movements
            FOR EACH ROW
            EXECUTE FUNCTION prevent_stock_movement_mutation();

            CREATE TRIGGER stock_movements_prevent_truncate
            BEFORE TRUNCATE ON stock_movements
            FOR EACH STATEMENT
            EXECUTE FUNCTION prevent_stock_movement_mutation();
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(
            'DROP TRIGGER IF EXISTS stock_movements_prevent_mutation ON stock_movements'
        );
        DB::unprepared(
            'DROP TRIGGER IF EXISTS stock_movements_prevent_truncate ON stock_movements'
        );
        DB::unprepared(
            'DROP FUNCTION IF EXISTS prevent_stock_movement_mutation()'
        );
    }
};
