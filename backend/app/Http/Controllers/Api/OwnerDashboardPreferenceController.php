<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OwnerDashboardPreferenceController extends Controller
{
    private const DEFAULT_PREFERENCES = [
        'sales_summary' => true,
        'financial_summary' => true,
        'order_status' => true,
        'best_sellers' => true,
        'grabfood_payout' => true,
    ];

    public function show(Request $request): JsonResponse
    {
        // Read the current role from the database, not a relation cached
        // by route middleware earlier in this request.
        $actor = User::query()
            ->with('role')
            ->findOrFail($request->user()->id);

        if ($actor->role?->slug !== 'owner') {
            throw new AuthorizationException(
                'Hanya Owner yang dapat mengakses pengaturan dashboard.'
            );
        }

        $record = DB::table('owner_dashboard_preferences')
            ->where('user_id', $actor->id)
            ->first();

        $stored = $record
            ? json_decode($record->preferences, true)
            : [];

        $stored = is_array($stored)
            ? array_intersect_key($stored, self::DEFAULT_PREFERENCES)
            : [];

        return response()->json([
            'preferences' => array_merge(
                self::DEFAULT_PREFERENCES,
                $stored
            ),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        // Check the persisted role before validation can disclose accepted preference keys.
        $this->authorizeCurrentOwner($request);

        $validated = $request->validate([
            'preferences' => [
                'required',
                'array:sales_summary,financial_summary,order_status,best_sellers,grabfood_payout',
            ],
            'preferences.sales_summary' => ['required', 'boolean'],
            'preferences.financial_summary' => ['required', 'boolean'],
            'preferences.order_status' => ['required', 'boolean'],
            'preferences.best_sellers' => ['required', 'boolean'],
            'preferences.grabfood_payout' => ['required', 'boolean'],
        ]);

        // Normalize values and key order before persistence/comparison.
        $preferences = array_merge(
            self::DEFAULT_PREFERENCES,
            array_map('boolval', $validated['preferences'])
        );
        $actorId = (int) $request->user()->id;

        DB::transaction(function () use ($actorId, $preferences): void {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if ($actor->role?->slug !== 'owner') {
                throw new AuthorizationException(
                    'Hanya Owner yang dapat mengubah pengaturan dashboard.'
                );
            }

            $now = now();
            $preferencesJson = json_encode(
                $preferences,
                JSON_THROW_ON_ERROR
            );

            $existing = DB::table('owner_dashboard_preferences')
                ->where('user_id', $actor->id)
                ->lockForUpdate()
                ->first();

            $stored = $existing
                ? json_decode($existing->preferences, true)
                : [];
            $stored = is_array($stored)
                ? array_intersect_key($stored, self::DEFAULT_PREFERENCES)
                : [];
            $before = array_merge(self::DEFAULT_PREFERENCES, $stored);

            if ($existing) {
                $preferenceId = $existing->id;

                DB::table('owner_dashboard_preferences')
                    ->where('id', $preferenceId)
                    ->update([
                        'preferences' => $preferencesJson,
                        'updated_at' => $now,
                    ]);
            } else {
                $preferenceId = DB::table('owner_dashboard_preferences')->insertGetId([
                    'user_id' => $actor->id,
                    'preferences' => $preferencesJson,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if ($before !== $preferences) {
                AuditLog::create([
                    'user_id' => $actor->id,
                    'action' => 'UPDATE_OWNER_DASHBOARD_PREFERENCES',
                    'entity_type' => 'OWNER_DASHBOARD_PREFERENCES',
                    'entity_id' => $preferenceId,
                    'metadata' => [
                        'before' => $before,
                        'after' => $preferences,
                    ],
                    'created_at' => $now,
                ]);
            }
        });

        return response()->json([
            'message' => 'Pengaturan Dashboard berhasil disimpan.',
            'preferences' => $preferences,
        ]);
    }
    /**
     * Re-read the authenticated actor's persisted role before processing owner-only input.
     */
    private function authorizeCurrentOwner(Request $request): User
    {
        $actor = User::query()
            ->with('role')
            ->findOrFail((int) $request->user()->id);

        if ($actor->role?->slug !== 'owner') {
            throw new AuthorizationException(
                'Hanya Owner yang dapat mengubah pengaturan dashboard.'
            );
        }

        return $actor;
    }
}
