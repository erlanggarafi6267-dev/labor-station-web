<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasPermission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReadEndpointAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createUnprivilegedStaff(): User
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        return User::create([
            'name' => 'Unprivileged Staff',
            'email' => 'read-guard-' . uniqid() . '@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    public function test_product_catalog_read_rechecks_permission_when_middleware_is_bypassed(): void
    {
        $user = $this->createUnprivilegedStaff();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->getJson('/api/products?sales_channel=OFFLINE')
            ->assertForbidden();
    }

    public function test_product_management_reads_recheck_permission_when_middleware_is_bypassed(): void
    {
        $user = $this->createUnprivilegedStaff();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->getJson('/api/owner/products')
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->getJson('/api/owner/products/1')
            ->assertForbidden();
    }

    public function test_transaction_reads_recheck_permission_when_middleware_is_bypassed(): void
    {
        $user = $this->createUnprivilegedStaff();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->getJson('/api/transactions')
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->getJson('/api/transactions/1')
            ->assertForbidden();
    }

    public function test_expense_reads_recheck_permission_when_middleware_is_bypassed(): void
    {
        $user = $this->createUnprivilegedStaff();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->getJson('/api/expenses')
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->getJson('/api/expenses/1')
            ->assertForbidden();
    }

    public function test_inventory_reads_recheck_permission_when_middleware_is_bypassed(): void
    {
        $user = $this->createUnprivilegedStaff();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->getJson('/api/inventory')
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->getJson('/api/inventory/movements')
            ->assertForbidden();
    }
}
