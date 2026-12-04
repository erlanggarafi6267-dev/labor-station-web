<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transaction_ingredient_usages', function (Blueprint $table) {
            $table->bigInteger('unit_cost_snapshot_cents')->nullable();
            $table->bigInteger('line_cost_snapshot_cents')->nullable();
        });

        Schema::table('transaction_ingredient_restorations', function (Blueprint $table) {
            $table->bigInteger('unit_cost_snapshot_cents')->nullable();
            $table->bigInteger('line_cost_snapshot_cents')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                'ALTER TABLE transaction_ingredient_usages '
                . 'ADD CONSTRAINT transaction_ingredient_usages_cost_snapshot_check '
                . 'CHECK ('
                . '(unit_cost_snapshot_cents IS NULL AND line_cost_snapshot_cents IS NULL) '
                . 'OR (unit_cost_snapshot_cents IS NOT NULL AND line_cost_snapshot_cents IS NOT NULL '
                . 'AND unit_cost_snapshot_cents >= 0 AND line_cost_snapshot_cents >= 0)'
                . ')'
            );

            // Require both restoration snapshot fields to be null for legacy rows,
            // or both to be present and nonnegative for newly valued restorations.
            DB::statement(
                'ALTER TABLE transaction_ingredient_restorations '
                . 'ADD CONSTRAINT transaction_ingredient_restorations_cost_snapshot_check '
                . 'CHECK ('
                . '(unit_cost_snapshot_cents IS NULL AND line_cost_snapshot_cents IS NULL) '
                . 'OR (unit_cost_snapshot_cents IS NOT NULL AND line_cost_snapshot_cents IS NOT NULL '
                . 'AND unit_cost_snapshot_cents >= 0 AND line_cost_snapshot_cents >= 0)'
                . ')'
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                'ALTER TABLE transaction_ingredient_restorations '
                . 'DROP CONSTRAINT IF EXISTS transaction_ingredient_restorations_cost_snapshot_check'
            );
            DB::statement(
                'ALTER TABLE transaction_ingredient_usages '
                . 'DROP CONSTRAINT IF EXISTS transaction_ingredient_usages_cost_snapshot_check'
            );
        }

        Schema::table('transaction_ingredient_restorations', function (Blueprint $table) {
            $table->dropColumn([
                'unit_cost_snapshot_cents',
                'line_cost_snapshot_cents',
            ]);
        });

        Schema::table('transaction_ingredient_usages', function (Blueprint $table) {
            $table->dropColumn([
                'unit_cost_snapshot_cents',
                'line_cost_snapshot_cents',
            ]);
        });
    }
};
