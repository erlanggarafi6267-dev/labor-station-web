<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_recipes', function (Blueprint $table) {
            $table->id();

            $table->foreignId('product_id')
                ->constrained('products')
                ->restrictOnDelete();

            $table->foreignId('ingredient_id')
                ->constrained('ingredients')
                ->restrictOnDelete();

            // ALL is used for products without temperature options.
            // HOT and ICED are explicit recipe variants for temperature-enabled drinks.
            $table->string('temperature_key', 10)->default('ALL');
            $table->decimal('quantity_per_unit', 14, 3);
            $table->timestamps();

            $table->unique(
                ['product_id', 'ingredient_id', 'temperature_key'],
                'product_recipes_product_ingredient_temperature_unique'
            );
            $table->index(['product_id', 'temperature_key']);
            $table->index('ingredient_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_recipes');
    }
};
