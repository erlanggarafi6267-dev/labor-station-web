<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasPermission;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockOpnameSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(string $email, array $permissions = []): User
    {
        $role = Role::firstOrCreate(
            ['slug' => 'staff'],
            ['name' => 'Staff']
        );

        $user = User::create([
            'name' => 'Stock Opname Operator',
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

    private function createIngredient(string $name, string $stock): Ingredient
    {
        return Ingredient::create([
            'name' => $name,
            'unit' => 'gram',
            'current_stock' => $stock,
            'minimum_stock' => '1.000',
            'is_active' => true,
        ]);
    }

    private function payload(array $items, ?string $key = null): array
    {
        return [
            'idempotency_key' => $key ?? (string) Str::uuid(),
            'counted_at' => now()->toIso8601String(),
            'notes' => 'Hitung fisik setelah tutup operasional.',
            'items' => $items,
        ];
    }

    public function test_create_stock_opname_saves_system_snapshot_without_changing_stock(): void
    {
        $manager = $this->createStaff('opname-create@example.com', [
            'inventory.view',
            'inventory.stock.manage',
        ]);
        $sugar = $this->createIngredient('Gula Opname', '5.000');
        $milk = $this->createIngredient('Susu Opname', '3.000');

        $response = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $sugar->id, 'counted_quantity' => '4.500'],
                ['ingredient_id' => $milk->id, 'counted_quantity' => '3.000'],
            ]))
            ->assertCreated()
            ->assertJsonPath('data.status', 'DRAFT')
            ->assertJsonPath('data.items_count', 2)
            ->assertJsonPath('data.items.0.system_quantity', '5.000')
            ->assertJsonPath('data.items.0.counted_quantity', '4.500')
            ->assertJsonPath('data.items.0.difference_quantity', '-0.500');

        $opnameId = $response->json('data.id');

        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/inventory/opnames/{$opnameId}")
            ->assertOk()
            ->assertJsonPath('data.items_count', 2)
            ->assertJsonCount(2, 'data.items');

        $this->assertDatabaseHas('stock_opnames', [
            'id' => $opnameId,
            'status' => 'DRAFT',
            'created_by' => $manager->id,
        ]);
        $this->assertDatabaseHas('stock_opname_items', [
            'stock_opname_id' => $opnameId,
            'ingredient_id' => $sugar->id,
            'system_quantity' => '5.000',
            'counted_quantity' => '4.500',
            'difference_quantity' => '-0.500',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $sugar->id,
            'current_stock' => '5.000',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $milk->id,
            'current_stock' => '3.000',
        ]);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id,
            'action' => 'CREATE_STOCK_OPNAME',
            'entity_type' => 'STOCK_OPNAME',
            'entity_id' => $opnameId,
        ]);
    }

    public function test_finalize_applies_only_real_differences_as_adjustments_atomically(): void
    {
        $manager = $this->createStaff('opname-finalize@example.com', [
            'inventory.view',
            'inventory.stock.manage',
        ]);
        $sugar = $this->createIngredient('Gula Final', '5.000');
        $milk = $this->createIngredient('Susu Final', '3.000');

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $sugar->id, 'counted_quantity' => '4.500'],
                ['ingredient_id' => $milk->id, 'counted_quantity' => '3.000'],
            ]))
            ->assertCreated();

        $opnameId = $created->json('data.id');

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/inventory/opnames/{$opnameId}/finalize")
            ->assertOk()
            ->assertJsonPath('data.status', 'FINALIZED')
            ->assertJsonPath('data.adjusted_count', 1)
            ->assertJsonPath('data.items.0.stock_movement.type', 'ADJUSTMENT');

        $this->assertDatabaseHas('ingredients', [
            'id' => $sugar->id,
            'current_stock' => '4.500',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $milk->id,
            'current_stock' => '3.000',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $sugar->id,
            'type' => 'ADJUSTMENT',
            'quantity' => '4.500',
            'stock_before' => '5.000',
            'stock_after' => '4.500',
        ]);
        $this->assertDatabaseMissing('stock_movements', [
            'ingredient_id' => $milk->id,
            'type' => 'ADJUSTMENT',
        ]);
        $this->assertDatabaseHas('stock_opnames', [
            'id' => $opnameId,
            'status' => 'FINALIZED',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id,
            'action' => 'FINALIZE_STOCK_OPNAME',
            'entity_type' => 'STOCK_OPNAME',
            'entity_id' => $opnameId,
        ]);

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/inventory/opnames/{$opnameId}/finalize")
            ->assertOk()
            ->assertJsonPath('data.status', 'FINALIZED');

        $this->assertSame(1, StockMovement::query()
            ->where('ingredient_id', $sugar->id)
            ->where('type', 'ADJUSTMENT')
            ->count());
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'FINALIZE_STOCK_OPNAME')
            ->where('entity_id', $opnameId)
            ->count());
    }

    public function test_positive_stock_opname_variance_invalidates_known_cost_basis_and_audits_it(): void
    {
        $manager = $this->createStaff('opname-positive-cost@example.com', [
            'inventory.view',
            'inventory.stock.manage',
        ]);
        $ingredient = $this->createIngredient('Gula Positive Cost', '5.000');
        $ingredient->update(['average_unit_cost' => '125.00']);

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $ingredient->id, 'counted_quantity' => '6.500'],
            ]))
            ->assertCreated();

        $opnameId = $created->json('data.id');

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/inventory/opnames/{$opnameId}/finalize")
            ->assertOk()
            ->assertJsonPath('data.status', 'FINALIZED');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '6.500',
            'average_unit_cost' => null,
        ]);

        $audit = AuditLog::query()
            ->where('action', 'FINALIZE_STOCK_OPNAME')
            ->where('entity_id', $opnameId)
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame(1, $audit->metadata['cost_basis_invalidated_count']);
        $this->assertSame($ingredient->id, $audit->metadata['cost_basis_invalidations'][0]['ingredient_id']);
        $this->assertSame('125.00', $audit->metadata['cost_basis_invalidations'][0]['cost_basis_before']);
        $this->assertNull($audit->metadata['cost_basis_invalidations'][0]['cost_basis_after']);
    }

    public function test_finalize_rejects_stale_system_snapshot_without_partial_adjustment(): void
    {
        $manager = $this->createStaff('opname-stale@example.com', [
            'inventory.view',
            'inventory.stock.manage',
        ]);
        $sugar = $this->createIngredient('Gula Stale', '5.000');
        $milk = $this->createIngredient('Susu Stale', '3.000');

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $sugar->id, 'counted_quantity' => '4.000'],
                ['ingredient_id' => $milk->id, 'counted_quantity' => '2.000'],
            ]))
            ->assertCreated();

        $opnameId = $created->json('data.id');
        // The second ingredient is stale: the first item's adjustment must
        // roll back when a later item fails snapshot validation.
        $milk->update(['current_stock' => '4.000']);

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/inventory/opnames/{$opnameId}/finalize")
            ->assertStatus(409);

        $this->assertDatabaseHas('stock_opnames', [
            'id' => $opnameId,
            'status' => 'DRAFT',
            'finalized_at' => null,
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $sugar->id,
            'current_stock' => '5.000',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $milk->id,
            'current_stock' => '4.000',
        ]);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_cancelled_opname_cannot_be_finalized_and_never_changes_stock(): void
    {
        $manager = $this->createStaff('opname-cancel@example.com', [
            'inventory.view',
            'inventory.stock.manage',
        ]);
        $ingredient = $this->createIngredient('Gula Cancel', '5.000');

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $ingredient->id, 'counted_quantity' => '2.000'],
            ]))
            ->assertCreated();

        $opnameId = $created->json('data.id');

        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/inventory/opnames/{$opnameId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/inventory/opnames/{$opnameId}/finalize")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '5.000',
        ]);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'CANCEL_STOCK_OPNAME',
            'entity_id' => $opnameId,
        ]);
    }

    public function test_idempotency_key_returns_original_draft_and_rejects_changed_payload(): void
    {
        $manager = $this->createStaff('opname-idempotency@example.com', [
            'inventory.stock.manage',
        ]);
        $ingredient = $this->createIngredient('Gula Idempotency', '5.000');
        $key = (string) Str::uuid();
        $payload = $this->payload([
            ['ingredient_id' => $ingredient->id, 'counted_quantity' => '4.000'],
        ], $key);

        $first = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $payload)
            ->assertCreated();

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $payload)
            ->assertCreated()
            ->assertJsonPath('data.id', $first->json('data.id'));

        $changed = $payload;
        $changed['items'][0]['counted_quantity'] = '3.000';

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $changed)
            ->assertStatus(409);

        $this->assertDatabaseCount('stock_opnames', 1);
        $this->assertDatabaseCount('stock_opname_items', 1);
    }

    public function test_idempotency_key_cannot_be_replayed_by_another_user(): void
    {
        $firstManager = $this->createStaff('opname-idempotency-owner@example.com', [
            'inventory.stock.manage',
        ]);
        $secondManager = $this->createStaff('opname-idempotency-other@example.com', [
            'inventory.stock.manage',
        ]);
        $ingredient = $this->createIngredient('Gula Idempotency Owner', '5.000');
        $key = (string) Str::uuid();
        $payload = $this->payload([
            ['ingredient_id' => $ingredient->id, 'counted_quantity' => '4.000'],
        ], $key);

        $first = $this->actingAs($firstManager, 'sanctum')
            ->postJson('/api/inventory/opnames', $payload)
            ->assertCreated();

        $this->actingAs($secondManager, 'sanctum')
            ->postJson('/api/inventory/opnames', $payload)
            ->assertStatus(409);

        $this->assertDatabaseCount('stock_opnames', 1);
        $this->assertDatabaseHas('stock_opnames', [
            'id' => $first->json('data.id'),
            'created_by' => $firstManager->id,
        ]);
    }

    public function test_inactive_ingredient_cannot_be_added_to_a_stock_opname(): void
    {
        $manager = $this->createStaff('opname-inactive@example.com', [
            'inventory.stock.manage',
        ]);
        $ingredient = $this->createIngredient('Gula Nonaktif', '5.000');
        $ingredient->update(['is_active' => false]);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $ingredient->id, 'counted_quantity' => '4.000'],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseCount('stock_opnames', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_duplicate_ingredients_and_invalid_precision_are_rejected(): void
    {
        $manager = $this->createStaff('opname-invalid@example.com', [
            'inventory.stock.manage',
        ]);
        $ingredient = $this->createIngredient('Gula Invalid', '5.000');

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $ingredient->id, 'counted_quantity' => '4.000'],
                ['ingredient_id' => $ingredient->id, 'counted_quantity' => '3.000'],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.1.ingredient_id');

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $ingredient->id, 'counted_quantity' => '3.0001'],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.counted_quantity');

        $this->assertDatabaseCount('stock_opnames', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_viewer_can_read_but_cannot_create_or_finalize_stock_opname(): void
    {
        $manager = $this->createStaff('opname-view-manager@example.com', [
            'inventory.view',
            'inventory.stock.manage',
        ]);
        $viewer = $this->createStaff('opname-viewer@example.com', [
            'inventory.view',
        ]);
        $ingredient = $this->createIngredient('Gula Viewer', '5.000');

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $ingredient->id, 'counted_quantity' => '4.000'],
            ]))
            ->assertCreated();
        $opnameId = $created->json('data.id');

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/inventory/opnames')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $opnameId);

        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/inventory/opnames/{$opnameId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'DRAFT');

        $this->actingAs($viewer, 'sanctum')
            ->postJson("/api/inventory/opnames/{$opnameId}/finalize")
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->patchJson("/api/inventory/opnames/{$opnameId}/cancel")
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $ingredient->id, 'counted_quantity' => '4.000'],
            ]))
            ->assertForbidden();

        $this->assertDatabaseHas('stock_opnames', [
            'id' => $opnameId,
            'status' => 'DRAFT',
        ]);
    }

    public function test_stock_manager_permission_includes_inventory_read_access(): void
    {
        $manager = $this->createStaff('opname-manage-implies-view@example.com', [
            'inventory.stock.manage',
        ]);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/inventory')
            ->assertOk();

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/inventory/opnames')
            ->assertOk();
    }

    public function test_controller_rechecks_manage_permission_without_permission_middleware(): void
    {
        $viewer = $this->createStaff('opname-bypass@example.com', [
            'inventory.view',
        ]);
        $ingredient = $this->createIngredient('Gula Bypass', '5.000');

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($viewer, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $ingredient->id, 'counted_quantity' => '2.000'],
            ]))
            ->assertForbidden();

        $this->assertDatabaseCount('stock_opnames', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_finalize_rejects_unit_changed_since_draft_without_adjustment(): void
    {
        $manager = $this->createStaff('opname-unit-change@example.com', [
            'inventory.view',
            'inventory.stock.manage',
        ]);
        $ingredient = $this->createIngredient('Gula Unit Change', '5.000');

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $ingredient->id, 'counted_quantity' => '4.000'],
            ]))
            ->assertCreated();

        $opnameId = $created->json('data.id');
        $ingredient->update(['unit' => 'kg']);

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/inventory/opnames/{$opnameId}/finalize")
            ->assertStatus(409);

        $this->assertDatabaseHas('stock_opnames', [
            'id' => $opnameId,
            'status' => 'DRAFT',
            'finalized_at' => null,
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'unit' => 'kg',
            'current_stock' => '5.000',
        ]);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_finalize_can_reconcile_an_ingredient_to_zero_stock(): void
    {
        $manager = $this->createStaff('opname-zero-stock@example.com', [
            'inventory.view',
            'inventory.stock.manage',
        ]);
        $ingredient = $this->createIngredient('Gula Zero Stock', '2.000');

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/opnames', $this->payload([
                ['ingredient_id' => $ingredient->id, 'counted_quantity' => '0.000'],
            ]))
            ->assertCreated();

        $opnameId = $created->json('data.id');

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/inventory/opnames/{$opnameId}/finalize")
            ->assertOk()
            ->assertJsonPath('data.status', 'FINALIZED')
            ->assertJsonPath('data.items.0.counted_quantity', '0.000');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '0.000',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingredient->id,
            'type' => 'ADJUSTMENT',
            'quantity' => '0.000',
            'stock_before' => '2.000',
            'stock_after' => '0.000',
        ]);
    }

}
