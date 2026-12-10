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
            $table->string('actor_name', 255)->nullable();
        });

        // Preserve actor names for existing audit rows before any future user deletion.
        DB::table('audit_logs')
            ->select(['id', 'user_id'])
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->chunkById(500, function ($logs): void {
                $names = DB::table('users')
                    ->whereIn('id', $logs->pluck('user_id')->unique())
                    ->pluck('name', 'id');

                foreach ($logs as $log) {
                    $name = $names[$log->user_id] ?? null;

                    if ($name !== null) {
                        DB::table('audit_logs')
                            ->where('id', $log->id)
                            ->whereNull('actor_name')
                            ->update(['actor_name' => $name]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropColumn('actor_name');
        });
    }
};
