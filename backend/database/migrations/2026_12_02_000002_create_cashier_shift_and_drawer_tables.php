<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 10)->default('OPEN');
            $table->unsignedBigInteger('opening_cash');
            $table->string('opening_notes', 500)->nullable();
            $table->timestamp('opened_at');
            $table->unsignedBigInteger('closing_cash')->nullable();
            $table->unsignedBigInteger('expected_cash')->nullable();
            $table->bigInteger('variance')->nullable();
            $table->string('closing_notes', 1000)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'opened_at']);
            $table->index(['status', 'opened_at']);
        });

        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement(
                "CREATE UNIQUE INDEX cashier_shifts_one_open_per_user "
                . "ON cashier_shifts (user_id) WHERE status = 'OPEN'"
            );
        }

        Schema::create('cash_drawer_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cashier_shift_id')
                ->constrained('cashier_shifts')
                ->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('refund_id')
                ->nullable()
                ->unique()
                ->constrained('refunds')
                ->restrictOnDelete();
            $table->uuid('idempotency_key')->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->unique(
                ['cashier_shift_id', 'idempotency_key'],
                'cash_drawer_movements_shift_idempotency_unique'
            );
            $table->string('type', 3);
            $table->unsignedBigInteger('amount');
            $table->string('reason', 500);
            $table->timestamp('movement_at');
            $table->timestamps();

            $table->index(['cashier_shift_id', 'movement_at']);
            $table->index(['user_id', 'movement_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('cashier_shift_id')
                ->nullable()
                ->constrained('cashier_shifts')
                ->restrictOnDelete();
            $table->index(['cashier_shift_id', 'method']);
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->foreignId('cashier_shift_id')
                ->nullable()
                ->constrained('cashier_shifts')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cashier_shift_id');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['cashier_shift_id', 'method']);
            $table->dropConstrainedForeignId('cashier_shift_id');
        });

        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS cashier_shifts_one_open_per_user');
        }

        Schema::dropIfExists('cash_drawer_movements');
        Schema::dropIfExists('cashier_shifts');
    }
};
