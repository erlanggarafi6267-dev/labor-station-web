<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StaffWorkspaceAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createAccount(
        string $email,
        string $roleSlug,
        array $permissionSlugs = []
    ): User {
        $role = Role::firstOrCreate(
            ['slug' => $roleSlug],
            ['name' => ucfirst($roleSlug)]
        );

        $user = User::create([
            'name' => 'Workspace ' . ucfirst($roleSlug),
            'email' => $email,
            'password' => Hash::make('WorkspaceTest-2026!'),
            'role_id' => $role->id,
        ]);

        foreach ($permissionSlugs as $slug) {
            $permission = Permission::firstOrCreate(
                ['slug' => $slug],
                ['name' => ucwords(str_replace('.', ' ', $slug))]
            );

            $user->permissions()->attach($permission->id);
        }

        return $user;
    }

    public function test_login_returns_the_server_assigned_role_for_owner_admin_and_staff(): void
    {
        foreach (['owner', 'admin', 'staff'] as $roleSlug) {
            $user = $this->createAccount(
                $roleSlug . '@workspace-test.local',
                $roleSlug
            );

            $response = $this
                ->withHeader('Origin', 'http://localhost:3000')
                ->postJson('/api/login', [
                    'email' => $user->email,
                    'password' => 'WorkspaceTest-2026!',
                ]);

            $response
                ->assertOk()
                ->assertJsonPath('user.id', $user->id)
                ->assertJsonPath('user.role', $roleSlug);
        }
    }

    public function test_staff_session_exposes_only_server_granted_permissions(): void
    {
        $staff = $this->createAccount(
            'staff-me@workspace-test.local',
            'staff',
            ['product.view', 'transaction.create']
        );

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.role', 'staff')
            ->assertJsonPath('user.permissions', [
                'product.view',
                'transaction.create',
            ]);
    }

    public function test_admin_session_is_identified_as_admin_not_staff_or_owner(): void
    {
        $admin = $this->createAccount(
            'admin-me@workspace-test.local',
            'admin',
            ['transaction.view']
        );

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.role', 'admin')
            ->assertJsonPath('user.permissions', ['transaction.view']);
    }

    public function test_staff_without_transaction_create_permission_cannot_create_transaction(): void
    {
        $staff = $this->createAccount(
            'staff-no-create@workspace-test.local',
            'staff',
            ['product.view']
        );

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [[
                    'item_type' => 'MANUAL',
                    'name' => 'Kopi Pengujian',
                    'unit_price' => 12000,
                    'quantity' => 1,
                ]],
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_staff_with_transaction_create_permission_creates_transaction_as_authenticated_user(): void
    {
        $staff = $this->createAccount(
            'staff-create@workspace-test.local',
            'staff',
            ['transaction.create']
        );

        $forgedUser = $this->createAccount(
            'forged-user@workspace-test.local',
            'admin'
        );

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', [
                'user_id' => $forgedUser->id,
                'sales_channel' => 'OFFLINE',
                'items' => [[
                    'item_type' => 'MANUAL',
                    'name' => 'Kopi Manual',
                    'unit_price' => 15000,
                    'quantity' => 2,
                ]],
            ]);

        $response->assertCreated();

        $transactionId = $response->json('data.id');

        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'user_id' => $staff->id,
            'sales_channel' => 'OFFLINE',
            'subtotal' => 30000,
            'total' => 30000,
        ]);

        $this->assertDatabaseMissing('transactions', [
            'id' => $transactionId,
            'user_id' => $forgedUser->id,
        ]);
    }

    public function test_staff_cannot_access_owner_only_stock_usage_endpoint(): void
    {
        $staff = $this->createAccount(
            'staff-stock-usage@workspace-test.local',
            'staff',
            ['transaction.view']
        );

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/transactions/999999/stock-usage')
            ->assertForbidden();
    }

    public function test_admin_cannot_access_owner_only_stock_usage_endpoint(): void
    {
        $admin = $this->createAccount(
            'admin-stock-usage@workspace-test.local',
            'admin',
            ['transaction.view']
        );

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/transactions/999999/stock-usage')
            ->assertForbidden();
    }

    public function test_staff_without_payment_permission_cannot_process_payment(): void
    {
        $staff = $this->createAccount(
            'staff-no-payment@workspace-test.local',
            'staff',
            ['transaction.create', 'transaction.view']
        );

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions/999999/payment', [
                'payment_method' => 'CASH',
                'amount' => 10000,
            ])
            ->assertForbidden();
    }

    public function test_staff_without_transaction_view_permission_cannot_list_transactions(): void
    {
        $staff = $this->createAccount(
            'staff-no-view@workspace-test.local',
            'staff',
            ['transaction.create']
        );

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/transactions')
            ->assertForbidden();
    }

    public function test_guest_cannot_access_staff_session_or_transaction_api(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $this->postJson('/api/transactions', [])->assertUnauthorized();
    }
}
