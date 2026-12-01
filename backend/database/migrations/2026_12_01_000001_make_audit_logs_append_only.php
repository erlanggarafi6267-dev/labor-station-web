<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite is used in CI for fast feature tests. Enforce append-only
        // behavior in production PostgreSQL, while the model guards apply
        // consistently in every supported test/application environment.
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_audit_log_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                RAISE EXCEPTION 'Audit logs are immutable'
                    USING ERRCODE = '55000';
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS audit_logs_prevent_mutation ON audit_logs;
            DROP TRIGGER IF EXISTS audit_logs_prevent_truncate ON audit_logs;

            CREATE TRIGGER audit_logs_prevent_mutation
            BEFORE UPDATE OR DELETE ON audit_logs
            FOR EACH ROW
            EXECUTE FUNCTION prevent_audit_log_mutation();

            CREATE TRIGGER audit_logs_prevent_truncate
            BEFORE TRUNCATE ON audit_logs
            FOR EACH STATEMENT
            EXECUTE FUNCTION prevent_audit_log_mutation();
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(
            'DROP TRIGGER IF EXISTS audit_logs_prevent_mutation ON audit_logs'
        );

        DB::unprepared(
            'DROP TRIGGER IF EXISTS audit_logs_prevent_truncate ON audit_logs'
        );

        DB::unprepared(
            'DROP FUNCTION IF EXISTS prevent_audit_log_mutation()'
        );
    }
};
