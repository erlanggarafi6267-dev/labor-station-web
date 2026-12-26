<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerManagementSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(string $email, array $permissions = []): User
    {
        $role = Role::firstOrCreate(
            ['slug' => 'staff'],
            ['name' => 'Staff']
        );

        $user = User::create([
            'name' => 'Staff Test',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        foreach ($permissions as $slug) {
            $permission = Permission::firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug]
            );
            $user->permissions()->attach($permission->id);
        }

        return $user;
    }

    private function createCustomer(User $creator, array $overrides = []): Customer
    {
        return Customer::create(array_merge([
            'name' => 'Ayu Pratama',
            'phone_e164' => '+6281234567890',
            'email' => 'ayu@example.com',
            'notes' => 'Pelanggan reguler',
            'is_active' => true,
            'created_by' => $creator->id,
        ], $overrides));
    }

    private function createManualTransactionPayload(array $overrides = []): array
    {
        return array_merge([
            'sales_channel' => 'OFFLINE',
            'items' => [
                [
                    'item_type' => 'MANUAL',
                    'name' => 'Kopi Susu',
                    'unit_price' => 12000,
                    'quantity' => 1,
                ],
            ],
        ], $overrides);
    }

    public function test_customer_can_be_created_with_normalized_contact_details(): void
    {
        $staff = $this->createStaff('customer-create@example.com', [
            'customer.manage',
        ]);

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/customers', [
                'name' => '  Ayu Pratama  ',
                'phone_e164' => ' +6281234567890 ',
                'email' => ' AYU@Example.COM ',
                'notes' => 'Pelanggan reguler',
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Ayu Pratama')
            ->assertJsonPath('data.phone_e164', '+6281234567890')
            ->assertJsonPath('data.email', 'ayu@example.com')
            ->assertJsonPath('data.is_active', true);

        $customerId = $response->json('data.id');

        $this->assertDatabaseHas('customers', [
            'id' => $customerId,
            'name' => 'Ayu Pratama',
            'phone_e164' => '+6281234567890',
            'email' => 'ayu@example.com',
            'created_by' => $staff->id,
            'is_active' => true,
        ]);

        $log = AuditLog::query()
            ->where('action', 'CREATE_CUSTOMER')
            ->where('entity_id', $customerId)
            ->firstOrFail();

        $metadata = json_encode($log->metadata, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('+6281234567890', $metadata);
        $this->assertStringNotContainsString('ayu@example.com', $metadata);
    }

    public function test_customer_phone_must_be_e164_and_contact_values_must_be_unique(): void
    {
        $staff = $this->createStaff('customer-validation@example.com', [
            'customer.manage',
        ]);
        $this->createCustomer($staff);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/customers', [
                'name' => 'Invalid Phone',
                'phone_e164' => '081234567890',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone_e164');

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/customers', [
                'name' => 'Duplicate Phone',
                'phone_e164' => '+6281234567890',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone_e164');

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/customers', [
                'name' => 'Duplicate Email',
                'email' => 'AYU@EXAMPLE.COM',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('customers', 1);
    }

    public function test_customer_partial_update_preserves_omitted_fields(): void
    {
        $staff = $this->createStaff('customer-update@example.com', [
            'customer.manage',
        ]);
        $customer = $this->createCustomer($staff);

        $this->actingAs($staff, 'sanctum')
            ->putJson("/api/customers/{$customer->id}", [
                'notes' => 'Catatan diperbarui',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Ayu Pratama')
            ->assertJsonPath('data.notes', 'Catatan diperbarui');

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'name' => 'Ayu Pratama',
            'phone_e164' => '+6281234567890',
            'email' => 'ayu@example.com',
            'notes' => 'Catatan diperbarui',
        ]);
    }

    public function test_customer_can_be_deactivated_and_reactivated_without_deleting_history(): void
    {
        $staff = $this->createStaff('customer-status@example.com', [
            'customer.manage',
        ]);
        $customer = $this->createCustomer($staff);

        $this->actingAs($staff, 'sanctum')
            ->patchJson("/api/customers/{$customer->id}/status", [
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'is_active' => false,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->patchJson("/api/customers/{$customer->id}/status", [
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'CUSTOMER',
            'entity_id' => $customer->id,
            'action' => 'DEACTIVATE_CUSTOMER',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'CUSTOMER',
            'entity_id' => $customer->id,
            'action' => 'ACTIVATE_CUSTOMER',
        ]);
    }

    public function test_customer_manager_can_view_directory_but_viewer_cannot_manage(): void
    {
        $manager = $this->createStaff('customer-manager@example.com', [
            'customer.manage',
        ]);
        $viewer = $this->createStaff('customer-viewer@example.com', [
            'customer.view',
        ]);
        $this->createCustomer($manager);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/customers')
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/customers')
            ->assertOk();

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/customers', [
                'name' => 'Viewer Cannot Create',
            ])
            ->assertForbidden();

        $this->assertTrue($manager->hasPermission('customer.view'));
        $this->assertFalse($viewer->hasPermission('customer.manage'));
        $this->assertDatabaseCount('customers', 1);
    }

    public function test_pos_customer_lookup_returns_only_minimal_name_data(): void
    {
        $staff = $this->createStaff('customer-lookup@example.com', [
            'customer.view',
        ]);
        $customer = $this->createCustomer($staff);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/customers/lookup')
            ->assertOk()
            ->assertJsonPath('data.0.id', $customer->id)
            ->assertJsonPath('data.0.name', 'Ayu Pratama')
            ->assertJsonMissingPath('data.0.phone_e164')
            ->assertJsonMissingPath('data.0.email')
            ->assertJsonMissingPath('data.0.notes');
    }

    public function test_customer_endpoints_reject_guests_and_users_without_customer_permissions(): void
    {
        $this->getJson('/api/customers')->assertUnauthorized();
        $this->postJson('/api/customers', ['name' => 'Guest'])->assertUnauthorized();

        $staff = $this->createStaff('customer-no-permission@example.com');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/customers')
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/customers', ['name' => 'No Permission'])
            ->assertForbidden();

        $this->assertDatabaseCount('customers', 0);
    }

    public function test_transaction_uses_database_customer_name_and_never_exposes_contact_details(): void
    {
        $staff = $this->createStaff('customer-pos@example.com', [
            'transaction.create',
            'customer.view',
        ]);
        $customer = $this->createCustomer($staff);

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', $this->createManualTransactionPayload([
                'customer_id' => $customer->id,
                'customer_name' => 'Injected Customer Name',
            ]))
            ->assertCreated()
            ->assertJsonPath('data.customer_id', $customer->id)
            ->assertJsonPath('data.customer_name', 'Ayu Pratama')
            ->assertJsonPath('data.customer.name', 'Ayu Pratama')
            ->assertJsonMissingPath('data.customer.phone_e164')
            ->assertJsonMissingPath('data.customer.email');

        $transactionId = $response->json('data.id');

        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'customer_id' => $customer->id,
            'customer_name' => 'Ayu Pratama',
        ]);
    }

    public function test_inactive_customer_cannot_be_attached_to_a_new_transaction(): void
    {
        $staff = $this->createStaff('customer-inactive-pos@example.com', [
            'transaction.create',
            'customer.view',
        ]);
        $customer = $this->createCustomer($staff, ['is_active' => false]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', $this->createManualTransactionPayload([
                'customer_id' => $customer->id,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('customer_id');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_transaction_create_permission_alone_cannot_enumerate_customer_ids(): void
    {
        $staffWithAccess = $this->createStaff('customer-data-owner@example.com', [
            'customer.manage',
        ]);
        $customer = $this->createCustomer($staffWithAccess);

        $cashier = $this->createStaff('cashier-no-customer-view@example.com', [
            'transaction.create',
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->createManualTransactionPayload([
                'customer_id' => $customer->id,
            ]))
            ->assertForbidden();

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_transaction_can_still_use_manual_customer_name_without_customer_record(): void
    {
        $cashier = $this->createStaff('manual-customer-name@example.com', [
            'transaction.create',
        ]);

        $response = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->createManualTransactionPayload([
                'customer_name' => 'Pelanggan Umum',
            ]))
            ->assertCreated()
            ->assertJsonPath('data.customer_id', null)
            ->assertJsonPath('data.customer_name', 'Pelanggan Umum');

        $this->assertDatabaseHas('transactions', [
            'id' => $response->json('data.id'),
            'customer_id' => null,
            'customer_name' => 'Pelanggan Umum',
        ]);
    }
}
