<?php

namespace Tests\Feature;

use App\Models\AuditLog;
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

    public function test_physical_stock_adjustment_can_set_stock_to_zero(): void
    {
        $this->authenticateInventoryManager();

        $ingredient = Ingredient::create([
            'name' => 'Zero Stock Ingredient',
            'unit' => 'gram',
            'current_stock' => '5.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $this->postJson("/api/inventory/{$ingredient->id}/movements", [
            'type' => 'ADJUSTMENT',
            'quantity' => '0.000',
            'reason' => 'Physical count confirms no stock',
        ])
            ->assertCreated()
            ->assertJsonPath('data.stock_after', '0.000')
            ->assertJsonPath('data.ingredient.name', 'Zero Stock Ingredient')
            ->assertJsonMissingPath('data.ingredient.current_stock')
            ->assertJsonMissingPath('data.ingredient.minimum_stock')
            ->assertJsonMissingPath('data.ingredient.is_active');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '0.000',
        ]);

        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingredient->id,
            'type' => 'ADJUSTMENT',
            'quantity' => '0.000',
            'stock_before' => '5.000',
            'stock_after' => '0.000',
        ]);
    }

    public function test_inventory_search_is_case_insensitive_and_sqlite_compatible(): void
    {
        $this->authenticateInventoryManager();

        Ingredient::create([
            'name' => 'Cold Brew Base',
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '2.000',
            'is_active' => true,
        ]);

        $this->getJson('/api/inventory?search=brew')
            ->assertOk()
            ->assertJsonPath('data.data.0.name', 'Cold Brew Base');
    }

    public function test_movement_history_can_be_filtered_by_end_date_without_start_date(): void
    {
        $user = $this->authenticateInventoryManager();

        $ingredient = Ingredient::create([
            'name' => 'Date Filter Ingredient',
            'unit' => 'gram',
            'current_stock' => '1.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'user_id' => $user->id,
            'type' => 'IN',
            'quantity' => '1.000',
            'stock_before' => '0.000',
            'stock_after' => '1.000',
            'reason' => 'Date filter test',
            'movement_at' => now(),
        ]);

        $this->getJson('/api/inventory/movements?to=' . now()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.total', 1);
    }

    public function test_ingredient_creation_rejects_whitespace_padded_duplicate_name(): void
    {
        $this->authenticateInventoryManager();

        Ingredient::create([
            'name' => 'Wheat Flour',
            'unit' => 'gram',
            'current_stock' => '0.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $this->postJson('/api/inventory', [
            'name' => '  Wheat Flour  ',
            'unit' => 'gram',
            'current_stock' => '0.000',
            'minimum_stock' => '0.000',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('name');

        $this->assertDatabaseCount('ingredients', 1);
    }

    public function test_ingredient_update_rejects_whitespace_padded_duplicate_name(): void
    {
        $this->authenticateInventoryManager();

        $existing = Ingredient::create([
            'name' => 'Wheat Flour',
            'unit' => 'gram',
            'current_stock' => '0.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $target = Ingredient::create([
            'name' => 'White Sugar',
            'unit' => 'gram',
            'current_stock' => '0.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $this->putJson("/api/inventory/{$target->id}", [
            'name' => '  Wheat Flour  ',
            'unit' => 'gram',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('name');

        $this->assertDatabaseHas('ingredients', [
            'id' => $existing->id,
            'name' => 'Wheat Flour',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $target->id,
            'name' => 'White Sugar',
        ]);
    }


    public function test_stock_movement_pages_use_a_stable_id_tiebreaker_for_equal_timestamps(): void
    {
        $user = $this->authenticateInventoryManager();

        $ingredient = Ingredient::create([
            'name' => 'Stable Movement Ordering Ingredient',
            'unit' => 'gram',
            'current_stock' => '3.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $movementTime = now();

        $first = StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'user_id' => $user->id,
            'type' => 'IN',
            'quantity' => '1.000',
            'stock_before' => '0.000',
            'stock_after' => '1.000',
            'reason' => 'Stable ordering one',
            'movement_at' => $movementTime,
        ]);

        $second = StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'user_id' => $user->id,
            'type' => 'IN',
            'quantity' => '1.000',
            'stock_before' => '1.000',
            'stock_after' => '2.000',
            'reason' => 'Stable ordering two',
            'movement_at' => $movementTime,
        ]);

        $third = StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'user_id' => $user->id,
            'type' => 'IN',
            'quantity' => '1.000',
            'stock_before' => '2.000',
            'stock_after' => '3.000',
            'reason' => 'Stable ordering three',
            'movement_at' => $movementTime,
        ]);

        $this->getJson('/api/inventory/movements?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $third->id);

        $this->getJson('/api/inventory/movements?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $second->id);

        $this->getJson('/api/inventory/movements?per_page=1&page=3')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $first->id);
    }


    public function test_stock_movement_and_central_audit_record_are_persisted_together(): void
    {
        $user = $this->authenticateInventoryManager();

        $ingredient = Ingredient::create([
            'name' => 'Audited Stock Ingredient',
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '1.000',
            'is_active' => true,
        ]);

        $response = $this->postJson("/api/inventory/{$ingredient->id}/movements", [
            'type' => 'OUT',
            'quantity' => '2.500',
            'reason' => 'Audited stock issue',
        ])->assertCreated();

        $movementId = $response->json('data.id');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '7.500',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'id' => $movementId,
            'ingredient_id' => $ingredient->id,
            'user_id' => $user->id,
            'type' => 'OUT',
            'quantity' => '2.500',
            'stock_before' => '10.000',
            'stock_after' => '7.500',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'INVENTORY_STOCK_MOVEMENT_RECORDED',
            'entity_type' => 'INGREDIENT',
            'entity_id' => $ingredient->id,
            'metadata->movement_id' => $movementId,
            'metadata->type' => 'OUT',
            'metadata->quantity' => '2.500',
            'metadata->stock_before' => '10.000',
            'metadata->stock_after' => '7.500',
        ]);
    }

    public function test_initial_inventory_stock_is_recorded_in_both_ledgers(): void
    {
        $user = $this->authenticateInventoryManager();

        $response = $this->postJson('/api/inventory', [
            'name' => 'Initial Audited Ingredient',
            'unit' => 'gram',
            'current_stock' => '12.500',
            'minimum_stock' => '2.000',
        ])->assertCreated();

        $ingredientId = $response->json('data.id');

        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingredientId,
            'user_id' => $user->id,
            'type' => 'IN',
            'quantity' => '12.500',
            'stock_before' => '0.000',
            'stock_after' => '12.500',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'INVENTORY_CREATED',
            'entity_type' => 'INGREDIENT',
            'entity_id' => $ingredientId,
        ]);
        $this->assertSame(
            1,
            AuditLog::query()
                ->where('action', 'INVENTORY_STOCK_MOVEMENT_RECORDED')
                ->where('entity_id', $ingredientId)
                ->count()
        );
    }

    public function test_inventory_metadata_update_and_deactivation_are_audited(): void
    {
        $user = $this->authenticateInventoryManager();

        $ingredient = Ingredient::create([
            'name' => 'Lifecycle Audited Ingredient',
            'unit' => 'gram',
            'current_stock' => '5.000',
            'minimum_stock' => '1.000',
            'is_active' => true,
        ]);

        $this->putJson("/api/inventory/{$ingredient->id}", [
            'name' => 'Lifecycle Audited Ingredient Updated',
            'unit' => 'gram',
            'minimum_stock' => '2.000',
            'is_active' => true,
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'INVENTORY_UPDATED',
            'entity_type' => 'INGREDIENT',
            'entity_id' => $ingredient->id,
            'metadata->before->minimum_stock' => '1.000',
            'metadata->after->minimum_stock' => '2.000',
        ]);

        $this->deleteJson("/api/inventory/{$ingredient->id}")
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'INVENTORY_DEACTIVATED',
            'entity_type' => 'INGREDIENT',
            'entity_id' => $ingredient->id,
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'is_active' => false,
        ]);
    }



    public function test_failed_central_audit_write_rolls_back_stock_and_movement_atomically(): void
    {
        $this->authenticateInventoryManager();

        $ingredient = Ingredient::create([
            'name' => 'Audit Failure Rollback Ingredient',
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '1.000',
            'is_active' => true,
        ]);

        AuditLog::creating(function (): void {
            throw new \RuntimeException('Simulated audit persistence failure.');
        });

        $this->withoutExceptionHandling();

        try {
            $this->postJson("/api/inventory/{$ingredient->id}/movements", [
                'type' => 'OUT',
                'quantity' => '3.000',
                'reason' => 'Must roll back when audit persistence fails',
            ]);

            $this->fail('Expected the audit persistence failure to abort the request.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Simulated audit persistence failure.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '10.000',
        ]);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }



    public function test_stock_movement_preserves_milli_unit_precision_near_decimal_capacity(): void
    {
        $this->authenticateInventoryManager();

        $ingredient = Ingredient::create([
            'name' => 'High Precision Stock Ingredient',
            'unit' => 'gram',
            'current_stock' => '99999999999.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $this->postJson("/api/inventory/{$ingredient->id}/movements", [
            'type' => 'IN',
            'quantity' => '0.001',
            'reason' => 'Precision-preserving receipt at high stock value',
        ])->assertCreated();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '99999999999.001',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingredient->id,
            'type' => 'IN',
            'quantity' => '0.001',
            'stock_before' => '99999999999.000',
            'stock_after' => '99999999999.001',
        ]);
    }



    public function test_stock_movement_accepts_leading_zeroes_without_losing_decimal_precision(): void
    {
        $this->authenticateInventoryManager();

        $ingredient = Ingredient::create([
            'name' => 'Leading Zero Stock Ingredient',
            'unit' => 'gram',
            'current_stock' => '5.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $this->postJson("/api/inventory/{$ingredient->id}/movements", [
            'type' => 'OUT',
            'quantity' => '0001.500',
            'reason' => 'Normalize equivalent decimal stock input',
        ])->assertCreated();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '3.500',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingredient->id,
            'type' => 'OUT',
            'quantity' => '1.500',
            'stock_before' => '5.000',
            'stock_after' => '3.500',
        ]);
    }

}
