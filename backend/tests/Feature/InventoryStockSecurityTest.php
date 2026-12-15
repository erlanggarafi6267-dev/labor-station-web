<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryStockSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private Ingredient $ingredient;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $this->staff = User::factory()->create(['role_id' => $role->id]);

        $permission = Permission::create([
            'name' => 'Manage Stock',
            'slug' => 'inventory.stock.manage',
        ]);
        $this->staff->permissions()->attach($permission->id);

        $this->ingredient = Ingredient::create([
            'name' => 'Coffee Beans',
            'unit' => 'gram',
            'current_stock' => '100.000',
            'minimum_stock' => '10.000',
            'is_active' => true,
        ]);
    }

    public function test_stock_movement_rejects_precision_beyond_database_scale(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->withHeader('Idempotency-Key', '123e4567-e89b-42d3-a456-426614174010')
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', [
                'type' => 'IN',
                'quantity' => '1.2345',
                'reason' => 'Precision boundary test',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertSame('100.000', $this->ingredient->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_stock_movement_rejects_result_that_exceeds_decimal_capacity(): void
    {
        $this->ingredient->update(['current_stock' => '99999999999.500']);

        $this->actingAs($this->staff, 'sanctum')
            ->withHeader('Idempotency-Key', '123e4567-e89b-42d3-a456-426614174011')
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', [
                'type' => 'IN',
                'quantity' => '0.500',
                'reason' => 'Overflow boundary test',
            ])
            ->assertUnprocessable();

        $this->assertSame('99999999999.500', $this->ingredient->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
    }
    public function test_ingredient_creation_audits_master_data_and_initial_stock_atomically(): void
    {
        $managePermission = Permission::firstOrCreate(
            ['slug' => 'inventory.manage'],
            ['name' => 'Manage Inventory']
        );
        $this->staff->permissions()->syncWithoutDetaching([$managePermission->id]);

        $this->actingAs($this->staff, 'sanctum')
            ->postJson('/api/inventory', [
                'name' => 'Milk',
                'unit' => 'ml',
                'current_stock' => '250.000',
                'minimum_stock' => '50.000',
            ])
            ->assertCreated();

        $ingredient = Ingredient::where('name', 'Milk')->firstOrFail();

        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingredient->id,
            'user_id' => $this->staff->id,
            'type' => 'IN',
            'quantity' => '250.000',
            'stock_before' => '0.000',
            'stock_after' => '250.000',
        ]);

        $audit = AuditLog::where('action', 'CREATE_INGREDIENT')
            ->where('entity_id', $ingredient->id)
            ->firstOrFail();

        $this->assertSame($this->staff->id, $audit->user_id);
        $this->assertSame('250.000', $audit->metadata['after']['current_stock']);
    }

    public function test_ingredient_update_and_deactivation_record_before_after_audit_snapshots(): void
    {
        $managePermission = Permission::firstOrCreate(
            ['slug' => 'inventory.manage'],
            ['name' => 'Manage Inventory']
        );
        $this->staff->permissions()->syncWithoutDetaching([$managePermission->id]);

        $this->actingAs($this->staff, 'sanctum')
            ->putJson('/api/inventory/' . $this->ingredient->id, [
                'name' => 'Arabica Beans',
                'unit' => 'gram',
                'minimum_stock' => '15.000',
                'is_active' => true,
            ])
            ->assertOk();

        $updateAudit = AuditLog::where('action', 'UPDATE_INGREDIENT')
            ->where('entity_id', $this->ingredient->id)
            ->firstOrFail();

        $this->assertSame('Coffee Beans', $updateAudit->metadata['before']['name']);
        $this->assertSame('Arabica Beans', $updateAudit->metadata['after']['name']);

        $this->actingAs($this->staff, 'sanctum')
            ->deleteJson('/api/inventory/' . $this->ingredient->id)
            ->assertOk();

        $this->assertFalse($this->ingredient->fresh()->is_active);

        $deactivationAudit = AuditLog::where('action', 'DEACTIVATE_INGREDIENT')
            ->where('entity_id', $this->ingredient->id)
            ->firstOrFail();

        $this->assertTrue($deactivationAudit->metadata['before']['is_active']);
        $this->assertFalse($deactivationAudit->metadata['after']['is_active']);
    }

    public function test_stock_movement_writes_central_audit_atomically(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->withHeader('Idempotency-Key', '123e4567-e89b-42d3-a456-426614174012')
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', [
                'type' => 'OUT',
                'quantity' => '2.500',
                'reason' => 'Waste recorded after stock count',
            ])
            ->assertCreated();
        $movement = StockMovement::query()->firstOrFail();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->staff->id,
            'action' => 'RECORD_STOCK_MOVEMENT',
            'entity_type' => 'STOCK_MOVEMENT',
            'entity_id' => $movement->id,
        ]);

        $audit = AuditLog::query()
            ->where('action', 'RECORD_STOCK_MOVEMENT')
            ->where('entity_id', $movement->id)
            ->firstOrFail();

        $this->assertSame('OUT', $audit->metadata['type']);
        $this->assertSame('100.000', $audit->metadata['stock_before']);
        $this->assertSame('97.500', $audit->metadata['stock_after']);
        $this->assertSame('Waste recorded after stock count', $audit->metadata['reason']);
    }

    public function test_stock_movement_requires_a_valid_idempotency_key(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', [
                'type' => 'IN',
                'quantity' => '1.000',
                'reason' => 'Missing request key',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');

        $this->assertSame('100.000', $this->ingredient->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('stock_movement_idempotency_keys', 0);
    }

    public function test_stock_movement_replays_without_applying_stock_twice(): void
    {
        $key = '123e4567-e89b-42d3-a456-426614174014';
        $payload = [
            'type' => 'IN',
            'quantity' => '2.500',
            'reason' => 'Purchase delivery reference 2026-014',
        ];

        $this->actingAs($this->staff, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', $payload)
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'false');

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', $payload)
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'true');

        $this->assertSame('102.500', $this->ingredient->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseCount('stock_movement_idempotency_keys', 1);
    }

    public function test_stock_movement_rejects_same_key_with_different_payload(): void
    {
        $key = '123e4567-e89b-42d3-a456-426614174015';
        $firstPayload = [
            'type' => 'IN',
            'quantity' => '1.000',
            'reason' => 'Initial delivery',
        ];

        $this->actingAs($this->staff, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', $firstPayload)
            ->assertCreated();

        $changedPayload = $firstPayload;
        $changedPayload['quantity'] = '3.000';

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', $changedPayload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_PAYLOAD_MISMATCH');

        $this->assertSame('101.000', $this->ingredient->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseCount('stock_movement_idempotency_keys', 1);
    }

    public function test_stock_movement_preserves_exact_thousandth_precision(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->withHeader('Idempotency-Key', '123e4567-e89b-42d3-a456-426614174013')
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', [
                'type' => 'IN',
                'quantity' => '0.001',
                'reason' => 'Exact decimal precision test',
            ])
            ->assertCreated();

        $this->assertSame('100.001', $this->ingredient->fresh()->current_stock);

        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $this->ingredient->id,
            'quantity' => '0.001',
            'stock_before' => '100.000',
            'stock_after' => '100.001',
        ]);
    }


    public function test_stock_idempotency_keys_are_isolated_between_users(): void
    {
        $secondUser = User::factory()->create([
            'role_id' => $this->staff->role_id,
        ]);
        $permission = Permission::where('slug', 'inventory.stock.manage')->firstOrFail();
        $secondUser->permissions()->attach($permission->id);

        $key = '123e4567-e89b-42d3-a456-426614174016';
        $payload = [
            'type' => 'IN',
            'quantity' => '2.000',
            'reason' => 'User-scoped idempotency test',
        ];

        $this->actingAs($this->staff, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', $payload)
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'false');

        $this->actingAs($secondUser, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', $payload)
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'false');

        $this->assertSame('104.000', $this->ingredient->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseCount('stock_movement_idempotency_keys', 2);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_stock_idempotency_key_is_bound_to_the_target_ingredient(): void
    {
        $secondIngredient = Ingredient::create([
            'name' => 'Milk',
            'unit' => 'ml',
            'current_stock' => '50.000',
            'minimum_stock' => '5.000',
            'is_active' => true,
        ]);

        $key = '123e4567-e89b-42d3-a456-426614174017';
        $payload = [
            'type' => 'IN',
            'quantity' => '1.000',
            'reason' => 'Ingredient-bound idempotency test',
        ];

        $this->actingAs($this->staff, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', $payload)
            ->assertCreated();

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/inventory/' . $secondIngredient->id . '/movements', $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_PAYLOAD_MISMATCH');

        $this->assertSame('101.000', $this->ingredient->fresh()->current_stock);
        $this->assertSame('50.000', $secondIngredient->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('stock_movement_idempotency_keys', 1);
        $this->assertDatabaseCount('audit_logs', 1);
    }


    public function test_stock_adjustment_can_correct_inventory_to_zero(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->withHeader('Idempotency-Key', '123e4567-e89b-42d3-a456-426614174018')
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', [
                'type' => 'ADJUSTMENT',
                'quantity' => '0.000',
                'reason' => 'Physical stock count confirms zero remaining.',
            ])
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'false');

        $this->assertSame('0.000', $this->ingredient->fresh()->current_stock);

        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $this->ingredient->id,
            'user_id' => $this->staff->id,
            'type' => 'ADJUSTMENT',
            'quantity' => '0.000',
            'stock_before' => '100.000',
            'stock_after' => '0.000',
        ]);

        $movement = StockMovement::query()->firstOrFail();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->staff->id,
            'action' => 'RECORD_STOCK_MOVEMENT',
            'entity_id' => $movement->id,
        ]);
    }


    public function test_master_inventory_permission_cannot_set_positive_opening_stock_without_stock_permission(): void
    {
        $stockPermission = Permission::where('slug', 'inventory.stock.manage')->firstOrFail();
        $this->staff->permissions()->detach($stockPermission->id);

        $managePermission = Permission::firstOrCreate(
            ['slug' => 'inventory.manage'],
            ['name' => 'Manage Inventory']
        );
        $this->staff->permissions()->attach($managePermission->id);

        $this->actingAs($this->staff, 'sanctum')
            ->postJson('/api/inventory', [
                'name' => 'Milk Opening Stock',
                'unit' => 'ml',
                'current_stock' => '250.000',
                'minimum_stock' => '50.000',
            ])
            ->assertForbidden()
            ->assertJsonPath('required_permission', 'inventory.stock.manage');

        $this->assertDatabaseCount('ingredients', 1);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_master_inventory_permission_can_create_ingredient_with_zero_opening_stock(): void
    {
        $stockPermission = Permission::where('slug', 'inventory.stock.manage')->firstOrFail();
        $this->staff->permissions()->detach($stockPermission->id);

        $managePermission = Permission::firstOrCreate(
            ['slug' => 'inventory.manage'],
            ['name' => 'Manage Inventory']
        );
        $this->staff->permissions()->attach($managePermission->id);

        $this->actingAs($this->staff, 'sanctum')
            ->postJson('/api/inventory', [
                'name' => 'Empty Milk',
                'unit' => 'ml',
                'current_stock' => '0.000',
                'minimum_stock' => '50.000',
            ])
            ->assertCreated()
            ->assertJsonPath('data.current_stock', '0.000');

        $this->assertDatabaseHas('ingredients', [
            'name' => 'Empty Milk',
            'current_stock' => '0.000',
        ]);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('audit_logs', 1);
    }


    public function test_stock_movement_responses_expose_only_allowlisted_fields(): void
    {
        $viewPermission = Permission::firstOrCreate(
            ['slug' => 'inventory.view'],
            ['name' => 'View Inventory']
        );
        $this->staff->permissions()->syncWithoutDetaching([$viewPermission->id]);

        $this->actingAs($this->staff, 'sanctum')
            ->withHeader('Idempotency-Key', '123e4567-e89b-42d3-a456-426614174019')
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', [
                'type' => 'IN',
                'quantity' => '1.000',
                'reason' => 'Response allowlist test',
            ])
            ->assertCreated()
            ->assertJsonPath('data.ingredient.id', $this->ingredient->id)
            ->assertJsonPath('data.user.id', $this->staff->id)
            ->assertJsonMissingPath('data.ingredient_id')
            ->assertJsonMissingPath('data.user_id');

        $this->getJson('/api/inventory/movements')
            ->assertOk()
            ->assertJsonPath('data.data.0.ingredient.name', 'Coffee Beans')
            ->assertJsonMissingPath('data.data.0.ingredient_id')
            ->assertJsonMissingPath('data.data.0.user_id');
    }


    public function test_ingredient_list_create_and_update_responses_use_an_explicit_allowlist(): void
    {
        $viewPermission = Permission::firstOrCreate(
            ['slug' => 'inventory.view'],
            ['name' => 'View Inventory']
        );
        $managePermission = Permission::firstOrCreate(
            ['slug' => 'inventory.manage'],
            ['name' => 'Manage Inventory']
        );
        $this->staff->permissions()->syncWithoutDetaching([
            $viewPermission->id,
            $managePermission->id,
        ]);

        $expectedKeys = [
            'id',
            'name',
            'unit',
            'current_stock',
            'minimum_stock',
            'is_active',
            'created_at',
            'updated_at',
        ];

        $listResponse = $this->actingAs($this->staff, 'sanctum')
            ->getJson('/api/inventory')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            $expectedKeys,
            array_keys($listResponse->json('data.data.0'))
        );

        $createResponse = $this->postJson('/api/inventory', [
            'name' => 'Oat Milk',
            'unit' => 'ml',
            'current_stock' => '0.000',
            'minimum_stock' => '25.000',
        ])->assertCreated();
        $this->assertEqualsCanonicalizing(
            $expectedKeys,
            array_keys($createResponse->json('data'))
        );

        $updateResponse = $this->putJson('/api/inventory/' . $this->ingredient->id, [
            'name' => 'Coffee Beans Premium',
            'unit' => 'gram',
            'minimum_stock' => '12.000',
            'is_active' => true,
        ])->assertOk();
        $this->assertEqualsCanonicalizing(
            $expectedKeys,
            array_keys($updateResponse->json('data'))
        );
    }

}
