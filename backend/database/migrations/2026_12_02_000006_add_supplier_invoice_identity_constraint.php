<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_receipts', function (Blueprint $table) {
            $table->unique(
                ['supplier_id', 'supplier_invoice_number'],
                'stock_receipts_supplier_id_invoice_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('stock_receipts', function (Blueprint $table) {
            $table->dropUnique('stock_receipts_supplier_id_invoice_unique');
        });
    }
};
