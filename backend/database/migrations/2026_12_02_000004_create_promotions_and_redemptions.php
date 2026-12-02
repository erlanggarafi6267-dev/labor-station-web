<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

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
            $table->string('status', 10)->default('RESERVED');
            $table->timestamp('reserved_until')->nullable();
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamp('released_at')->nullable();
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

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "ALTER TABLE promotions ADD CONSTRAINT promotions_discount_type_check "
                . "CHECK (discount_type IN ('PERCENTAGE', 'FIXED'))"
            );
            DB::statement(
                "ALTER TABLE promotions ADD CONSTRAINT promotions_discount_value_check "
                . "CHECK (discount_value > 0 AND (discount_type <> 'PERCENTAGE' OR discount_value <= 100))"
            );
            DB::statement(
                "ALTER TABLE promotions ADD CONSTRAINT promotions_dates_check "
                . "CHECK (ends_at IS NULL OR ends_at >= starts_at)"
            );
            DB::statement(
                "ALTER TABLE promotions ADD CONSTRAINT promotions_usage_limit_check "
                . "CHECK (usage_limit IS NULL OR usage_limit > 0)"
            );
            DB::statement(
                "ALTER TABLE promotion_redemptions ADD CONSTRAINT promotion_redemptions_discount_positive_check "
                . "CHECK (discount_amount > 0)"
            );
            DB::statement(
                "ALTER TABLE promotion_redemptions ADD CONSTRAINT promotion_redemptions_status_check "
                . "CHECK (status IN ('RESERVED', 'REDEEMED', 'RELEASED'))"
            );
            DB::statement(
                "ALTER TABLE promotion_redemptions ADD CONSTRAINT promotion_redemptions_lifecycle_check "
                . "CHECK ("
                . "(status = 'RESERVED' AND reserved_until IS NOT NULL AND redeemed_at IS NULL AND released_at IS NULL) "
                . "OR (status = 'REDEEMED' AND reserved_until IS NULL AND redeemed_at IS NOT NULL AND released_at IS NULL) "
                . "OR (status = 'RELEASED' AND reserved_until IS NULL AND redeemed_at IS NULL AND released_at IS NOT NULL)"
                . ")"
            );
            DB::statement(
                "ALTER TABLE transactions ADD CONSTRAINT transactions_promotion_snapshot_check "
                . "CHECK ((promotion_id IS NULL AND promotion_code_snapshot IS NULL) "
                . "OR (promotion_id IS NOT NULL AND promotion_code_snapshot IS NOT NULL))"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_promotion_snapshot_check');
            DB::statement('ALTER TABLE promotion_redemptions DROP CONSTRAINT IF EXISTS promotion_redemptions_discount_positive_check');
            DB::statement('ALTER TABLE promotion_redemptions DROP CONSTRAINT IF EXISTS promotion_redemptions_lifecycle_check');
            DB::statement('ALTER TABLE promotion_redemptions DROP CONSTRAINT IF EXISTS promotion_redemptions_status_check');
            DB::statement('ALTER TABLE promotions DROP CONSTRAINT IF EXISTS promotions_usage_limit_check');
            DB::statement('ALTER TABLE promotions DROP CONSTRAINT IF EXISTS promotions_dates_check');
            DB::statement('ALTER TABLE promotions DROP CONSTRAINT IF EXISTS promotions_discount_value_check');
            DB::statement('ALTER TABLE promotions DROP CONSTRAINT IF EXISTS promotions_discount_type_check');
        }

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['promotion_id', 'created_at']);
            $table->dropConstrainedForeignId('promotion_id');
            $table->dropColumn('promotion_code_snapshot');
        });

        Schema::dropIfExists('promotion_redemptions');
        Schema::dropIfExists('promotions');
    }
};
