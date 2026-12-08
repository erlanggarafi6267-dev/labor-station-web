<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movement_idempotency_keys', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->string('idempotency_key', 36);
            $table->char('request_hash', 64);

            $table->foreignId('stock_movement_id')
                ->nullable()
                ->constrained('stock_movements')
                ->nullOnDelete();

            $table->timestamps();

            $table->unique(
                ['user_id', 'idempotency_key'],
                'stock_movement_idempotency_user_key_unique'
            );
            $table->index('stock_movement_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movement_idempotency_keys');
    }
};
