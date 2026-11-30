<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transaction_stock_usage_items', function (Blueprint $table) {
            $table->foreignId('stock_movement_id')
                ->unique()
                ->after('quantity')
                ->constrained('stock_movements')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('transaction_stock_usage_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_movement_id');
        });
    }
};