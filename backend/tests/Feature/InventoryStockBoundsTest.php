<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\StockMovement;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryStockBoundsTest extends TestCase
{
    use RefreshDatabase;

    private function authenticateInventoryManager(): User
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $user = User::create([
            'name' => 'Inventory Test Staff',
            'email' => 'inventory-staff@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);

        foreach (['inventory.manage', 'inventory.stock.manage', 'inventory.view'] as $slug) {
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

    public function test_stock_in_that_exceeds_decimal_capacity_is_rejected_without_partial_write(): void
    {
        $this->authenticateInventoryManager();

        $ingredient = Ingredient::create([
            'name' => 'Maximum Stock Ingredient',
            'unit' => 'gram',
            'current_stock' => '99999999999.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $this->postJson("/api/inventory/{$ingredient->id}/movements", [
            'type' => 'IN',
            'quantity' => '1.000',
            'reason' => 'Overflow regression test',
        ])->assertUnprocessable();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '99999999999.000',
        ]);

        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_stock_movement_rejects_precision_beyond_three_decimal_places(): void
    {
        $this->authenticateInventoryManager();

        $ingredient = Ingredient::create([
            'name' => 'Precision Ingredient',
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $this->postJson("/api/inventory/{$ingredient->id}/movements", [
            'type' => 'IN',
            'quantity' => '0.0001',
            'reason' => 'Precision regression test',
        ])->assertUnprocessable();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '10.000',
        ]);

        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_ingredient_update_rejects_minimum_stock_precision_beyond_column_scale(): void
    {
        $this->authenticateInventoryManager();

        $ingredient = Ingredient::create([
            'name' => 'Minimum Stock Ingredient',
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '2.000',
            'is_active' => true,
        ]);

        $this->putJson("/api/inventory/{$ingredient->id}", [
            'name' => 'Minimum Stock Ingredient',
            'unit' => 'gram',
            'minimum_stock' => '1.2345',
            'is_active' => true,
        ])->assertUnprocessable();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'minimum_stock' => '2.000',
        ]);
    }
    public function test_stock_movement_responses_do_not_expose_staff_email(): void
    {
        $user = $this->authenticateInventoryManager();

        $ingredient = Ingredient::create([
            'name' => 'Privacy Ingredient',
            'unit' => 'gram',
            'current_stock' => '5.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'user_id' => $user->id,
            'type' => 'IN',
            'quantity' => '5.000',
            'stock_before' => '0.000',
            'stock_after' => '5.000',
            'reason' => 'Initial privacy test movement',
            'movement_at' => now(),
        ]);

        $this->getJson('/api/inventory/movements')
            ->assertOk()
            ->assertJsonPath('data.data.0.user.name', 'Inventory Test Staff')
            ->assertJsonMissingPath('data.data.0.user.email');
    }

}
