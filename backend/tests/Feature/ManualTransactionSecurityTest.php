<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualTransactionSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    private Permission $transactionCreatePermission;

    protected function setUp(): void
    {
        parent::setUp();

        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $staffRole = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $this->owner = User::factory()->create([
            'role_id' => $ownerRole->id,
        ]);

        $this->staff = User::factory()->create([
            'role_id' => $staffRole->id,
        ]);

        $this->transactionCreatePermission = Permission::create([
            'name' => 'Membuat Transaksi',
            'slug' => 'transaction.create',
        ]);

        $this->staff->permissions()->attach($this->transactionCreatePermission->id, [
            'granted_by' => $this->owner->id,
        ]);
    }

    private function manualCheckoutPayload(): array
    {
        return [
            'sales_channel' => 'OFFLINE',
            'items' => [[
                'item_type' => 'MANUAL',
                'name' => 'Item Manual',
                'unit_price' => 15000,
                'quantity' => 1,
            ]],
        ];
    }

    public function test_transaction_create_permission_alone_cannot_set_manual_item_price(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->withHeader(
                'Idempotency-Key',
                '123e4567-e89b-42d3-a456-426614174005'
            )
            ->postJson('/api/transactions', $this->manualCheckoutPayload())
            ->assertForbidden()
            ->assertJsonPath('required_permission', 'transaction.manual_item.create');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
        $this->assertDatabaseCount('checkout_idempotency_keys', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_staff_with_manual_item_permission_can_create_manual_checkout(): void
    {
        $manualPermission = Permission::create([
            'name' => 'Membuat Item Transaksi Manual',
            'slug' => 'transaction.manual_item.create',
        ]);

        $this->staff->permissions()->attach($manualPermission->id, [
            'granted_by' => $this->owner->id,
        ]);

        $this->actingAs($this->staff, 'sanctum')
            ->withHeader(
                'Idempotency-Key',
                '123e4567-e89b-42d3-a456-426614174006'
            )
            ->postJson('/api/transactions', $this->manualCheckoutPayload())
            ->assertCreated()
            ->assertJsonPath('data.total', 15000);

        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseHas('transaction_items', [
            'product_id' => null,
            'item_type' => 'MANUAL',
            'product_name_snapshot' => 'Item Manual',
            'unit_price' => 15000,
            'quantity' => 1,
            'subtotal' => 15000,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->staff->id,
            'action' => 'CREATE_TRANSACTION',
            'entity_type' => 'TRANSACTION',
        ]);
    }
}
