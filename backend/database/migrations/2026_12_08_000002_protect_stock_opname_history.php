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
            CREATE OR REPLACE FUNCTION prevent_stock_opname_document_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- Keep the existing status CHECK as the canonical enum guard.
                    IF NEW.status NOT IN ('DRAFT', 'FINALIZED', 'CANCELLED') THEN
                        RETURN NEW;
                    END IF;

                    IF NEW.status <> 'DRAFT'
                        OR NEW.finalized_at IS NOT NULL
                        OR NEW.cancelled_at IS NOT NULL
                    THEN
                        RAISE EXCEPTION 'Stock opname records must start as a draft without lifecycle timestamps'
                            USING ERRCODE = '55000';
                    END IF;

                    RETURN NEW;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Stock opname records cannot be deleted'
                        USING ERRCODE = '55000';
                END IF;

                IF OLD.status <> 'DRAFT' THEN
                    RAISE EXCEPTION 'Finalized or cancelled stock opname records are immutable'
                        USING ERRCODE = '55000';
                END IF;

                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.opname_number IS DISTINCT FROM OLD.opname_number
                    OR NEW.idempotency_key IS DISTINCT FROM OLD.idempotency_key
                    OR NEW.request_hash IS DISTINCT FROM OLD.request_hash
                    OR NEW.created_by IS DISTINCT FROM OLD.created_by
                    OR NEW.notes IS DISTINCT FROM OLD.notes
                    OR NEW.counted_at IS DISTINCT FROM OLD.counted_at
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at
                THEN
                    RAISE EXCEPTION 'Stock opname identity and count snapshots are immutable'
                        USING ERRCODE = '55000';
                END IF;

                -- Let the named table CHECK constraint reject unsupported status
                -- values so callers receive the canonical database integrity error.
                IF NEW.status NOT IN ('DRAFT', 'FINALIZED', 'CANCELLED') THEN
                    RETURN NEW;
                END IF;

                IF NEW.status NOT IN ('FINALIZED', 'CANCELLED') THEN
                    RAISE EXCEPTION 'Stock opname drafts may only transition to FINALIZED or CANCELLED'
                        USING ERRCODE = '55000';
                END IF;

                RETURN NEW;
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_stock_opname_item_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            DECLARE
                parent_status VARCHAR(16);
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    SELECT status
                    INTO parent_status
                    FROM stock_opnames
                    WHERE id = NEW.stock_opname_id
                    FOR KEY SHARE;

                    IF parent_status IS DISTINCT FROM 'DRAFT' THEN
                        RAISE EXCEPTION 'Stock opname items can only be added to a draft'
                            USING ERRCODE = '55000';
                    END IF;

                    RETURN NEW;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Stock opname items cannot be deleted'
                        USING ERRCODE = '55000';
                END IF;

                SELECT status
                INTO parent_status
                FROM stock_opnames
                WHERE id = OLD.stock_opname_id
                FOR KEY SHARE;

                IF parent_status IS DISTINCT FROM 'DRAFT' THEN
                    RAISE EXCEPTION 'Finalized or cancelled stock opname items are immutable'
                        USING ERRCODE = '55000';
                END IF;

                -- Preserve the named quantity CHECK constraint as the canonical
                -- rejection path for negative or internally inconsistent values.
                IF NEW.system_quantity < 0 OR NEW.counted_quantity < 0 THEN
                    RETURN NEW;
                END IF;

                IF NEW.system_quantity IS NOT DISTINCT FROM OLD.system_quantity
                    AND NEW.counted_quantity IS NOT DISTINCT FROM OLD.counted_quantity
                    AND NEW.difference_quantity IS DISTINCT FROM OLD.difference_quantity
                    AND NEW.difference_quantity <> NEW.counted_quantity - NEW.system_quantity
                THEN
                    RETURN NEW;
                END IF;

                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.stock_opname_id IS DISTINCT FROM OLD.stock_opname_id
                    OR NEW.ingredient_id IS DISTINCT FROM OLD.ingredient_id
                    OR NEW.ingredient_name_snapshot IS DISTINCT FROM OLD.ingredient_name_snapshot
                    OR NEW.unit_snapshot IS DISTINCT FROM OLD.unit_snapshot
                    OR NEW.system_quantity IS DISTINCT FROM OLD.system_quantity
                    OR NEW.counted_quantity IS DISTINCT FROM OLD.counted_quantity
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at
                THEN
                    RAISE EXCEPTION 'Stock opname count snapshots are immutable'
                        USING ERRCODE = '55000';
                END IF;

                RETURN NEW;
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_stock_opname_history_truncate()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                RAISE EXCEPTION 'Stock opname records cannot be truncated'
                    USING ERRCODE = '55000';
            END;
            $function$;
        SQL);

        DB::unprepared(
            'CREATE TRIGGER "sop_document_mut" BEFORE INSERT OR UPDATE OR DELETE ON "stock_opnames" '
            . 'FOR EACH ROW EXECUTE FUNCTION prevent_stock_opname_document_mutation()'
        );
        DB::unprepared(
            'CREATE TRIGGER "sop_items_mut" BEFORE INSERT OR UPDATE OR DELETE ON "stock_opname_items" '
            . 'FOR EACH ROW EXECUTE FUNCTION prevent_stock_opname_item_mutation()'
        );
        DB::unprepared(
            'CREATE TRIGGER "sop_document_trunc" BEFORE TRUNCATE ON "stock_opnames" '
            . 'FOR EACH STATEMENT EXECUTE FUNCTION prevent_stock_opname_history_truncate()'
        );
        DB::unprepared(
            'CREATE TRIGGER "sop_items_trunc" BEFORE TRUNCATE ON "stock_opname_items" '
            . 'FOR EACH STATEMENT EXECUTE FUNCTION prevent_stock_opname_history_truncate()'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS "sop_items_trunc" ON "stock_opname_items"');
        DB::unprepared('DROP TRIGGER IF EXISTS "sop_document_trunc" ON "stock_opnames"');
        DB::unprepared('DROP TRIGGER IF EXISTS "sop_items_mut" ON "stock_opname_items"');
        DB::unprepared('DROP TRIGGER IF EXISTS "sop_document_mut" ON "stock_opnames"');

        DB::unprepared('DROP FUNCTION IF EXISTS prevent_stock_opname_history_truncate()');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_stock_opname_item_mutation()');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_stock_opname_document_mutation()');
    }
};
