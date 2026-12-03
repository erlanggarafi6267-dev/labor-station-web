<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_opnames', function (Blueprint $table) {
            $table->id();
            $table->string('opname_number', 40)->unique();
            $table->uuid('idempotency_key')->unique();
            $table->char('request_hash', 64);
            $table->string('status', 16)->default('DRAFT');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamp('counted_at');
            $table->timestamp('finalized_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'counted_at']);
            $table->index(['created_by', 'counted_at']);
        });

        Schema::create('stock_opname_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_opname_id')
                ->constrained('stock_opnames')
                ->restrictOnDelete();
            $table->foreignId('ingredient_id')
                ->constrained('ingredients')
                ->restrictOnDelete();
            $table->string('ingredient_name_snapshot', 150);
            $table->string('unit_snapshot', 30);
            $table->decimal('system_quantity', 14, 3);
            $table->decimal('counted_quantity', 14, 3);
            $table->decimal('difference_quantity', 14, 3);
            $table->foreignId('stock_movement_id')
                ->nullable()
                ->unique()
                ->constrained('stock_movements')
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(
                ['stock_opname_id', 'ingredient_id'],
                'stock_opname_items_opname_ingredient_unique'
            );
            $table->index(['ingredient_id', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "ALTER TABLE stock_opnames ADD CONSTRAINT stock_opnames_status_check "
                . "CHECK (status IN ('DRAFT', 'FINALIZED', 'CANCELLED'))"
            );
            DB::statement(
                "ALTER TABLE stock_opnames ADD CONSTRAINT stock_opnames_lifecycle_check "
                . "CHECK ("
                . "(status = 'DRAFT' AND finalized_at IS NULL AND cancelled_at IS NULL) "
                . "OR (status = 'FINALIZED' AND finalized_at IS NOT NULL AND cancelled_at IS NULL) "
                . "OR (status = 'CANCELLED' AND finalized_at IS NULL AND cancelled_at IS NOT NULL)"
                . ")"
            );
            DB::statement(
                "ALTER TABLE stock_opname_items ADD CONSTRAINT stock_opname_items_quantity_check "
                . "CHECK (system_quantity >= 0 AND counted_quantity >= 0 "
                . "AND difference_quantity = counted_quantity - system_quantity)"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE stock_opname_items DROP CONSTRAINT IF EXISTS stock_opname_items_quantity_check');
            DB::statement('ALTER TABLE stock_opnames DROP CONSTRAINT IF EXISTS stock_opnames_lifecycle_check');
            DB::statement('ALTER TABLE stock_opnames DROP CONSTRAINT IF EXISTS stock_opnames_status_check');
        }

        Schema::dropIfExists('stock_opname_items');
        Schema::dropIfExists('stock_opnames');
    }
};
