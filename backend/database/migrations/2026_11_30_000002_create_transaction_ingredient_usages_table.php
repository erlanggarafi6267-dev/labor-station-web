<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_ingredient_usages', function (Blueprint $table) {
            $table->id();

            $table->foreignId('consumption_id')
                ->constrained('transaction_inventory_consumptions')
                ->restrictOnDelete();

            $table->foreignId('transaction_item_id')
                ->constrained('transaction_items')
                ->restrictOnDelete();

            $table->string('transaction_item_name_snapshot', 150);
            $table->string('temperature_snapshot', 10)->nullable();

            $table->foreignId('ingredient_id')
                ->constrained('ingredients')
                ->restrictOnDelete();

            $table->foreignId('stock_movement_id')
                ->unique()
                ->constrained('stock_movements')
                ->restrictOnDelete();

            $table->decimal('quantity', 14, 3);
            $table->string('unit_snapshot', 30);
            $table->timestamps();

            $table->unique(
                ['transaction_item_id', 'ingredient_id'],
                'transaction_item_ingredient_usage_unique'
            );
            $table->index(['ingredient_id', 'created_at']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE transaction_ingredient_usages ADD CONSTRAINT transaction_ingredient_usages_quantity_positive_check CHECK (quantity > 0)');
        }

    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_ingredient_usages');
    }
};
