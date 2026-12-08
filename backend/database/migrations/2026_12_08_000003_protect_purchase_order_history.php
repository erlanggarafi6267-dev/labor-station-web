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
            CREATE OR REPLACE FUNCTION prevent_purchase_order_document_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- Preserve the legacy CHECK constraint for invalid enum values.
                    IF NEW.status NOT IN (
                        'DRAFT',
                        'APPROVED',
                        'PARTIALLY_RECEIVED',
                        'RECEIVED',
                        'CANCELLED'
                    ) THEN
                        RETURN NEW;
                    END IF;

                    IF NEW.status <> 'DRAFT'
                        OR NEW.approved_by IS NOT NULL
                        OR NEW.approved_at IS NOT NULL
                        OR NEW.cancelled_by IS NOT NULL
                        OR NEW.cancelled_at IS NOT NULL
                    THEN
                        RAISE EXCEPTION 'Purchase order records must start as a draft without lifecycle metadata'
                            USING ERRCODE = '55000';
                    END IF;

                    RETURN NEW;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Purchase order records cannot be deleted'
                        USING ERRCODE = '55000';
                END IF;

                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.po_number IS DISTINCT FROM OLD.po_number
                    OR NEW.idempotency_key IS DISTINCT FROM OLD.idempotency_key
                    OR NEW.request_hash IS DISTINCT FROM OLD.request_hash
                    OR NEW.created_by IS DISTINCT FROM OLD.created_by
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at
                THEN
                    RAISE EXCEPTION 'Purchase order identity fields are immutable'
                        USING ERRCODE = '55000';
                END IF;

                -- Let the named CHECK constraint remain the canonical guard
                -- for unsupported status values.
                IF NEW.status NOT IN (
                    'DRAFT',
                    'APPROVED',
                    'PARTIALLY_RECEIVED',
                    'RECEIVED',
                    'CANCELLED'
                ) THEN
                    RETURN NEW;
                END IF;

                IF OLD.status = 'DRAFT' AND NEW.status = 'DRAFT' THEN
                    IF NEW.approved_by IS NOT NULL
                        OR NEW.approved_at IS NOT NULL
                        OR NEW.cancelled_by IS NOT NULL
                        OR NEW.cancelled_at IS NOT NULL
                    THEN
                        RAISE EXCEPTION 'Draft purchase order cannot contain approval or cancellation metadata'
                            USING ERRCODE = '55000';
                    END IF;

                    RETURN NEW;
                END IF;

                IF OLD.status = 'DRAFT' AND NEW.status = 'APPROVED' THEN
                    -- Serialize approval against a concurrent supplier rename at
                    -- the database boundary, not only in the HTTP controllers.
                    PERFORM 1
                    FROM suppliers
                    WHERE id = NEW.supplier_id
                    FOR UPDATE;

                    IF NEW.supplier_id IS DISTINCT FROM OLD.supplier_id
                        OR NEW.ordered_at IS DISTINCT FROM OLD.ordered_at
                        OR NEW.expected_at IS DISTINCT FROM OLD.expected_at
                        OR NEW.subtotal IS DISTINCT FROM OLD.subtotal
                        OR NEW.notes IS DISTINCT FROM OLD.notes
                        OR NEW.approved_by IS NULL
                        OR NEW.approved_at IS NULL
                        OR NEW.cancelled_by IS NOT NULL
                        OR NEW.cancelled_at IS NOT NULL
                    THEN
                        RAISE EXCEPTION 'Purchase order approval must preserve draft snapshots and record an approver'
                            USING ERRCODE = '55000';
                    END IF;

                    RETURN NEW;
                END IF;

                IF OLD.status = 'DRAFT' AND NEW.status = 'CANCELLED' THEN
                    IF NEW.supplier_id IS DISTINCT FROM OLD.supplier_id
                        OR NEW.ordered_at IS DISTINCT FROM OLD.ordered_at
                        OR NEW.expected_at IS DISTINCT FROM OLD.expected_at
                        OR NEW.subtotal IS DISTINCT FROM OLD.subtotal
                        OR NEW.notes IS DISTINCT FROM OLD.notes
                        OR NEW.approved_by IS NOT NULL
                        OR NEW.approved_at IS NOT NULL
                        OR NEW.cancelled_by IS NULL
                        OR NEW.cancelled_at IS NULL
                    THEN
                        RAISE EXCEPTION 'Draft purchase order cancellation must preserve snapshots and record a canceller'
                            USING ERRCODE = '55000';
                    END IF;

                    RETURN NEW;
                END IF;

                IF OLD.status IN ('APPROVED', 'PARTIALLY_RECEIVED') THEN
                    IF NEW.status NOT IN ('PARTIALLY_RECEIVED', 'RECEIVED', 'CANCELLED')
                        OR NEW.supplier_id IS DISTINCT FROM OLD.supplier_id
                        OR NEW.ordered_at IS DISTINCT FROM OLD.ordered_at
                        OR NEW.expected_at IS DISTINCT FROM OLD.expected_at
                        OR NEW.subtotal IS DISTINCT FROM OLD.subtotal
                        OR NEW.notes IS DISTINCT FROM OLD.notes
                        OR NEW.approved_by IS DISTINCT FROM OLD.approved_by
                        OR NEW.approved_at IS DISTINCT FROM OLD.approved_at
                    THEN
                        RAISE EXCEPTION 'Approved purchase order snapshots are immutable outside the receiving lifecycle'
                            USING ERRCODE = '55000';
                    END IF;

                    IF NEW.status = 'CANCELLED' THEN
                        IF NEW.cancelled_by IS NULL OR NEW.cancelled_at IS NULL THEN
                            RAISE EXCEPTION 'Purchase order cancellation must record a canceller and timestamp'
                                USING ERRCODE = '55000';
                        END IF;
                    ELSIF NEW.cancelled_by IS NOT NULL OR NEW.cancelled_at IS NOT NULL THEN
                        RAISE EXCEPTION 'Active purchase order cannot contain cancellation metadata'
                            USING ERRCODE = '55000';
                    END IF;

                    RETURN NEW;
                END IF;

                RAISE EXCEPTION 'Received or cancelled purchase order records are immutable'
                    USING ERRCODE = '55000';
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_purchase_order_item_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            DECLARE
                parent_status VARCHAR(24);
            BEGIN
                SELECT status
                INTO parent_status
                FROM purchase_orders
                WHERE id = CASE
                    WHEN TG_OP = 'DELETE' THEN OLD.purchase_order_id
                    ELSE NEW.purchase_order_id
                END
                FOR KEY SHARE;

                IF TG_OP = 'INSERT' THEN
                    IF parent_status IS DISTINCT FROM 'DRAFT' THEN
                        RAISE EXCEPTION 'Purchase order lines can only be added to a draft'
                            USING ERRCODE = '55000';
                    END IF;

                    RETURN NEW;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    IF parent_status IS DISTINCT FROM 'DRAFT' THEN
                        RAISE EXCEPTION 'Approved or received purchase order line items cannot be deleted'
                            USING ERRCODE = '55000';
                    END IF;

                    RETURN OLD;
                END IF;

                IF parent_status NOT IN ('APPROVED', 'PARTIALLY_RECEIVED') THEN
                    RAISE EXCEPTION 'Purchase order line items are immutable outside approved receiving'
                        USING ERRCODE = '55000';
                END IF;

                -- Preserve the existing database CHECK constraint for invalid
                -- quantities, rather than replacing its canonical error.
                IF NEW.received_quantity < 0
                    OR NEW.received_quantity > NEW.ordered_quantity
                THEN
                    RETURN NEW;
                END IF;

                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.purchase_order_id IS DISTINCT FROM OLD.purchase_order_id
                    OR NEW.ingredient_id IS DISTINCT FROM OLD.ingredient_id
                    OR NEW.ingredient_name_snapshot IS DISTINCT FROM OLD.ingredient_name_snapshot
                    OR NEW.unit_snapshot IS DISTINCT FROM OLD.unit_snapshot
                    OR NEW.ordered_quantity IS DISTINCT FROM OLD.ordered_quantity
                    OR NEW.unit_cost IS DISTINCT FROM OLD.unit_cost
                    OR NEW.line_total IS DISTINCT FROM OLD.line_total
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at
                    OR NEW.received_quantity < OLD.received_quantity
                THEN
                    RAISE EXCEPTION 'Purchase order line snapshots are immutable and received quantity cannot decrease'
                        USING ERRCODE = '55000';
                END IF;

                RETURN NEW;
            END;
            $function$;
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE purchase_orders
            ADD CONSTRAINT purchase_orders_lifecycle_check
            CHECK (
                (
                    status = 'DRAFT'
                    AND approved_by IS NULL
                    AND approved_at IS NULL
                    AND cancelled_by IS NULL
                    AND cancelled_at IS NULL
                )
                OR (
                    status IN ('APPROVED', 'PARTIALLY_RECEIVED', 'RECEIVED')
                    AND approved_by IS NOT NULL
                    AND approved_at IS NOT NULL
                    AND cancelled_by IS NULL
                    AND cancelled_at IS NULL
                )
                OR (
                    status = 'CANCELLED'
                    AND (
                        (approved_by IS NULL AND approved_at IS NULL)
                        OR (approved_by IS NOT NULL AND approved_at IS NOT NULL)
                    )
                    AND cancelled_by IS NOT NULL
                    AND cancelled_at IS NOT NULL
                )
            )
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_purchase_order_receipt_state_consistency()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            DECLARE
                target_order_id BIGINT;
                target_status VARCHAR(24);
                item_count BIGINT;
                received_item_count BIGINT;
                outstanding_item_count BIGINT;
            BEGIN
                IF TG_TABLE_NAME = 'purchase_orders' THEN
                    target_order_id := NEW.id;
                ELSIF TG_OP = 'DELETE' THEN
                    target_order_id := OLD.purchase_order_id;
                ELSE
                    target_order_id := NEW.purchase_order_id;
                END IF;

                SELECT status
                INTO target_status
                FROM purchase_orders
                WHERE id = target_order_id;

                IF NOT FOUND THEN
                    RETURN NULL;
                END IF;

                SELECT
                    COUNT(*),
                    COUNT(*) FILTER (WHERE received_quantity > 0),
                    COUNT(*) FILTER (WHERE received_quantity < ordered_quantity)
                INTO
                    item_count,
                    received_item_count,
                    outstanding_item_count
                FROM purchase_order_items
                WHERE purchase_order_id = target_order_id;

                IF target_status = 'DRAFT' THEN
                    IF received_item_count > 0 THEN
                        RAISE EXCEPTION 'Draft purchase order cannot contain received quantities'
                            USING ERRCODE = '23514';
                    END IF;
                ELSIF target_status = 'APPROVED' THEN
                    IF item_count = 0 OR received_item_count > 0 THEN
                        RAISE EXCEPTION 'Approved purchase order must have items and no received quantities'
                            USING ERRCODE = '23514';
                    END IF;
                ELSIF target_status = 'PARTIALLY_RECEIVED' THEN
                    IF item_count = 0
                        OR received_item_count = 0
                        OR outstanding_item_count = 0
                    THEN
                        RAISE EXCEPTION 'Partially received purchase order must contain received and outstanding quantities'
                            USING ERRCODE = '23514';
                    END IF;
                ELSIF target_status = 'RECEIVED' THEN
                    IF item_count = 0 OR outstanding_item_count > 0 THEN
                        RAISE EXCEPTION 'Received purchase order must have every item fully received'
                            USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN NULL;
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_purchase_order_history_truncate()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                RAISE EXCEPTION 'Purchase order records cannot be truncated'
                    USING ERRCODE = '55000';
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE CONSTRAINT TRIGGER "po_receipt_state_order"
            AFTER INSERT OR UPDATE ON purchase_orders
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW
            EXECUTE FUNCTION enforce_purchase_order_receipt_state_consistency()
        SQL);
        DB::unprepared(<<<'SQL'
            CREATE CONSTRAINT TRIGGER "po_receipt_state_item"
            AFTER INSERT OR UPDATE OR DELETE ON purchase_order_items
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW
            EXECUTE FUNCTION enforce_purchase_order_receipt_state_consistency()
        SQL);

        DB::unprepared(
            'CREATE TRIGGER "po_document_mut" BEFORE INSERT OR UPDATE OR DELETE ON "purchase_orders" '
            . 'FOR EACH ROW EXECUTE FUNCTION prevent_purchase_order_document_mutation()'
        );
        DB::unprepared(
            'CREATE TRIGGER "po_items_mut" BEFORE INSERT OR UPDATE OR DELETE ON "purchase_order_items" '
            . 'FOR EACH ROW EXECUTE FUNCTION prevent_purchase_order_item_mutation()'
        );
        DB::unprepared(
            'CREATE TRIGGER "po_document_trunc" BEFORE TRUNCATE ON "purchase_orders" '
            . 'FOR EACH STATEMENT EXECUTE FUNCTION prevent_purchase_order_history_truncate()'
        );
        DB::unprepared(
            'CREATE TRIGGER "po_items_trunc" BEFORE TRUNCATE ON "purchase_order_items" '
            . 'FOR EACH STATEMENT EXECUTE FUNCTION prevent_purchase_order_history_truncate()'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS "po_receipt_state_item" ON "purchase_order_items"');
        DB::unprepared('DROP TRIGGER IF EXISTS "po_receipt_state_order" ON "purchase_orders"');
        DB::unprepared('DROP TRIGGER IF EXISTS "po_items_trunc" ON "purchase_order_items"');
        DB::unprepared('DROP TRIGGER IF EXISTS "po_document_trunc" ON "purchase_orders"');
        DB::unprepared('DROP TRIGGER IF EXISTS "po_items_mut" ON "purchase_order_items"');
        DB::unprepared('DROP TRIGGER IF EXISTS "po_document_mut" ON "purchase_orders"');

        DB::statement('ALTER TABLE purchase_orders DROP CONSTRAINT IF EXISTS purchase_orders_lifecycle_check');

        DB::unprepared('DROP FUNCTION IF EXISTS enforce_purchase_order_receipt_state_consistency()');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_purchase_order_history_truncate()');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_purchase_order_item_mutation()');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_purchase_order_document_mutation()');
    }
};
