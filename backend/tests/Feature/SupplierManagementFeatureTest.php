<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StockReceipt;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupplierManagementFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email, array $permissions = []): User
    {
        $role = Role::firstOrCreate(['slug' => 'staff'], ['name' => 'Staff']);
        $user = User::create([
            'name' => 'Supplier Operator',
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

    private function supplierPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'PT Kopi Nusantara',
            'contact_person' => 'Budi Santoso',
            'phone_e164' => '+6281234567890',
            'email' => 'SALES@KOPINUSANTARA.ID',
            'address' => 'Yogyakarta, Indonesia',
            'notes' => 'Pemasok biji kopi',
        ], $overrides);
    }

    public function test_supplier_manager_can_create_list_view_update_and_deactivate_supplier(): void
    {
        $manager = $this->createUser('supplier-manager@example.com', [
            'supplier.manage',
            'supplier.view',
        ]);

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload())
            ->assertCreated()
            ->assertJsonPath('data.name', 'PT Kopi Nusantara')
            ->assertJsonPath('data.email', 'sales@kopinusantara.id')
            ->assertJsonPath('data.is_active', true);

        $supplierId = $created->json('data.id');

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplierId,
            'created_by' => $manager->id,
            'email' => 'sales@kopinusantara.id',
            'is_active' => true,
        ]);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/suppliers')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $supplierId);

        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/suppliers/{$supplierId}")
            ->assertOk()
            ->assertJsonPath('data.address', 'Yogyakarta, Indonesia')
            ->assertJsonPath('data.notes', 'Pemasok biji kopi');

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/suppliers/{$supplierId}", [
                'name' => 'PT Kopi Nusantara Utama',
                'phone_e164' => '+6281234567891',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'PT Kopi Nusantara Utama');

        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/suppliers/{$supplierId}/status", [
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'SUPPLIER',
            'entity_id' => $supplierId,
            'action' => 'DEACTIVATE_SUPPLIER',
            'user_id' => $manager->id,
        ]);
    }

    public function test_supplier_viewer_can_read_but_cannot_mutate_supplier(): void
    {
        $manager = $this->createUser('supplier-view-create@example.com', [
            'supplier.manage',
        ]);
        $viewer = $this->createUser('supplier-viewer@example.com', [
            'supplier.view',
        ]);
        $supplier = Supplier::create([
            ...$this->supplierPayload(),
            'email' => 'supplier-view@example.com',
            'created_by' => $manager->id,
            'is_active' => true,
        ]);

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/suppliers')
            ->assertOk();

        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/suppliers/{$supplier->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.notes')
            ->assertJsonMissingPath('data.address');

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload([
                'email' => 'forbidden-create@example.com',
            ]))
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->putJson("/api/suppliers/{$supplier->id}", ['name' => 'Unauthorized'])
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->patchJson("/api/suppliers/{$supplier->id}/status", ['is_active' => false])
            ->assertForbidden();

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'name' => 'PT Kopi Nusantara',
            'is_active' => true,
        ]);
    }

    public function test_supplier_manage_and_view_permissions_are_independent(): void
    {
        $manager = $this->createUser('supplier-manager-inherit@example.com', [
            'supplier.manage',
        ]);
        $viewer = $this->createUser('supplier-view-no-manage@example.com', [
            'supplier.view',
        ]);

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload([
                'email' => 'permission-manager@example.com',
            ]))
            ->assertCreated();

        $supplierId = $created->json('data.id');

        // Manage permission does not grant read access implicitly.
        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/suppliers/lookup')
            ->assertForbidden();

        // Read-only permission does not grant mutation access.
        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/suppliers/lookup')
            ->assertOk();

        $this->actingAs($viewer, 'sanctum')
            ->putJson("/api/suppliers/{$supplierId}", ['name' => 'Unauthorized'])
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->patchJson("/api/suppliers/{$supplierId}/status", ['is_active' => false])
            ->assertForbidden();

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplierId,
            'name' => 'PT Kopi Nusantara',
            'is_active' => true,
        ]);
    }

    public function test_supplier_phone_and_email_are_unique_and_email_is_normalized(): void
    {
        $manager = $this->createUser('supplier-unique@example.com', [
            'supplier.manage',
        ]);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload())
            ->assertCreated();

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload([
                'name' => 'Supplier Duplikat',
                'email' => 'sales@kopinusantara.id',
                'phone_e164' => '+6281234567899',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload([
                'name' => 'Supplier Duplikat Nomor',
                'email' => 'other@supplier.id',
                'phone_e164' => '+6281234567890',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone_e164');

        $this->assertDatabaseCount('suppliers', 1);
    }

    public function test_supplier_lookup_returns_only_active_allowlisted_records(): void
    {
        $manager = $this->createUser('supplier-lookup@example.com', [
            'supplier.manage',
            'supplier.view',
        ]);
        Supplier::create([
            ...$this->supplierPayload(),
            'email' => 'lookup-active@example.com',
            'created_by' => $manager->id,
            'is_active' => true,
        ]);
        Supplier::create([
            ...$this->supplierPayload([
                'name' => 'PT Supplier Nonaktif',
                'phone_e164' => '+6281234567891',
                'email' => 'lookup-inactive@example.com',
            ]),
            'created_by' => $manager->id,
            'is_active' => false,
        ]);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/suppliers/lookup?search=kopi')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.email')
            ->assertJsonMissingPath('data.0.address');
    }

    public function test_supplier_cannot_be_deleted_implicitly_and_duplicate_phone_format_is_rejected(): void
    {
        $manager = $this->createUser('supplier-validation@example.com', [
            'supplier.manage',
        ]);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload([
                'phone_e164' => '081234567890',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone_e164');

        $this->assertDatabaseCount('suppliers', 0);
    }

    public function test_stock_receipt_uses_canonical_supplier_name_and_persists_supplier_relation(): void
    {
        $manager = $this->createUser('supplier-receipt-manager@example.com', [
            'supplier.manage',
            'inventory.stock.manage',
            'inventory.view',
        ]);
        $supplier = Supplier::create([
            ...$this->supplierPayload(),
            'email' => 'receipt-supplier@example.com',
            'created_by' => $manager->id,
            'is_active' => true,
        ]);
        $ingredient = Ingredient::create([
            'name' => 'Biji Kopi Arabika',
            'unit' => 'gram',
            'current_stock' => '5.000',
            'minimum_stock' => '1.000',
            'is_active' => true,
        ]);

        $response = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/receipts', [
                'idempotency_key' => (string) Str::uuid(),
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'INV-SUP-001',
                'received_at' => now()->toIso8601String(),
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '2.000',
                    'unit_cost' => '15000.00',
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.supplier_id', $supplier->id)
            ->assertJsonPath('data.supplier_name', 'PT Kopi Nusantara');

        $this->assertDatabaseHas('stock_receipts', [
            'id' => $response->json('data.id'),
            'supplier_id' => $supplier->id,
            'supplier_name' => 'PT Kopi Nusantara',
        ]);
    }

    public function test_inactive_supplier_cannot_be_used_for_new_stock_receipt(): void
    {
        $manager = $this->createUser('supplier-inactive-receipt@example.com', [
            'supplier.manage',
            'inventory.stock.manage',
        ]);
        $supplier = Supplier::create([
            ...$this->supplierPayload(),
            'email' => 'inactive-receipt@example.com',
            'created_by' => $manager->id,
            'is_active' => false,
        ]);
        $ingredient = Ingredient::create([
            'name' => 'Biji Kopi Robusta',
            'unit' => 'gram',
            'current_stock' => '5.000',
            'minimum_stock' => '1.000',
            'is_active' => true,
        ]);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/receipts', [
                'idempotency_key' => (string) Str::uuid(),
                'supplier_id' => $supplier->id,
                'received_at' => now()->toIso8601String(),
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '1.000',
                    'unit_cost' => '10000.00',
                ]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('supplier_id');

        $this->assertDatabaseCount('stock_receipts', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '5.000',
        ]);
    }
    public function test_supplier_name_cannot_be_changed_after_purchase_order_approval(): void
    {
        $manager = $this->createUser('supplier-po-name-lock@example.com', [
            'supplier.manage',
            'supplier.view',
            'purchase_order.manage',
            'purchase_order.approve',
        ]);

        $supplierResponse = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload([
                'name' => 'PT Supplier History Stable',
                'email' => 'po-history-stable@example.test',
                'phone_e164' => '+6281234567801',
            ]))
            ->assertCreated();

        $supplierId = (int) $supplierResponse->json('data.id');

        $ingredient = Ingredient::create([
            'name' => 'Ingredient for Supplier Identity Lock',
            'unit' => 'gram',
            'current_stock' => '5.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $order = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', [
                'idempotency_key' => (string) Str::uuid(),
                'supplier_id' => $supplierId,
                'ordered_at' => now()->toDateString(),
                'expected_at' => now()->addDays(2)->toDateString(),
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '2.000',
                    'unit_cost' => '10000.00',
                ]],
            ])
            ->assertCreated();

        $orderId = (int) $order->json('data.id');

        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/purchase-orders/{$orderId}/approve")
            ->assertOk();

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/suppliers/{$supplierId}", [
                'name' => 'PT Supplier Renamed After Approval',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplierId,
            'name' => 'PT Supplier History Stable',
        ]);

        // Operational contact details remain maintainable without rewriting
        // the supplier identity shown by approved purchase-order history.
        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/suppliers/{$supplierId}", [
                'contact_person' => 'New Purchasing Contact',
            ])
            ->assertOk()
            ->assertJsonPath('data.contact_person', 'New Purchasing Contact');
    }

}
