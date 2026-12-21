<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryPermissionBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPermissions(array $slugs, string $email): User
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $user = User::create([
            'name' => 'Inventory Boundary Staff',
            'email' => $email,
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);

        foreach ($slugs as $slug) {
            $permission = Permission::create([
                'name' => $slug,
                'slug' => $slug,
            ]);
            $user->permissions()->attach($permission->id, [
                'granted_by' => $user->id,
            ]);
        }

        Sanctum::actingAs($user);

        return $user;
    }

    private function ingredient(): Ingredient
    {
        return Ingredient::create([
            'name' => 'Boundary Test Flour',
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '1.000',
            'is_active' => true,
        ]);
    }

    public function test_inventory_view_permission_is_read_only(): void
    {
        $this->userWithPermissions(['inventory.view'], 'inventory-reader@example.test');
        $ingredient = $this->ingredient();

        $this->getJson('/api/inventory')
            ->assertOk()
            ->assertJsonPath('data.data.0.name', 'Boundary Test Flour');

        $this->getJson('/api/inventory/movements')->assertOk();

        $payload = [
            'name' => 'Boundary Test Flour',
            'unit' => 'gram',
            'minimum_stock' => '1.000',
            'is_active' => true,
        ];

        $this->postJson('/api/inventory', [
            ...$payload,
            'current_stock' => '10.000',
        ])->assertForbidden();

        $this->putJson("/api/inventory/{$ingredient->id}", $payload)
            ->assertForbidden();

        $this->deleteJson("/api/inventory/{$ingredient->id}")
            ->assertForbidden();

        $this->postJson("/api/inventory/{$ingredient->id}/movements", [
            'type' => 'IN',
            'quantity' => '1.000',
            'reason' => 'Must be denied for read-only access',
        ])->assertForbidden();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '10.000',
            'is_active' => true,
        ]);
    }

    public function test_stock_manager_can_move_stock_but_cannot_manage_ingredient_records_or_read_history(): void
    {
        $this->userWithPermissions(
            ['inventory.stock.manage'],
            'stock-operator@example.test'
        );
        $ingredient = $this->ingredient();

        $this->postJson("/api/inventory/{$ingredient->id}/movements", [
            'type' => 'IN',
            'quantity' => '2.000',
            'reason' => 'Authorized stock receipt',
        ])->assertCreated();

        $this->getJson('/api/inventory')->assertForbidden();
        $this->getJson('/api/inventory/movements')->assertForbidden();
        $this->postJson('/api/inventory', [
            'name' => 'Unauthorized Ingredient',
            'unit' => 'gram',
            'current_stock' => '0.000',
            'minimum_stock' => '0.000',
        ])->assertForbidden();

        $this->putJson("/api/inventory/{$ingredient->id}", [
            'name' => 'Changed Ingredient',
            'unit' => 'gram',
            'minimum_stock' => '1.000',
            'is_active' => true,
        ])->assertForbidden();

        $this->deleteJson("/api/inventory/{$ingredient->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '12.000',
            'name' => 'Boundary Test Flour',
        ]);
    }

    public function test_ingredient_manager_can_manage_records_but_cannot_move_stock_without_stock_permission(): void
    {
        $this->userWithPermissions(
            ['inventory.manage', 'inventory.view'],
            'ingredient-manager@example.test'
        );
        $ingredient = $this->ingredient();

        $this->postJson('/api/inventory', [
            'name' => 'New Managed Ingredient',
            'unit' => 'gram',
            'current_stock' => '0.000',
            'minimum_stock' => '0.000',
        ])->assertCreated();

        $this->putJson("/api/inventory/{$ingredient->id}", [
            'name' => 'Updated Ingredient',
            'unit' => 'gram',
            'minimum_stock' => '2.000',
            'is_active' => true,
        ])->assertOk();

        $this->postJson("/api/inventory/{$ingredient->id}/movements", [
            'type' => 'OUT',
            'quantity' => '1.000',
            'reason' => 'Must be denied without stock permission',
        ])->assertForbidden();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'name' => 'Updated Ingredient',
            'current_stock' => '10.000',
        ]);
    }

    public function test_owner_retains_full_inventory_access_without_explicit_permission_rows(): void
    {
        $role = Role::create(['name' => 'Owner', 'slug' => 'owner']);
        $owner = User::create([
            'name' => 'Inventory Owner',
            'email' => 'inventory-owner@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);
        Sanctum::actingAs($owner);

        $ingredient = $this->ingredient();

        $this->getJson('/api/inventory')->assertOk();

        $this->postJson('/api/inventory', [
            'name' => 'Owner Created Ingredient',
            'unit' => 'gram',
            'current_stock' => '0.000',
            'minimum_stock' => '0.000',
        ])->assertCreated();

        $this->postJson("/api/inventory/{$ingredient->id}/movements", [
            'type' => 'IN',
            'quantity' => '1.000',
            'reason' => 'Owner stock receipt',
        ])->assertCreated();
    }


    public function test_stale_owner_role_cache_cannot_bypass_persisted_permission_middleware(): void
    {
        $ownerRole = Role::create(['name' => 'Owner', 'slug' => 'owner']);
        $staffRole = Role::create(['name' => 'Staff', 'slug' => 'staff']);

        $user = User::create([
            'name' => 'Stale Inventory Owner',
            'email' => 'stale-inventory-owner@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $ownerRole->id,
        ]);

        // Retain an Owner relationship on the in-memory authenticated instance.
        $user->load('role');

        // Persist a downgrade independently of that stale model instance.
        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $user->id)
            ->update(['role_id' => $staffRole->id]);

        Sanctum::actingAs($user);

        $this->getJson('/api/inventory')
            ->assertForbidden();

        $this->postJson('/api/inventory', [
            'name' => 'Unauthorized Ingredient',
            'unit' => 'gram',
            'current_stock' => '0.000',
            'minimum_stock' => '0.000',
        ])->assertForbidden();

        $this->assertDatabaseCount('ingredients', 0);
    }

}
