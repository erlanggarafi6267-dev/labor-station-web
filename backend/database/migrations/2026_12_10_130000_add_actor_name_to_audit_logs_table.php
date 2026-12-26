<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            // These are immutable snapshots, not foreign keys.
            $table->unsignedBigInteger('actor_user_id')->nullable()->after('user_id');
            $table->string('actor_name', 255)->nullable()->after('actor_user_id');
        });

        DB::table('audit_logs as logs')
            ->join('users as actor', 'actor.id', '=', 'logs.user_id')
            ->select([
                'logs.id',
                'logs.user_id',
                'actor.name as actor_name',
            ])
            ->orderBy('logs.id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('audit_logs')
                        ->where('id', $row->id)
                        ->update([
                            'actor_user_id' => $row->user_id,
                            'actor_name' => $row->actor_name,
                        ]);
                }
            }, 'logs.id', 'id');
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropColumn(['actor_name', 'actor_user_id']);
        });
    }
};
