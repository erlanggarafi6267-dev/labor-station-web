<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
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
        $actor = $request->user()->loadMissing('role');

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

        $preferences = $validated['preferences'];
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

            DB::table('owner_dashboard_preferences')->updateOrInsert(
                ['user_id' => $actor->id],
                [
                    'preferences' => json_encode(
                        $preferences,
                        JSON_THROW_ON_ERROR
                    ),
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        });

        return response()->json([
            'message' => 'Pengaturan Dashboard berhasil disimpan.',
            'preferences' => $preferences,
        ]);
    }
}
