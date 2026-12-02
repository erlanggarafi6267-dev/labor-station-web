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
            CREATE OR REPLACE FUNCTION enforce_payment_method_matches_channel()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            DECLARE
                transaction_channel varchar(20);
            BEGIN
                -- Serialize payment writes with channel changes on the parent
                -- transaction. Application row locks follow the same order.
                SELECT sales_channel
                  INTO transaction_channel
                  FROM transactions
                 WHERE id = NEW.transaction_id
                   FOR UPDATE;

                IF NOT FOUND THEN
                    -- The foreign key will provide the canonical missing-row error.
                    RETURN NEW;
                END IF;

                IF (
                    transaction_channel = 'GRABFOOD'
                    AND NEW.method <> 'GRAB_PLATFORM'
                ) OR (
                    transaction_channel = 'OFFLINE'
                    AND NEW.method = 'GRAB_PLATFORM'
                ) THEN
                    RAISE EXCEPTION 'Payment method is incompatible with transaction sales channel'
                        USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_transaction_channel_matches_payment()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            DECLARE
                existing_payment_method varchar(20);
            BEGIN
                IF NEW.sales_channel IS NOT DISTINCT FROM OLD.sales_channel THEN
                    RETURN NEW;
                END IF;

                -- Parent transaction is already locked by UPDATE. Lock its
                -- payment row in the same parent-before-child order as inserts.
                SELECT method
                  INTO existing_payment_method
                  FROM payments
                 WHERE transaction_id = NEW.id
                   FOR UPDATE;

                IF FOUND AND (
                    (NEW.sales_channel = 'GRABFOOD' AND existing_payment_method <> 'GRAB_PLATFORM')
                    OR
                    (NEW.sales_channel = 'OFFLINE' AND existing_payment_method = 'GRAB_PLATFORM')
                ) THEN
                    RAISE EXCEPTION 'Transaction sales channel is incompatible with existing payment method'
                        USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER payments_channel_method_consistency
            BEFORE INSERT OR UPDATE OF transaction_id, method ON payments
            FOR EACH ROW
            EXECUTE FUNCTION enforce_payment_method_matches_channel();

            CREATE TRIGGER transactions_channel_payment_consistency
            BEFORE UPDATE OF sales_channel ON transactions
            FOR EACH ROW
            EXECUTE FUNCTION enforce_transaction_channel_matches_payment();
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(
            'DROP TRIGGER IF EXISTS transactions_channel_payment_consistency ON transactions'
        );
        DB::unprepared(
            'DROP TRIGGER IF EXISTS payments_channel_method_consistency ON payments'
        );
        DB::unprepared(
            'DROP FUNCTION IF EXISTS enforce_transaction_channel_matches_payment()'
        );
        DB::unprepared(
            'DROP FUNCTION IF EXISTS enforce_payment_method_matches_channel()'
        );
    }
};
