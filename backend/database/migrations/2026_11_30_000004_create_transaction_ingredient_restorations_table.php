<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_ingredient_restorations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('restoration_id')
                ->constrained('transaction_inventory_restorations')
                ->restrictOnDelete();

            $table->foreignId('usage_id')
                ->unique()
                ->constrained('transaction_ingredient_usages')
                ->restrictOnDelete();

            $table->foreignId('stock_movement_id')
                ->unique()
                ->constrained('stock_movements')
                ->restrictOnDelete();

            $table->decimal('quantity', 14, 3);
            $table->string('unit_snapshot', 30);
            $table->timestamps();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE transaction_ingredient_restorations ADD CONSTRAINT transaction_ingredient_restorations_quantity_positive_check CHECK (quantity > 0)');
        }

    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_ingredient_restorations');
    }
};
