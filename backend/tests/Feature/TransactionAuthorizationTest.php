<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasPermission;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(
        string $email,
        array $permissions = []
    ): User {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $user = User::create([
            'name' => 'Transaction Test User',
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

    private function validManualOrder(): array
    {
        return [
            'sales_channel' => 'OFFLINE',
            'customer_name' => 'Pelanggan Test',
            'items' => [
                [
                    'item_type' => 'MANUAL',
                    'name' => 'Kopi Test',
                    'unit_price' => 18000,
                    'quantity' => 2,
                ],
            ],
        ];
    }

    public function test_controller_rechecks_create_permission_without_middleware(): void
    {
        $staff = $this->createUser(
            'transaction-no-permission@example.com'
        );

        $response = $this
            ->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', $this->validManualOrder());

        $response->assertForbidden();

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
    }

    public function test_staff_with_create_permission_can_create_manual_transaction(): void
    {
        $staff = $this->createUser(
            'transaction-with-permission@example.com',
            ['transaction.create']
        );

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', $this->validManualOrder());

        $response->assertCreated();

        $transactionId = $response->json('data.id');

        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'user_id' => $staff->id,
            'sales_channel' => 'OFFLINE',
            'payment_status' => 'UNPAID',
            'total' => 36000,
        ]);

        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transactionId,
            'product_id' => null,
            'item_type' => 'MANUAL',
            'product_name_snapshot' => 'Kopi Test',
            'unit_price' => 18000,
            'quantity' => 2,
            'subtotal' => 36000,
        ]);
    }
}
