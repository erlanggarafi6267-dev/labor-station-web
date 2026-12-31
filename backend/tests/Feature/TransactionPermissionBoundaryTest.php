<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransactionPermissionBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function staffWithPermissions(array $slugs, string $email): User
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $user = User::create([
            'name' => 'Transaction Boundary Staff',
            'email' => $email,
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);

        foreach ($slugs as $slug) {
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

    private function transaction(User $user): Transaction
    {
        return Transaction::create([
            'invoice_number' => 'LS-PERM-' . bin2hex(random_bytes(6)),
            'user_id' => $user->id,
            'customer_name' => 'Permission Boundary',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
            'subtotal' => 12000,
            'discount' => 0,
            'total' => 12000,
            'notes' => null,
        ]);
    }

    public function test_transaction_view_permission_is_read_only(): void
    {
        $user = $this->staffWithPermissions(
            ['transaction.view'],
            'transaction-reader@example.test'
        );
        $transaction = $this->transaction($user);

        $this->getJson('/api/transactions')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $transaction->id);

        $this->getJson("/api/transactions/{$transaction->id}")
            ->assertOk();

        $this->postJson('/api/transactions', [
            'sales_channel' => 'OFFLINE',
            'items' => [[
                'item_type' => 'MANUAL',
                'name' => 'Unauthorized item',
                'unit_price' => 1000,
                'quantity' => 1,
            ]],
        ])->assertForbidden();

        $this->postJson("/api/transactions/{$transaction->id}/payment", [
            'method' => 'CASH',
        ])->assertForbidden();

        $this->patchJson("/api/transactions/{$transaction->id}/status", [
            'order_status' => 'PREPARING',
        ])->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'UNPAID',
            'order_status' => 'NEW',
        ]);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_payment_permission_does_not_grant_order_status_or_transaction_creation(): void
    {
        $user = $this->staffWithPermissions(
            ['transaction.payment'],
            'transaction-cashier@example.test'
        );
        $transaction = $this->transaction($user);

        $this->postJson("/api/transactions/{$transaction->id}/payment", [
            'method' => 'CASH',
        ])->assertCreated()
            ->assertJsonPath('data.id', $transaction->id)
            ->assertJsonPath('data.payment_status', 'PAID')
            ->assertJsonMissingPath('data.items')
            ->assertJsonMissingPath('data.payment')
            ->assertJsonMissingPath('data.user');

        $this->patchJson("/api/transactions/{$transaction->id}/status", [
            'order_status' => 'PREPARING',
        ])->assertForbidden();

        $this->postJson('/api/transactions', [
            'sales_channel' => 'OFFLINE',
            'items' => [[
                'item_type' => 'MANUAL',
                'name' => 'Unauthorized item',
                'unit_price' => 1000,
                'quantity' => 1,
            ]],
        ])->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
            'order_status' => 'NEW',
        ]);
    }

    public function test_status_permission_does_not_grant_payment_or_transaction_creation(): void
    {
        $user = $this->staffWithPermissions(
            ['transaction.status.update'],
            'transaction-status-operator@example.test'
        );
        $transaction = $this->transaction($user);

        $this->patchJson("/api/transactions/{$transaction->id}/status", [
            'order_status' => 'PREPARING',
        ])->assertOk()
            ->assertJsonPath('data.id', $transaction->id)
            ->assertJsonPath('data.order_status', 'PREPARING')
            ->assertJsonMissingPath('data.items')
            ->assertJsonMissingPath('data.payment')
            ->assertJsonMissingPath('data.user');

        $this->postJson("/api/transactions/{$transaction->id}/payment", [
            'method' => 'CASH',
        ])->assertForbidden();

        $this->postJson('/api/transactions', [
            'sales_channel' => 'OFFLINE',
            'items' => [[
                'item_type' => 'MANUAL',
                'name' => 'Unauthorized item',
                'unit_price' => 1000,
                'quantity' => 1,
            ]],
        ])->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'UNPAID',
            'order_status' => 'PREPARING',
        ]);
        $this->assertDatabaseCount('payments', 0);
    }
}
