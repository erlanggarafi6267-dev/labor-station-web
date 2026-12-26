<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasPermission;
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

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/suppliers', $this->supplierPayload([
                'name' => 'Should Not Be Created',
                'email' => 'no-create@example.com',
                'phone_e164' => '+6281234567891',
            ]))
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

    public function test_supplier_mutations_deny_before_validation_and_lookup_when_route_middleware_is_bypassed(): void
    {
        $staff = $this->createUser('supplier-preflight-denied@example.com');
        $supplier = Supplier::create([
            'name' => 'Existing Supplier',
            'is_active' => true,
            'created_by' => $staff->id,
        ]);

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->postJson('/api/suppliers', [
                'name' => '',
                'email' => 'not-an-email',
            ])
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->putJson('/api/suppliers/999999', [
                'name' => '',
                'email' => 'not-an-email',
            ])
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->patchJson('/api/suppliers/999999/status', [
                'is_active' => 'not-a-boolean',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('suppliers', 1);
        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'name' => 'Existing Supplier',
            'is_active' => true,
        ]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_supplier_creation_rolls_back_when_audit_write_fails(): void
    {
        $manager = $this->createUser('supplier-audit-create-failure@example.com', [
            'supplier.manage',
        ]);

        AuditLog::creating(function (AuditLog $audit): void {
            if ($audit->action === 'CREATE_SUPPLIER') {
                throw new \RuntimeException('Simulated supplier audit failure.');
            }
        });

        $this->withoutExceptionHandling();

        try {
            $this->actingAs($manager, 'sanctum')
                ->postJson('/api/suppliers', $this->supplierPayload());

            $this->fail('Expected supplier audit failure to abort creation.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Simulated supplier audit failure.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('suppliers', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'CREATE_SUPPLIER',
            'user_id' => $manager->id,
        ]);
    }

    public function test_supplier_update_rolls_back_when_audit_write_fails(): void
    {
        $manager = $this->createUser('supplier-audit-update-failure@example.com', [
            'supplier.manage',
        ]);

        $supplier = Supplier::create([
            'name' => 'Supplier Before Update',
            'email' => 'before-update@example.test',
            'is_active' => true,
            'created_by' => $manager->id,
        ]);

        AuditLog::creating(function (AuditLog $audit): void {
            if ($audit->action === 'UPDATE_SUPPLIER') {
                throw new \RuntimeException('Simulated supplier update audit failure.');
            }
        });

        $this->withoutExceptionHandling();

        try {
            $this->actingAs($manager, 'sanctum')
                ->putJson("/api/suppliers/{$supplier->id}", [
                    'name' => 'Supplier After Update',
                    'email' => 'after-update@example.test',
                ]);

            $this->fail('Expected supplier audit failure to abort update.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Simulated supplier update audit failure.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'name' => 'Supplier Before Update',
            'email' => 'before-update@example.test',
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_SUPPLIER',
            'entity_id' => $supplier->id,
        ]);
    }

    public function test_supplier_deactivation_rolls_back_when_audit_write_fails(): void
    {
        $manager = $this->createUser('supplier-audit-status-failure@example.com', [
            'supplier.manage',
        ]);

        $supplier = Supplier::create([
            'name' => 'Supplier Active',
            'is_active' => true,
            'created_by' => $manager->id,
        ]);

        AuditLog::creating(function (AuditLog $audit): void {
            if ($audit->action === 'DEACTIVATE_SUPPLIER') {
                throw new \RuntimeException('Simulated supplier status audit failure.');
            }
        });

        $this->withoutExceptionHandling();

        try {
            $this->actingAs($manager, 'sanctum')
                ->patchJson("/api/suppliers/{$supplier->id}/status", [
                    'is_active' => false,
                ]);

            $this->fail('Expected supplier audit failure to abort status update.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Simulated supplier status audit failure.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'is_active' => true,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'DEACTIVATE_SUPPLIER',
            'entity_id' => $supplier->id,
        ]);
    }

}
