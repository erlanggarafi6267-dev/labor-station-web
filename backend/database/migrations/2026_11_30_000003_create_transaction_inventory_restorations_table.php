<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_inventory_restorations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('transaction_id')
                ->unique()
                ->constrained('transactions')
                ->restrictOnDelete();

            $table->foreignId('refund_id')
                ->unique()
                ->constrained('refunds')
                ->restrictOnDelete();

            $table->foreignId('restored_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamp('restored_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_inventory_restorations');
    }
};
