<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Refund;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OwnerDashboardSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createOwner(): User
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        return User::create([
            'name' => 'Test Owner',
            'email' => 'owner-dashboard@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    private function createTransaction(
        User $user,
        string $orderStatus,
        int $total
    ): Transaction {
        return Transaction::create([
            'invoice_number' => 'LS-DASH-' . uniqid(),
            'user_id' => $user->id,
            'customer_name' => 'Pelanggan Test',
            'sales_channel' => 'OFFLINE',
            'order_status' => $orderStatus,
            'payment_status' => 'UNPAID',
            'subtotal' => $total,
            'discount' => 0,
            'total' => $total,
        ]);
    }

    public function test_cancelled_orders_are_counted_in_order_statuses(): void
    {
        $owner = $this->createOwner();

        $this->createTransaction($owner, 'NEW', 15000);
        $this->createTransaction($owner, 'PREPARING', 20000);
        $this->createTransaction($owner, 'CANCELLED', 10000);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today');

        $response->assertOk();

        $response->assertJsonPath(
            'transactions.order_statuses.NEW',
            1
        );

        $response->assertJsonPath(
            'transactions.order_statuses.PREPARING',
            1
        );

        $response->assertJsonPath(
            'transactions.order_statuses.CANCELLED',
            1
        );
    }

    public function test_cancelled_orders_are_excluded_from_sales_and_total_transactions(): void
    {
        $owner = $this->createOwner();

        $this->createTransaction($owner, 'NEW', 15000);
        $this->createTransaction($owner, 'CANCELLED', 10000);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today');

        $response->assertOk();

        $response->assertJsonPath(
            'sales.offline',
            15000
        );

        $response->assertJsonPath(
            'sales.gross_total',
            15000
        );

        $response->assertJsonPath(
            'transactions.total',
            1
        );

        $response->assertJsonPath(
            'transactions.order_statuses.CANCELLED',
            1
        );
    }

    public function test_refunds_are_attributed_to_the_period_they_are_processed(): void
    {
        $owner = $this->createOwner();

        $olderTransaction = $this->createTransaction(
            $owner,
            'COMPLETED',
            20000
        );

        DB::table('transactions')
            ->where('id', $olderTransaction->id)
            ->update(['created_at' => now()->subDays(2)]);

        Payment::create([
            'transaction_id' => $olderTransaction->id,
            'verified_by' => $owner->id,
            'method' => 'CASH',
            'amount' => 20000,
            'paid_at' => now(),
        ]);

        $olderTransaction->update(['payment_status' => 'PAID']);

        Refund::create([
            'transaction_id' => $olderTransaction->id,
            'processed_by' => $owner->id,
            'amount' => 20000,
            'method' => 'CASH',
            'reason' => 'Refund diproses pada periode sekarang.',
            'refunded_at' => now(),
        ]);

        $this->createTransaction($owner, 'COMPLETED', 50000);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today');

        $response->assertOk()
            ->assertJsonPath('sales.offline', 50000)
            ->assertJsonPath('customer_payment_confirmations.offline', 20000)
            ->assertJsonPath('refunds.total', 20000)
            ->assertJsonPath('sales.net_total', 50000);
    }

    public function test_guest_cannot_access_owner_dashboard(): void
    {
        $response = $this->getJson('/api/owner/dashboard');

        $response->assertUnauthorized();
    }

    public function test_staff_cannot_access_owner_dashboard(): void
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $staff = User::create([
            'name' => 'Test Staff',
            'email' => 'staff-dashboard@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        $response = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/dashboard');

        $response->assertForbidden();
    }
    public function test_controller_rechecks_owner_role_when_role_middleware_is_bypassed(): void
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $staff = User::create([
            'name' => 'Test Staff',
            'email' => 'staff-bypass-dashboard@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        $this->withoutMiddleware(EnsureUserHasRole::class);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/dashboard')
            ->assertForbidden();
    }

    public function test_dashboard_preferences_recheck_owner_role_when_middleware_is_bypassed(): void
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $staff = User::create([
            'name' => 'Test Staff',
            'email' => 'staff-bypass-preferences@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        $this->withoutMiddleware(EnsureUserHasRole::class);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/dashboard/preferences')
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/owner/dashboard/preferences', [
                'preferences' => [
                    'sales_summary' => false,
                    'financial_summary' => false,
                    'order_status' => false,
                    'best_sellers' => false,
                    'grabfood_payout' => false,
                ],
            ])
            ->assertForbidden();
    }


    public function test_updating_dashboard_preferences_preserves_original_created_at(): void
    {
        $owner = $this->createOwner();
        $payload = [
            'preferences' => [
                'sales_summary' => true,
                'financial_summary' => false,
                'order_status' => true,
                'best_sellers' => false,
                'grabfood_payout' => true,
            ],
        ];

        $this->actingAs($owner, 'sanctum')
            ->putJson('/api/owner/dashboard/preferences', $payload)
            ->assertOk();

        $originalCreatedAt = now()->subDay()->startOfSecond();

        DB::table('owner_dashboard_preferences')
            ->where('user_id', $owner->id)
            ->update(['created_at' => $originalCreatedAt]);

        $this->actingAs($owner, 'sanctum')
            ->putJson('/api/owner/dashboard/preferences', [
                'preferences' => [
                    'sales_summary' => false,
                    'financial_summary' => true,
                    'order_status' => false,
                    'best_sellers' => true,
                    'grabfood_payout' => false,
                ],
            ])
            ->assertOk();

        $this->assertSame(
            $originalCreatedAt->toDateTimeString(),
            DB::table('owner_dashboard_preferences')
                ->where('user_id', $owner->id)
                ->value('created_at')
        );
    }

}