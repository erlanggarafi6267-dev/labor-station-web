<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_number', 40)->unique();
            $table->string('idempotency_key', 36)->unique();
            $table->char('request_hash', 64);
            $table->string('supplier_name', 150);
            $table->string('supplier_key', 150);
            $table->string('supplier_invoice_number', 100)->nullable();
            $table->foreignId('received_by')
                ->constrained('users')
                ->restrictOnDelete();
            $table->timestamp('received_at');
            $table->decimal('total_amount', 16, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(
                ['supplier_key', 'supplier_invoice_number'],
                'stock_receipts_supplier_invoice_unique'
            );
            $table->index(['received_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_receipts');
    }
};
