<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\User;

class OwnerDashboardPreferenceController extends Controller
{
    private function authorizeOwner(Request $request): void
    {
        $actor = User::query()->with('role')->findOrFail($request->user()->id);
        if ($actor->role?->slug !== 'owner') {
            abort(403, 'Akses hanya untuk Owner.');
        }
    }

    private const DEFAULT_PREFERENCES = [
        'sales_summary' => true,
        'financial_summary' => true,
        'order_status' => true,
        'best_sellers' => true,
        'grabfood_payout' => true,
    ];

    public function show(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        $record = DB::table('owner_dashboard_preferences')
            ->where('user_id', $request->user()->id)
            ->first();

        $preferences = $record
            ? json_decode($record->preferences, true)
            : self::DEFAULT_PREFERENCES;

        return response()->json([
            'preferences' => array_merge(
                self::DEFAULT_PREFERENCES,
                is_array($preferences) ? $preferences : []
            ),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        $validated = $request->validate([
            'preferences' => ['required', 'array'],
            'preferences.sales_summary' => ['required', 'boolean'],
            'preferences.financial_summary' => ['required', 'boolean'],
            'preferences.order_status' => ['required', 'boolean'],
            'preferences.best_sellers' => ['required', 'boolean'],
            'preferences.grabfood_payout' => ['required', 'boolean'],
        ]);

        $preferences = $validated['preferences'];

        DB::transaction(function () use ($request, $preferences) {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($request->user()->id);

            if ($actor->role?->slug !== 'owner') {
                abort(403, 'Akses hanya untuk Owner.');
            }

            $preferenceQuery = DB::table('owner_dashboard_preferences')
                ->where('user_id', $actor->id);

            $existingPreference = $preferenceQuery->first(['id']);
            $now = now();

            if ($existingPreference) {
                $preferenceQuery->update([
                    'preferences' => json_encode($preferences),
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('owner_dashboard_preferences')->insert([
                    'user_id' => $actor->id,
                    'preferences' => json_encode($preferences),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });

        return response()->json([
            'message' => 'Pengaturan Dashboard berhasil disimpan.',
            'preferences' => $preferences,
        ]);
    }
}