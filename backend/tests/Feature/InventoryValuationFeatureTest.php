<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryValuationFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email, string $roleSlug, array $permissions = []): User
    {
        $role = Role::firstOrCreate(
            ['slug' => $roleSlug],
            ['name' => ucfirst($roleSlug)]
        );

        $user = User::create([
            'name' => 'Inventory Valuation User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        foreach ($permissions as $slug) {
            $permission = Permission::firstOrCreate(
                ['slug' => $slug],
                ['name' => ucwords(str_replace('.', ' ', $slug))]
            );
            $user->permissions()->attach($permission->id);
        }

        return $user;
    }

    private function createIngredient(string $name, string $stock = '10.000'): Ingredient
    {
        return Ingredient::create([
            'name' => $name,
            'unit' => 'gram',
            'current_stock' => $stock,
            'minimum_stock' => '1.000',
            'is_active' => true,
        ]);
    }

    public function test_owner_can_set_cost_basis_and_view_inventory_valuation(): void
    {
        $owner = $this->createUser('inventory-valuation-owner@example.com', 'owner');
        $ingredient = $this->createIngredient('Gula Valuation');

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/inventory/{$ingredient->id}/cost", [
                'average_unit_cost' => '100.00',
                'reason' => 'Cost basis diverifikasi dari invoice pembelian.',
            ])
            ->assertOk()
            ->assertJsonPath('data.average_unit_cost', '100.00')
            ->assertJsonPath('data.inventory_value', '1000.00')
            ->assertJsonPath('data.cost_basis_known', true);

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'average_unit_cost' => '100.00',
            'current_stock' => '10.000',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'SET_INGREDIENT_COST_BASIS',
            'entity_type' => 'INGREDIENT',
            'entity_id' => $ingredient->id,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/inventory/valuation')
            ->assertOk()
            ->assertJsonPath('data.summary.total_ingredients', 1)
            ->assertJsonPath('data.summary.valued_ingredients', 1)
            ->assertJsonPath('data.summary.unvalued_ingredients', 0)
            ->assertJsonPath('data.summary.valuation_completeness_percent', 100)
            ->assertJsonPath('data.summary.total_inventory_value', '1000.00')
            ->assertJsonPath('data.ingredients.0.average_unit_cost', '100.00')
            ->assertJsonPath('data.ingredients.0.inventory_value', '1000.00');
    }

    public function test_owner_valuation_marks_opening_stock_without_verified_cost_as_unvalued(): void
    {
        $owner = $this->createUser('inventory-valuation-unknown@example.com', 'owner');
        $this->createIngredient('Bahan Tanpa Cost');

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/inventory/valuation')
            ->assertOk()
            ->assertJsonPath('data.summary.valued_ingredients', 0)
            ->assertJsonPath('data.summary.unvalued_ingredients', 1)
            ->assertJsonPath('data.summary.valuation_completeness_percent', 0)
            ->assertJsonPath('data.summary.total_inventory_value', '0.00')
            ->assertJsonPath('data.ingredients.0.cost_basis_known', false)
            ->assertJsonPath('data.ingredients.0.average_unit_cost', null)
            ->assertJsonPath('data.ingredients.0.inventory_value', null);
    }

    public function test_non_owner_cannot_set_or_view_inventory_costs_even_with_inventory_permissions(): void
    {
        $staff = $this->createUser(
            'inventory-valuation-staff@example.com',
            'staff',
            ['inventory.manage', 'inventory.view']
        );
        $ingredient = $this->createIngredient('Bahan Rahasia Cost');

        $this->actingAs($staff, 'sanctum')
            ->patchJson("/api/inventory/{$ingredient->id}/cost", [
                'average_unit_cost' => '100.00',
                'reason' => 'Tidak berwenang menetapkan cost basis.',
            ])
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/inventory/valuation')
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->patchJson("/api/inventory/{$ingredient->id}/cost", [
                'average_unit_cost' => '100.00',
                'reason' => 'Mencoba melewati middleware role.',
            ])
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/inventory')
            ->assertOk()
            ->assertJsonMissingPath('data.data.0.average_unit_cost');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'average_unit_cost' => null,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'SET_INGREDIENT_COST_BASIS',
            'entity_id' => $ingredient->id,
        ]);
    }

    public function test_cost_basis_requires_a_reason_and_nonnegative_money_precision(): void
    {
        $owner = $this->createUser('inventory-valuation-validation@example.com', 'owner');
        $ingredient = $this->createIngredient('Bahan Cost Validation');

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/inventory/{$ingredient->id}/cost", [
                'average_unit_cost' => '-1.00',
                'reason' => 'Biaya negatif.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('average_unit_cost');

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/inventory/{$ingredient->id}/cost", [
                'average_unit_cost' => '100.123',
                'reason' => '',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['average_unit_cost', 'reason']);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/inventory/{$ingredient->id}/cost", [
                'average_unit_cost' => '100.00',
                'reason' => '     ',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'average_unit_cost' => null,
        ]);
    }

    public function test_owner_valuation_rejects_malformed_non_null_cost_basis(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->markTestSkipped('Malformed DECIMAL values cannot be stored by PostgreSQL.');
        }

        $owner = $this->createUser('inventory-valuation-corrupt-cost@example.com', 'owner');
        $ingredient = $this->createIngredient('Bahan Cost Corrupt');

        DB::table('ingredients')
            ->where('id', $ingredient->id)
            ->update(['average_unit_cost' => 'not-a-money-value']);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/inventory/valuation')
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'Cost basis bahan baku tidak valid; valuasi dihentikan sampai data direkonsiliasi.'
            );
    }

    public function test_postgresql_rejects_partial_restoration_cost_snapshots(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Constraint behavior is verified on PostgreSQL CI.');
        }

        $owner = $this->createUser('inventory-snapshot-constraint@example.com', 'owner');
        $ingredient = $this->createIngredient('Bahan Snapshot Constraint');
        $now = now();

        $transactionId = DB::table('transactions')->insertGetId([
            'invoice_number' => 'INV-SNAPSHOT-CONSTRAINT-001',
            'user_id' => $owner->id,
            'sales_channel' => 'OFFLINE',
            'order_status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'subtotal' => 10000,
            'discount' => 0,
            'total' => 10000,
            'completed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $transactionItemId = DB::table('transaction_items')->insertGetId([
            'transaction_id' => $transactionId,
            'product_id' => null,
            'product_name_snapshot' => 'Produk Snapshot Constraint',
            'unit_price' => 10000,
            'quantity' => 1,
            'subtotal' => 10000,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $consumptionId = DB::table('transaction_inventory_consumptions')->insertGetId([
            'transaction_id' => $transactionId,
            'recorded_by' => $owner->id,
            'recorded_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $usageMovementId = DB::table('stock_movements')->insertGetId([
            'ingredient_id' => $ingredient->id,
            'transaction_id' => $transactionId,
            'user_id' => $owner->id,
            'type' => 'OUT',
            'quantity' => '1.000',
            'stock_before' => '10.000',
            'stock_after' => '9.000',
            'reason' => 'Fixture for cost snapshot constraint test',
            'movement_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $usageId = DB::table('transaction_ingredient_usages')->insertGetId([
            'consumption_id' => $consumptionId,
            'transaction_item_id' => $transactionItemId,
            'transaction_item_name_snapshot' => 'Produk Snapshot Constraint',
            'temperature_snapshot' => null,
            'ingredient_id' => $ingredient->id,
            'stock_movement_id' => $usageMovementId,
            'quantity' => '1.000',
            'unit_snapshot' => 'gram',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $refundId = DB::table('refunds')->insertGetId([
            'transaction_id' => $transactionId,
            'processed_by' => $owner->id,
            'amount' => 10000,
            'method' => 'CASH',
            'reason' => 'Fixture for cost snapshot constraint test',
            'refunded_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $restorationId = DB::table('transaction_inventory_restorations')->insertGetId([
            'transaction_id' => $transactionId,
            'refund_id' => $refundId,
            'restored_by' => $owner->id,
            'restored_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $restorationMovementId = DB::table('stock_movements')->insertGetId([
            'ingredient_id' => $ingredient->id,
            'refund_id' => $refundId,
            'reverses_movement_id' => $usageMovementId,
            'user_id' => $owner->id,
            'type' => 'IN',
            'quantity' => '1.000',
            'stock_before' => '9.000',
            'stock_after' => '10.000',
            'reason' => 'Fixture for cost snapshot constraint test',
            'movement_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            DB::table('transaction_ingredient_restorations')->insert([
                'restoration_id' => $restorationId,
                'usage_id' => $usageId,
                'stock_movement_id' => $restorationMovementId,
                'quantity' => '1.000',
                'unit_snapshot' => 'gram',
                'unit_cost_snapshot_cents' => 10000,
                'line_cost_snapshot_cents' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->fail('PostgreSQL accepted a partial restoration cost snapshot.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString(
                'transaction_ingredient_restorations_cost_snapshot_check',
                $exception->getMessage()
            );
        }
    }
}
