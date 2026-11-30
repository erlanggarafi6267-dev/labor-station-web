<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('transaction_id')
                ->nullable()
                ->after('ingredient_id')
                ->constrained('transactions')
                ->restrictOnDelete();

            $table->foreignId('refund_id')
                ->nullable()
                ->after('transaction_id')
                ->constrained('refunds')
                ->restrictOnDelete();

            $table->foreignId('reverses_movement_id')
                ->nullable()
                ->after('refund_id')
                ->unique()
                ->constrained('stock_movements')
                ->restrictOnDelete();

            $table->index(['transaction_id', 'type']);
            $table->index('refund_id');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['transaction_id', 'type']);
            $table->dropIndex(['refund_id']);
            $table->dropUnique(['reverses_movement_id']);
            $table->dropConstrainedForeignId('reverses_movement_id');
            $table->dropConstrainedForeignId('refund_id');
            $table->dropConstrainedForeignId('transaction_id');
        });
    }
};