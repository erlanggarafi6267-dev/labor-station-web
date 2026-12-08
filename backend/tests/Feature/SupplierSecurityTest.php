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

class SupplierSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email, array $permissions = []): User
    {
        $role = Role::firstOrCreate(
            ['slug' => 'staff'],
            ['name' => 'Staff']
        );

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
            'name' => '  PT Kopi Nusantara  ',
            'contact_person' => '  Budi Santoso  ',
            'phone_e164' => ' +6281234567890 ',
            'email' => '  SALES@KOPINUSANTARA.ID ',
            'address' => '  Yogyakarta  ',
            'notes' => '  Supplier biji kopi arabika  ',
        ], $overrides);
    }

    public function test_manager_can_create_supplier_with_normalized_contact_data_and_audit_log(): void
    {
        $manager = $this->createUser('supplier-manager-create@example.com', [
            'supplier.view',
            'supplier.manage',
        ]);

        $response = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload())
            ->assertCreated()
            ->assertJsonPath('data.name', 'PT Kopi Nusantara')
            ->assertJsonPath('data.contact_person', 'Budi Santoso')
            ->assertJsonPath('data.phone_e164', '+6281234567890')
            ->assertJsonPath('data.email', 'sales@kopinusantara.id');

        $supplierId = $response->json('data.id');

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplierId,
            'name' => 'PT Kopi Nusantara',
            'email' => 'sales@kopinusantara.id',
            'created_by' => $manager->id,
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id,
            'action' => 'CREATE_SUPPLIER',
            'entity_type' => 'SUPPLIER',
            'entity_id' => $supplierId,
        ]);
    }

    public function test_supplier_email_and_phone_must_be_unique_and_valid(): void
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
                'phone_e164' => '+6281234567890',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'phone_e164']);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload([
                'name' => 'Supplier Nomor Invalid',
                'email' => 'valid@example.com',
                'phone_e164' => '081234567890',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone_e164');

        $this->assertDatabaseCount('suppliers', 1);
    }

    public function test_viewer_can_list_lookup_and_read_public_supplier_fields_but_not_private_notes(): void
    {
        $manager = $this->createUser('supplier-view-manager@example.com', [
            'supplier.manage',
        ]);
        $viewer = $this->createUser('supplier-viewer@example.com', [
            'supplier.view',
        ]);

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload())
            ->assertCreated();
        $supplierId = $created->json('data.id');

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/suppliers?search=kopi')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $supplierId)
            ->assertJsonMissingPath('data.data.0.address')
            ->assertJsonMissingPath('data.data.0.notes');

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/suppliers/lookup?search=kopi')
            ->assertOk()
            ->assertJsonPath('data.0.id', $supplierId)
            ->assertJsonMissingPath('data.0.email');

        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/suppliers/{$supplierId}")
            ->assertOk()
            ->assertJsonMissingPath('data.address')
            ->assertJsonMissingPath('data.notes');

        // A viewer must be rejected before uniqueness validation can reveal
        // whether another supplier already uses these contact details.
        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload([
                'name' => 'Should Not Be Created',
                'email' => 'sales@kopinusantara.id',
                'phone_e164' => '+6281234567890',
            ]))
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->putJson("/api/suppliers/{$supplierId}", [
                'email' => 'sales@kopinusantara.id',
            ])
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->patchJson("/api/suppliers/{$supplierId}/status", [
                'is_active' => 'invalid',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('suppliers', 1);
    }

    public function test_manager_can_update_supplier_and_change_active_status(): void
    {
        $manager = $this->createUser('supplier-manager-update@example.com', [
            'supplier.view',
            'supplier.manage',
        ]);

        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload())
            ->assertCreated();
        $supplierId = $created->json('data.id');

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/suppliers/{$supplierId}", [
                'name' => 'PT Kopi Nusantara Utama',
                'email' => 'admin@kopinusantara.id',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'PT Kopi Nusantara Utama')
            ->assertJsonPath('data.email', 'admin@kopinusantara.id');

        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/suppliers/{$supplierId}/status", [
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplierId,
            'name' => 'PT Kopi Nusantara Utama',
            'is_active' => false,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id,
            'action' => 'UPDATE_SUPPLIER',
            'entity_type' => 'SUPPLIER',
            'entity_id' => $supplierId,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id,
            'action' => 'DEACTIVATE_SUPPLIER',
            'entity_type' => 'SUPPLIER',
            'entity_id' => $supplierId,
        ]);
    }

    public function test_inactive_supplier_cannot_be_used_for_new_stock_receipt(): void
    {
        $manager = $this->createUser('supplier-inactive-manager@example.com', [
            'supplier.manage',
            'inventory.stock.manage',
            'inventory.view',
        ]);

        $supplier = Supplier::create([
            'name' => 'Supplier Nonaktif',
            'is_active' => false,
            'created_by' => $manager->id,
        ]);

        $ingredient = Ingredient::create([
            'name' => 'Biji Kopi Uji',
            'unit' => 'gram',
            'current_stock' => '5.000',
            'minimum_stock' => '1.000',
            'is_active' => true,
        ]);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/receipts', [
                'idempotency_key' => (string) Str::uuid(),
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'INV-INACTIVE-01',
                'received_at' => now()->toIso8601String(),
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '2.000',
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

    public function test_registered_supplier_is_linked_to_stock_receipt_and_snapshot_is_preserved(): void
    {
        $manager = $this->createUser('supplier-receipt-manager@example.com', [
            'supplier.manage',
            'inventory.stock.manage',
            'inventory.view',
        ]);

        $supplier = Supplier::create([
            'name' => 'Supplier Terdaftar',
            'email' => 'supplier@registered.example',
            'is_active' => true,
            'created_by' => $manager->id,
        ]);

        $ingredient = Ingredient::create([
            'name' => 'Susu UHT Uji',
            'unit' => 'ml',
            'current_stock' => '100.000',
            'minimum_stock' => '10.000',
            'is_active' => true,
        ]);

        $response = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/receipts', [
                'idempotency_key' => (string) Str::uuid(),
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => 'INV-REGISTERED-01',
                'received_at' => now()->toIso8601String(),
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '2.500',
                    'unit_cost' => '12000.00',
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.supplier_id', $supplier->id)
            ->assertJsonPath('data.supplier_name', 'Supplier Terdaftar');

        $receiptId = $response->json('data.id');

        $this->assertDatabaseHas('stock_receipts', [
            'id' => $receiptId,
            'supplier_id' => $supplier->id,
            'supplier_name' => 'Supplier Terdaftar',
        ]);

        $supplier->update(['name' => 'Supplier Berganti Nama']);

        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/inventory/receipts/{$receiptId}")
            ->assertOk()
            ->assertJsonPath('data.supplier_name', 'Supplier Terdaftar');

        $this->assertSame(1, StockReceipt::query()->where('supplier_id', $supplier->id)->count());
    }

    public function test_stock_receipt_rejects_mixed_registered_and_manual_supplier_identity(): void
    {
        $manager = $this->createUser('supplier-mixed-identity@example.com', [
            'supplier.manage',
            'inventory.stock.manage',
        ]);

        $supplier = Supplier::create([
            'name' => 'Supplier Terdaftar',
            'is_active' => true,
            'created_by' => $manager->id,
        ]);

        $ingredient = Ingredient::create([
            'name' => 'Gula Uji',
            'unit' => 'gram',
            'current_stock' => '1.000',
            'minimum_stock' => '0.100',
            'is_active' => true,
        ]);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/inventory/receipts', [
                'idempotency_key' => (string) Str::uuid(),
                'supplier_id' => $supplier->id,
                'supplier_name' => 'Nama yang dimanipulasi',
                'received_at' => now()->toIso8601String(),
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '1.000',
                    'unit_cost' => '1000.00',
                ]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('supplier_name');

        $this->assertDatabaseCount('stock_receipts', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '1.000',
        ]);
    }

    public function test_supplier_endpoints_require_authentication_and_explicit_permissions(): void
    {
        $this->getJson('/api/suppliers')->assertUnauthorized();
        $this->postJson('/api/suppliers', $this->supplierPayload())->assertUnauthorized();

        $staff = $this->createUser('supplier-no-permission@example.com');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/suppliers')
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload())
            ->assertForbidden();

        $this->assertDatabaseCount('suppliers', 0);
    }

    public function test_supplier_controller_rechecks_permissions_when_permission_middleware_is_bypassed(): void
    {
        $unauthorized = $this->createUser(
            'supplier-controller-denied@example.com'
        );

        $supplier = Supplier::create([
            'name' => 'Private Supplier',
            'is_active' => true,
            'created_by' => $unauthorized->id,
        ]);

        $middleware = \\App\\Http\\Middleware\\EnsureUserHasPermission::class;

        $this->withoutMiddleware($middleware)
            ->actingAs($unauthorized, 'sanctum')
            ->getJson('/api/suppliers')
            ->assertForbidden();

        $this->withoutMiddleware($middleware)
            ->actingAs($unauthorized, 'sanctum')
            ->getJson("/api/suppliers/{$supplier->id}")
            ->assertForbidden();

        $this->withoutMiddleware($middleware)
            ->actingAs($unauthorized, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload())
            ->assertForbidden();

        $this->assertDatabaseCount('suppliers', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }


}

