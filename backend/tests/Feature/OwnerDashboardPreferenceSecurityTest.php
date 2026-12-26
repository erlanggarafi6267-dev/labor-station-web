<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OwnerDashboardPreferenceSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $roleSlug, string $email): User
    {
        $role = Role::create([
            'name' => ucfirst($roleSlug),
            'slug' => $roleSlug,
        ]);

        return User::create([
            'name' => 'Preference Test User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    private function validPreferences(bool $grabFoodPayout = true): array
    {
        return [
            'sales_summary' => true,
            'financial_summary' => true,
            'order_status' => true,
            'best_sellers' => false,
            'grabfood_payout' => $grabFoodPayout,
        ];
    }

    public function test_controller_denies_preference_update_before_validation_for_non_owner(): void
    {
        $staff = $this->createUser(
            'staff',
            'preference-validation-probe@example.com'
        );

        $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->putJson('/api/owner/dashboard/preferences', [
                'preferences' => 'invalid',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('owner_dashboard_preferences', [
            'user_id' => $staff->id,
        ]);
    }

    public function test_owner_preference_update_is_audited_with_before_and_after_values(): void
    {
        $owner = $this->createUser(
            'owner',
            'owner-preferences-audit@example.com'
        );

        $response = $this->actingAs($owner, 'sanctum')
            ->putJson('/api/owner/dashboard/preferences', [
                'preferences' => $this->validPreferences(false),
            ]);

        $response->assertOk()
            ->assertJsonPath('preferences.grabfood_payout', false);

        $stored = DB::table('owner_dashboard_preferences')
            ->where('user_id', $owner->id)
            ->value('preferences');

        $this->assertSame(false, json_decode($stored, true)['grabfood_payout']);

        $log = AuditLog::query()
            ->where('action', 'UPDATE_OWNER_DASHBOARD_PREFERENCES')
            ->where('user_id', $owner->id)
            ->firstOrFail();

        $this->assertSame(true, $log->metadata['before']['grabfood_payout']);
        $this->assertSame(false, $log->metadata['after']['grabfood_payout']);
    }

    public function test_unchanged_owner_preferences_do_not_create_duplicate_audit_events(): void
    {
        $owner = $this->createUser(
            'owner',
            'owner-preferences-unchanged@example.com'
        );
        $preferences = $this->validPreferences();

        $this->actingAs($owner, 'sanctum')
            ->putJson('/api/owner/dashboard/preferences', [
                'preferences' => $preferences,
            ])
            ->assertOk();

        $this->actingAs($owner, 'sanctum')
            ->putJson('/api/owner/dashboard/preferences', [
                'preferences' => $preferences,
            ])
            ->assertOk();

        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_staff_cannot_read_or_update_owner_dashboard_preferences(): void
    {
        $staff = $this->createUser(
            'staff',
            'staff-preferences-forbidden@example.com'
        );

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/dashboard/preferences')
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/owner/dashboard/preferences', [
                'preferences' => $this->validPreferences(false),
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('owner_dashboard_preferences', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
