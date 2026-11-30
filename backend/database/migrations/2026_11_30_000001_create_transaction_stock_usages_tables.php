<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_stock_usages', function (Blueprint $table) {
            $table->id();

            $table->foreignId('transaction_id')
                ->unique()
                ->constrained('transactions')
                ->restrictOnDelete();

            $table->foreignId('recorded_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamp('recorded_at');
            $table->timestamps();
        });

        Schema::create('transaction_stock_usage_items', function (Blueprint $table) {
            $table->id();

            $table->foreignId('transaction_stock_usage_id')
                ->constrained('transaction_stock_usages')
                ->restrictOnDelete();

            $table->foreignId('ingredient_id')
                ->constrained('ingredients')
                ->restrictOnDelete();

            $table->decimal('quantity', 14, 3);
            $table->timestamps();

            $table->unique(
                ['transaction_stock_usage_id', 'ingredient_id'],
                'transaction_stock_usage_items_usage_ingredient_unique'
            );
            $table->index('ingredient_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_stock_usage_items');
        Schema::dropIfExists('transaction_stock_usages');
    }
};