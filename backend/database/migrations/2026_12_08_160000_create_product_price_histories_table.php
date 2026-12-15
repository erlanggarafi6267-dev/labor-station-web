<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_price_histories', function (Blueprint $table) {
            $table->id();

            $table->foreignId('product_id')
                ->constrained('products')
                ->restrictOnDelete();

            $table->foreignId('changed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('sales_channel', 20);
            $table->unsignedBigInteger('old_price')->nullable();
            $table->unsignedBigInteger('new_price');
            $table->string('change_type', 20);
            $table->timestamp('created_at')->useCurrent();

            $table->index(
                ['product_id', 'sales_channel', 'created_at'],
                'product_price_history_lookup_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_price_histories');
    }
};
