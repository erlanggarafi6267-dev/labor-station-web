<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 150);
            $table->string('description', 500)->nullable();
            $table->string('discount_type', 10);
            $table->unsignedBigInteger('discount_value');
            $table->unsignedBigInteger('max_discount')->nullable();
            $table->unsignedBigInteger('min_order_amount')->default(0);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('usage_limit')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'starts_at', 'ends_at']);
        });

        Schema::create('promotion_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promotion_id')
                ->constrained('promotions')
                ->restrictOnDelete();
            $table->foreignId('transaction_id')
                ->unique()
                ->constrained('transactions')
                ->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('code_snapshot', 32);
            $table->unsignedBigInteger('discount_amount');
            $table->timestamp('redeemed_at');
            $table->timestamps();

            $table->index(['promotion_id', 'redeemed_at']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('promotion_id')
                ->nullable()
                ->constrained('promotions')
                ->restrictOnDelete();
            $table->string('promotion_code_snapshot', 32)->nullable();
            $table->index(['promotion_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['promotion_id', 'created_at']);
            $table->dropConstrainedForeignId('promotion_id');
            $table->dropColumn('promotion_code_snapshot');
        });

        Schema::dropIfExists('promotion_redemptions');
        Schema::dropIfExists('promotions');
    }
};
