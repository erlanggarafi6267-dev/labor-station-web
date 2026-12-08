<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchaseOrderFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email, array $permissions = []): User
    {
        $role = Role::firstOrCreate(['slug' => 'staff'], ['name' => 'Staff']);
        $user = User::create([
            'name' => 'Purchasing Operator',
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

    private function createSupplier(User $creator, bool $active = true): Supplier
    {
        return Supplier::create([
            'name' => 'Supplier PO ' . Str::upper(Str::random(5)),
            'email' => Str::lower(Str::random(8)) . '@supplier.example',
            'is_active' => $active,
            'created_by' => $creator->id,
        ]);
    }

    private function createIngredient(bool $active = true): Ingredient
    {
        return Ingredient::create([
            'name' => 'Ingredient PO ' . Str::upper(Str::random(5)),
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '2.000',
            'is_active' => $active,
        ]);
    }

    private function orderPayload(Supplier $supplier, Ingredient $ingredient, array $overrides = []): array
    {
        return array_merge([
            'idempotency_key' => (string) Str::uuid(),
            'supplier_id' => $supplier->id,
            'ordered_at' => now()->toDateString(),
            'expected_at' => now()->addDays(3)->toDateString(),
            'notes' => 'Pembelian bahan baku',
            'items' => [[
                'ingredient_id' => $ingredient->id,
                'quantity' => '5.000',
                'unit_cost' => '12500.00',
            ]],
        ], $overrides);
    }

    public function test_manager_can_create_draft_purchase_order_with_snapshots_and_calculated_total(): void
    {
        $manager = $this->createUser('po-create@example.com', [
            'purchase_order.manage',
        ]);
        $supplier = $this->createSupplier($manager);
        $ingredient = $this->createIngredient();

        $response = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($supplier, $ingredient))
            ->assertCreated()
            ->assertJsonPath('data.status', 'DRAFT')
            ->assertJsonPath('data.supplier.id', $supplier->id)
            ->assertJsonPath('data.items.0.ingredient_name', $ingredient->name)
            ->assertJsonPath('data.items.0.ordered_quantity', '5.000')
            ->assertJsonPath('data.items.0.received_quantity', '0.000')
            ->assertJsonPath('data.subtotal', '62500.00');

        $orderId = $response->json('data.id');

        // Managers can read the order they manage, but this does not grant approval.
        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/purchase-orders/{$orderId}")
            ->assertOk();

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $orderId,
            'supplier_id' => $supplier->id,
            'created_by' => $manager->id,
            'status' => 'DRAFT',
            'subtotal' => '62500.00',
        ]);

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $orderId,
            'ingredient_id' => $ingredient->id,
            'ingredient_name_snapshot' => $ingredient->name,
            'ordered_quantity' => '5.000',
            'received_quantity' => '0.000',
            'unit_cost' => '12500.00',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id,
            'action' => 'CREATE_PURCHASE_ORDER',
            'entity_type' => 'PURCHASE_ORDER',
            'entity_id' => $orderId,
        ]);

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '10.000',
        ]);
    }

    public function test_idempotent_purchase_order_retry_does_not_create_duplicate_documents(): void
    {
        $manager = $this->createUser('po-idempotent@example.com', [
            'purchase_order.manage',
        ]);
        $supplier = $this->createSupplier($manager);
        $ingredient = $this->createIngredient();
        $payload = $this->orderPayload($supplier, $ingredient);

        $first = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $payload)
            ->assertCreated();

        $second = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $payload)
            ->assertCreated()
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertDatabaseCount('purchase_orders', 1);
        $this->assertDatabaseCount('purchase_order_items', 1);
    }

    public function test_idempotency_key_cannot_replay_another_operators_purchase_order(): void
    {
        $firstManager = $this->createUser('po-idempotency-first-actor@example.com', [
            'purchase_order.manage',
        ]);
        $secondManager = $this->createUser('po-idempotency-second-actor@example.com', [
            'purchase_order.manage',
        ]);
        $supplier = $this->createSupplier($firstManager);
        $ingredient = $this->createIngredient();
        $payload = $this->orderPayload($supplier, $ingredient);

        $this->actingAs($firstManager, 'sanctum')
            ->postJson('/api/purchase-orders', $payload)
            ->assertCreated();

        $this->actingAs($secondManager, 'sanctum')
            ->postJson('/api/purchase-orders', $payload)
            ->assertStatus(409);

        $this->assertDatabaseCount('purchase_orders', 1);
        $this->assertDatabaseHas('purchase_orders', [
            'created_by' => $firstManager->id,
            'idempotency_key' => $payload['idempotency_key'],
        ]);
    }

    public function test_idempotency_key_cannot_be_reused_for_different_purchase_order_payload(): void
    {
        $manager = $this->createUser('po-idempotency-conflict@example.com', [
            'purchase_order.manage',
        ]);
        $supplier = $this->createSupplier($manager);
        $ingredient = $this->createIngredient();
        $payload = $this->orderPayload($supplier, $ingredient);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $payload)
            ->assertCreated();

        $payload['items'][0]['quantity'] = '6.000';

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $payload)
            ->assertStatus(409);

        $this->assertDatabaseCount('purchase_orders', 1);
        $this->assertDatabaseCount('purchase_order_items', 1);
    }

    public function test_manager_can_update_only_draft_purchase_order(): void
    {
        $manager = $this->createUser('po-update@example.com', [
            'purchase_order.manage',
            'purchase_order.approve',
        ]);
        $supplier = $this->createSupplier($manager);
        $ingredient = $this->createIngredient();
        $order = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($supplier, $ingredient))
            ->assertCreated();

        $orderId = $order->json('data.id');

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/purchase-orders/{$orderId}", $this->orderPayload($supplier, $ingredient, [
                'idempotency_key' => null,
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '8.000',
                    'unit_cost' => '10000.00',
                ]],
            ]))
            ->assertOk()
            ->assertJsonPath('data.subtotal', '80000.00')
            ->assertJsonPath('data.items.0.ordered_quantity', '8.000');

        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/purchase-orders/{$orderId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'APPROVED');

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/purchase-orders/{$orderId}", $this->orderPayload($supplier, $ingredient, [
                'idempotency_key' => null,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $orderId,
            'status' => 'APPROVED',
            'subtotal' => '80000.00',
        ]);
    }

    public function test_approver_can_approve_order_and_manage_permission_does_not_imply_approval(): void
    {
        $manager = $this->createUser('po-approval-manager@example.com', [
            'purchase_order.manage',
        ]);
        $approver = $this->createUser('po-approver@example.com', [
            'purchase_order.approve',
        ]);
        $supplier = $this->createSupplier($manager);
        $ingredient = $this->createIngredient();

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($supplier, $ingredient))
            ->assertCreated();
        $orderId = $created->json('data.id');

        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/purchase-orders/{$orderId}/approve")
            ->assertForbidden();

        $this->actingAs($approver, 'sanctum')
            ->getJson("/api/purchase-orders/{$orderId}")
            ->assertOk();

        $this->actingAs($approver, 'sanctum')
            ->patchJson("/api/purchase-orders/{$orderId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'APPROVED')
            ->assertJsonPath('data.approved_by.id', $approver->id);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $approver->id,
            'action' => 'APPROVE_PURCHASE_ORDER',
            'entity_id' => $orderId,
        ]);
    }

    public function test_approver_cannot_approve_order_after_ingredient_becomes_inactive(): void
    {
        $manager = $this->createUser('po-inactive-approval-manager@example.com', [
            'purchase_order.manage',
        ]);
        $approver = $this->createUser('po-inactive-approval-approver@example.com', [
            'purchase_order.approve',
        ]);
        $supplier = $this->createSupplier($manager);
        $ingredient = $this->createIngredient();

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($supplier, $ingredient))
            ->assertCreated();
        $orderId = $created->json('data.id');

        $ingredient->update(['is_active' => false]);

        $this->actingAs($approver, 'sanctum')
            ->patchJson("/api/purchase-orders/{$orderId}/approve")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $orderId,
            'status' => 'DRAFT',
            'approved_by' => null,
            'approved_at' => null,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'APPROVE_PURCHASE_ORDER',
            'entity_id' => $orderId,
        ]);
    }

    public function test_inactive_supplier_and_ingredient_cannot_be_used_for_new_order(): void
    {
        $manager = $this->createUser('po-inactive-entities@example.com', [
            'purchase_order.manage',
        ]);
        $inactiveSupplier = $this->createSupplier($manager, false);
        $activeSupplier = $this->createSupplier($manager);
        $inactiveIngredient = $this->createIngredient(false);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($inactiveSupplier, $this->createIngredient()))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('supplier_id');

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($activeSupplier, $inactiveIngredient))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseCount('purchase_orders', 0);
        $this->assertDatabaseCount('purchase_order_items', 0);
    }

    public function test_invalid_quantity_and_money_precision_are_rejected_before_writes(): void
    {
        $manager = $this->createUser('po-validation@example.com', [
            'purchase_order.manage',
        ]);
        $supplier = $this->createSupplier($manager);
        $ingredient = $this->createIngredient();

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($supplier, $ingredient, [
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '1.0001',
                    'unit_cost' => '100.00',
                ]],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.quantity');

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($supplier, $ingredient, [
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '1.000',
                    'unit_cost' => '1000000000000.00',
                ]],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.unit_cost');

        $this->assertDatabaseCount('purchase_orders', 0);
    }

    public function test_guest_and_read_only_user_cannot_create_or_approve_purchase_orders(): void
    {
        $this->getJson('/api/purchase-orders')->assertUnauthorized();
        $this->postJson('/api/purchase-orders', [])->assertUnauthorized();

        $manager = $this->createUser('po-view-seed@example.com', [
            'purchase_order.manage',
        ]);
        $viewer = $this->createUser('po-viewer@example.com', [
            'purchase_order.view',
        ]);
        $supplier = $this->createSupplier($manager);
        $ingredient = $this->createIngredient();

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($supplier, $ingredient))
            ->assertCreated();
        $orderId = $created->json('data.id');

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/purchase-orders')
            ->assertOk()
            ->assertJsonMissingPath('data.data.0.subtotal');

        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/purchase-orders/{$orderId}")
            ->assertOk()
            ->assertJsonMissingPath('data.subtotal')
            ->assertJsonMissingPath('data.items.0.unit_cost')
            ->assertJsonMissingPath('data.items.0.line_total');

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($supplier, $ingredient))
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->patchJson("/api/purchase-orders/{$orderId}/approve")
            ->assertForbidden();

        $this->assertDatabaseCount('purchase_orders', 1);
    }

    public function test_manager_can_cancel_draft_or_approved_order_without_deleting_history(): void
    {
        $manager = $this->createUser('po-cancel@example.com', [
            'purchase_order.manage',
            'purchase_order.approve',
        ]);
        $supplier = $this->createSupplier($manager);
        $ingredient = $this->createIngredient();

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($supplier, $ingredient))
            ->assertCreated();
        $orderId = $created->json('data.id');

        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/purchase-orders/{$orderId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $orderId,
            'status' => 'CANCELLED',
            'cancelled_by' => $manager->id,
        ]);
        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $orderId,
            'ingredient_id' => $ingredient->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'CANCEL_PURCHASE_ORDER',
            'entity_id' => $orderId,
        ]);
    }

    public function test_cost_fields_are_hidden_when_cached_owner_role_is_stale_after_demotion(): void
    {
        $manager = $this->createUser('po-stale-owner-role@example.com', [
            'purchase_order.manage',
        ]);
        $supplier = $this->createSupplier($manager);
        $ingredient = $this->createIngredient();

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($supplier, $ingredient))
            ->assertCreated();
        $orderId = $created->json('data.id');

        $staffRole = Role::firstOrCreate(['slug' => 'staff'], ['name' => 'Staff']);
        $ownerRole = Role::firstOrCreate(['slug' => 'owner'], ['name' => 'Owner']);
        $manager->update(['role_id' => $staffRole->id]);
        $viewPermission = Permission::firstOrCreate(
            ['slug' => 'purchase_order.view'],
            ['name' => 'Purchase Order View']
        );
        $manager->permissions()->sync([$viewPermission->id]);
        $manager->setRelation('role', $ownerRole);

        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/purchase-orders/{$orderId}")
            ->assertOk()
            ->assertJsonMissingPath('data.subtotal')
            ->assertJsonMissingPath('data.items.0.unit_cost')
            ->assertJsonMissingPath('data.items.0.line_total');
    }


    public function test_purchase_order_controller_rechecks_permissions_when_permission_middleware_is_bypassed(): void
    {
        $manager = $this->createUser('po-controller-seed@example.com', [
            'purchase_order.manage',
        ]);
        $unauthorized = $this->createUser('po-controller-denied@example.com');
        $supplier = $this->createSupplier($manager);
        $ingredient = $this->createIngredient();

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($supplier, $ingredient))
            ->assertCreated();
        $orderId = $created->json('data.id');

        $middleware = \\App\\Http\\Middleware\\EnsureUserHasPermission::class;

        $this->withoutMiddleware($middleware)
            ->actingAs($unauthorized, 'sanctum')
            ->getJson('/api/purchase-orders')
            ->assertForbidden();

        $this->withoutMiddleware($middleware)
            ->actingAs($unauthorized, 'sanctum')
            ->getJson("/api/purchase-orders/{$orderId}")
            ->assertForbidden();

        $this->withoutMiddleware($middleware)
            ->actingAs($unauthorized, 'sanctum')
            ->postJson('/api/purchase-orders', $this->orderPayload($supplier, $ingredient))
            ->assertForbidden();

        $this->withoutMiddleware($middleware)
            ->actingAs($unauthorized, 'sanctum')
            ->patchJson("/api/purchase-orders/{$orderId}/approve")
            ->assertForbidden();

        $this->assertDatabaseCount('purchase_orders', 1);
        $this->assertDatabaseHas('purchase_orders', [
            'id' => $orderId,
            'status' => 'DRAFT',
            'approved_by' => null,
        ]);
    }


}

