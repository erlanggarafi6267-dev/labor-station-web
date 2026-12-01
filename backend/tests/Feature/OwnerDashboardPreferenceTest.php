<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OwnerDashboardPreferenceTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $roleSlug, string $email): User
    {
        $role = Role::create([
            'name' => ucfirst($roleSlug),
            'slug' => $roleSlug,
        ]);

        return User::create([
            'name' => 'Dashboard Preference Test',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    public function test_owner_receives_default_dashboard_preferences(): void
    {
        $owner = $this->createUser(
            'owner',
            'dashboard-pref-default@example.com'
        );

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard/preferences');

        $response->assertOk()
            ->assertExactJson([
                'preferences' => [
                    'sales_summary' => true,
                    'financial_summary' => true,
                    'order_status' => true,
                    'best_sellers' => true,
                    'grabfood_payout' => true,
                ],
            ]);
    }

    public function test_owner_can_update_allowlisted_dashboard_preferences(): void
    {
        $owner = $this->createUser(
            'owner',
            'dashboard-pref-update@example.com'
        );

        $preferences = [
            'sales_summary' => false,
            'financial_summary' => true,
            'order_status' => false,
            'best_sellers' => true,
            'grabfood_payout' => false,
        ];

        $response = $this->actingAs($owner, 'sanctum')
            ->putJson('/api/owner/dashboard/preferences', [
                'preferences' => $preferences,
            ]);

        $response->assertOk()
            ->assertJsonPath('preferences.sales_summary', false)
            ->assertJsonPath('preferences.grabfood_payout', false);

        $storedPreferences = DB::table('owner_dashboard_preferences')
            ->where('user_id', $owner->id)
            ->value('preferences');

        $this->assertSame(
            $preferences,
            json_decode((string) $storedPreferences, true)
        );

        $show = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard/preferences');

        $show->assertOk()
            ->assertExactJson(['preferences' => $preferences]);
    }

    public function test_unknown_dashboard_preference_key_is_rejected(): void
    {
        $owner = $this->createUser(
            'owner',
            'dashboard-pref-unknown@example.com'
        );

        $response = $this->actingAs($owner, 'sanctum')
            ->putJson('/api/owner/dashboard/preferences', [
                'preferences' => [
                    'sales_summary' => true,
                    'financial_summary' => true,
                    'order_status' => true,
                    'best_sellers' => true,
                    'grabfood_payout' => true,
                    'admin_override' => true,
                ],
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseMissing('owner_dashboard_preferences', [
            'user_id' => $owner->id,
        ]);
    }

    public function test_controller_rechecks_owner_role_when_role_middleware_is_bypassed(): void
    {
        $staff = $this->createUser(
            'staff',
            'dashboard-pref-staff@example.com'
        );

        $response = $this
            ->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->putJson('/api/owner/dashboard/preferences', [
                'preferences' => [
                    'sales_summary' => false,
                    'financial_summary' => true,
                    'order_status' => true,
                    'best_sellers' => true,
                    'grabfood_payout' => true,
                ],
            ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('owner_dashboard_preferences', [
            'user_id' => $staff->id,
        ]);
    }

    public function test_show_controller_rechecks_owner_role_when_role_middleware_is_bypassed(): void
    {
        $staff = $this->createUser(
            'staff',
            'dashboard-pref-show-staff@example.com'
        );

        $response = $this
            ->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/dashboard/preferences');

        $response->assertForbidden();
    }

    public function test_guest_cannot_access_dashboard_preferences(): void
    {
        $response = $this->getJson('/api/owner/dashboard/preferences');

        $response->assertUnauthorized();
    }
}
