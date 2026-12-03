<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_shifts', function (Blueprint $table) {
            $table->id();
            $table->string('shift_number', 40)->unique();
            $table->uuid('idempotency_key')->unique();
            $table->char('request_hash', 64);
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('opening_cash');
            $table->text('opening_notes')->nullable();
            $table->string('status', 12)->default('OPEN');
            $table->timestamp('opened_at');
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('closing_cash')->nullable();
            $table->unsignedBigInteger('expected_cash')->nullable();
            $table->bigInteger('variance')->nullable();
            $table->text('closing_notes')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['cashier_id', 'status', 'opened_at']);
            $table->index(['status', 'opened_at']);
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_shift_id')
                ->constrained('cash_shifts')
                ->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('type', 3);
            $table->unsignedBigInteger('amount');
            $table->string('reason', 500);
            $table->uuid('idempotency_key')->unique();
            $table->char('request_hash', 64);
            $table->timestamps();

            $table->index(['cash_shift_id', 'created_at']);
            $table->index(['recorded_by', 'created_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('cash_shift_id')
                ->nullable()
                ->constrained('cash_shifts')
                ->restrictOnDelete();
            $table->index(['cash_shift_id', 'method']);
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->foreignId('cash_shift_id')
                ->nullable()
                ->constrained('cash_shifts')
                ->restrictOnDelete();
            $table->index(['cash_shift_id', 'method']);
        });

        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement(
                "CREATE UNIQUE INDEX cash_shifts_one_open_per_cashier_unique "
                . "ON cash_shifts (cashier_id) WHERE status = 'OPEN'"
            );
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "ALTER TABLE cash_shifts ADD CONSTRAINT cash_shifts_status_check "
                . "CHECK (status IN ('OPEN', 'CLOSED'))"
            );
            DB::statement(
                "ALTER TABLE cash_shifts ADD CONSTRAINT cash_shifts_lifecycle_check "
                . "CHECK ("
                . "(status = 'OPEN' AND closed_by IS NULL AND closing_cash IS NULL "
                . "AND expected_cash IS NULL AND variance IS NULL AND closed_at IS NULL) "
                . "OR (status = 'CLOSED' AND closed_by IS NOT NULL AND closing_cash IS NOT NULL "
                . "AND expected_cash IS NOT NULL AND variance IS NOT NULL AND closed_at IS NOT NULL)"
                . ")"
            );
            DB::statement(
                "ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_type_check "
                . "CHECK (type IN ('IN', 'OUT'))"
            );
            DB::statement(
                "ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_amount_positive_check "
                . "CHECK (amount > 0)"
            );
            DB::statement(
                "ALTER TABLE payments ADD CONSTRAINT payments_cash_shift_method_check "
                . "CHECK (cash_shift_id IS NULL OR method = 'CASH')"
            );
            DB::statement(
                "ALTER TABLE refunds ADD CONSTRAINT refunds_cash_shift_method_check "
                . "CHECK (cash_shift_id IS NULL OR method = 'CASH')"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE cash_movements DROP CONSTRAINT IF EXISTS cash_movements_amount_positive_check');
            DB::statement('ALTER TABLE refunds DROP CONSTRAINT IF EXISTS refunds_cash_shift_method_check');
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_cash_shift_method_check');
            DB::statement('ALTER TABLE cash_movements DROP CONSTRAINT IF EXISTS cash_movements_type_check');
            DB::statement('ALTER TABLE cash_shifts DROP CONSTRAINT IF EXISTS cash_shifts_lifecycle_check');
            DB::statement('ALTER TABLE cash_shifts DROP CONSTRAINT IF EXISTS cash_shifts_status_check');
        }

        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS cash_shifts_one_open_per_cashier_unique');
        }

        Schema::table('refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_shift_id');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_shift_id');
        });

        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('cash_shifts');
    }
};
