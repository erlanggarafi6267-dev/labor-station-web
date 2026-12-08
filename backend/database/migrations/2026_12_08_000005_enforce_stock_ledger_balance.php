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
            CREATE OR REPLACE FUNCTION enforce_ingredient_stock_ledger_balance()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            DECLARE
                target_ingredient_id BIGINT;
                target_movement_id BIGINT;
                current_balance NUMERIC(14, 3);
                ledger_balance NUMERIC(14, 3);
                movement_before NUMERIC(14, 3);
                previous_ledger_balance NUMERIC(14, 3);
            BEGIN
                IF TG_TABLE_NAME = 'ingredients' THEN
                    target_ingredient_id := NEW.id;
                ELSE
                    target_ingredient_id := NEW.ingredient_id;
                    target_movement_id := NEW.id;
                END IF;

                SELECT current_stock
                INTO current_balance
                FROM ingredients
                WHERE id = target_ingredient_id;

                IF NOT FOUND THEN
                    RETURN NULL;
                END IF;

                IF target_movement_id IS NOT NULL THEN
                    SELECT stock_before
                    INTO movement_before
                    FROM stock_movements
                    WHERE id = target_movement_id;

                    SELECT stock_after
                    INTO previous_ledger_balance
                    FROM stock_movements
                    WHERE ingredient_id = target_ingredient_id
                      AND id < target_movement_id
                    ORDER BY id DESC
                    LIMIT 1;

                    IF FOUND AND movement_before IS DISTINCT FROM previous_ledger_balance THEN
                        RAISE EXCEPTION 'Stock movement does not continue the previous ledger balance'
                            USING ERRCODE = '23514';
                    END IF;
                END IF;

                SELECT stock_after
                INTO ledger_balance
                FROM stock_movements
                WHERE ingredient_id = target_ingredient_id
                ORDER BY id DESC
                LIMIT 1;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Ingredient current_stock requires a matching stock movement ledger entry'
                        USING ERRCODE = '23514';
                END IF;

                IF ledger_balance IS DISTINCT FROM current_balance THEN
                    RAISE EXCEPTION 'Ingredient current_stock does not match the latest stock movement'
                        USING ERRCODE = '23514';
                END IF;

                RETURN NULL;
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE CONSTRAINT TRIGGER "ism_balance_ingredient"
            AFTER UPDATE OF current_stock ON ingredients
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW
            EXECUTE FUNCTION enforce_ingredient_stock_ledger_balance()
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE CONSTRAINT TRIGGER "ism_balance_movement"
            AFTER INSERT ON stock_movements
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW
            EXECUTE FUNCTION enforce_ingredient_stock_ledger_balance()
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS "ism_balance_movement" ON "stock_movements"');
        DB::unprepared('DROP TRIGGER IF EXISTS "ism_balance_ingredient" ON "ingredients"');
        DB::unprepared('DROP FUNCTION IF EXISTS enforce_ingredient_stock_ledger_balance()');
    }
};
