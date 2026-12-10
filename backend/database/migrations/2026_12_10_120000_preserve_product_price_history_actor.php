<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_price_histories', function (Blueprint $table) {
            // Immutable attribution snapshots survive deletion of the user FK.
            // This identifier intentionally has no FK constraint.
            $table->unsignedBigInteger('actor_user_id')->nullable()->after('changed_by');
            $table->string('actor_name', 150)->nullable()->after('actor_user_id');
        });

        DB::table('product_price_histories as history')
            ->join('users as actor', 'actor.id', '=', 'history.changed_by')
            ->select([
                'history.id',
                'history.changed_by',
                'actor.name as actor_name',
            ])
            ->orderBy('history.id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('product_price_histories')
                        ->where('id', $row->id)
                        ->update([
                            'actor_user_id' => $row->changed_by,
                            'actor_name' => $row->actor_name,
                        ]);
                }
            }, 'history.id', 'id');
    }

    public function down(): void
    {
        Schema::table('product_price_histories', function (Blueprint $table) {
            $table->dropColumn(['actor_name', 'actor_user_id']);
        });
    }
};
