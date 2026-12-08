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

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_supplier_name_mutation_after_purchase_order()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF NEW.name IS DISTINCT FROM OLD.name
                    AND EXISTS (
                        SELECT 1
                        FROM purchase_orders
                        WHERE supplier_id = OLD.id
                          AND status <> 'DRAFT'
                    )
                THEN
                    RAISE EXCEPTION 'Supplier name cannot change after an approved purchase order exists'
                        USING ERRCODE = '55000';
                END IF;

                RETURN NEW;
            END;
            $function$;
        SQL);

        DB::unprepared(
            'CREATE TRIGGER "supplier_name_history_mut" '
            . 'BEFORE UPDATE OF name ON "suppliers" '
            . 'FOR EACH ROW EXECUTE FUNCTION prevent_supplier_name_mutation_after_purchase_order()'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(
            'DROP TRIGGER IF EXISTS "supplier_name_history_mut" ON "suppliers"'
        );
        DB::unprepared(
            'DROP FUNCTION IF EXISTS prevent_supplier_name_mutation_after_purchase_order()'
        );
    }
};
