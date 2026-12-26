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

    public function test_staff_grabfood_transaction_create_does_not_expose_payout_status(): void
    {
        $staff = $this->createUser(
            'transaction-create-payout-private@example.com',
            ['transaction.create']
        );

        $payload = $this->validManualOrder();
        $payload['sales_channel'] = 'GRABFOOD';

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', $payload)
            ->assertCreated()
            ->assertJsonMissingPath('data.platform_deduction')
            ->assertJsonMissingPath('data.net_payout')
            ->assertJsonMissingPath('data.payout_status')
            ->assertJsonMissingPath('data.payout_date')
            ->assertJsonMissingPath('data.payment.cash_received')
            ->assertJsonMissingPath('data.payment.change_amount')
            ->assertJsonMissingPath('data.payment.verified_by');
    }

    public function test_staff_transaction_list_and_detail_do_not_expose_owner_payout_fields(): void
    {
        $staff = $this->createUser(
            'transaction-payout-private@example.com',
            ['transaction.view']
        );

        $transaction = Transaction::create([
            'invoice_number' => 'LS-PAYOUT-PRIVATE-' . uniqid(),
            'user_id' => $staff->id,
            'sales_channel' => 'GRABFOOD',
            'order_status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'subtotal' => 50000,
            'discount' => 0,
            'total' => 50000,
            'platform_deduction' => 5000,
            'net_payout' => 45000,
            'payout_status' => 'PAID_OUT',
            'payout_date' => now(),
        ]);

        $transaction->payment()->create([
            'verified_by' => $staff->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => 50000,
            'cash_received' => null,
            'change_amount' => null,
            'reference_number' => null,
            'paid_at' => now(),
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/transactions')
            ->assertOk()
            ->assertJsonMissingPath('data.data.0.platform_deduction')
            ->assertJsonMissingPath('data.data.0.net_payout')
            ->assertJsonMissingPath('data.data.0.payout_status')
            ->assertJsonMissingPath('data.data.0.payout_date')
            ->assertJsonMissingPath('data.data.0.payment.cash_received')
            ->assertJsonMissingPath('data.data.0.payment.change_amount')
            ->assertJsonMissingPath('data.data.0.payment.verified_by');

        $this->actingAs($staff, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.platform_deduction')
            ->assertJsonMissingPath('data.net_payout')
            ->assertJsonMissingPath('data.payout_status')
            ->assertJsonMissingPath('data.payout_date')
            ->assertJsonMissingPath('data.payment.cash_received')
            ->assertJsonMissingPath('data.payment.change_amount')
            ->assertJsonMissingPath('data.payment.verified_by');
    }

    public function test_cashier_receives_change_for_the_payment_receipt_but_not_general_transaction_reads(): void
    {
        $staff = $this->createUser(
            'cashier-receipt-privacy@example.com',
            [
                'transaction.create',
                'transaction.payment',
                'transaction.view',
            ]
        );

        $createResponse = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', $this->validManualOrder())
            ->assertCreated();

        $transactionId = $createResponse->json('data.id');

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/transactions/{$transactionId}/payment", [
                'method' => 'CASH',
                'cash_received' => 40000,
            ])
            ->assertCreated()
            ->assertJsonPath('data.payment.cash_received', 40000)
            ->assertJsonPath('data.payment.change_amount', 4000)
            ->assertJsonMissingPath('data.payment.verified_by')
            ->assertJsonMissingPath('data.platform_deduction')
            ->assertJsonMissingPath('data.net_payout');

        // The receipt response is narrowly scoped to the actor who completed
        // the payment. General list/detail responses keep tender fields private.
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/transactions')
            ->assertOk()
            ->assertJsonMissingPath('data.data.0.payment.cash_received')
            ->assertJsonMissingPath('data.data.0.payment.change_amount')
            ->assertJsonMissingPath('data.data.0.payment.verified_by');

        $this->actingAs($staff, 'sanctum')
            ->getJson("/api/transactions/{$transactionId}")
            ->assertOk()
            ->assertJsonMissingPath('data.payment.cash_received')
            ->assertJsonMissingPath('data.payment.change_amount')
            ->assertJsonMissingPath('data.payment.verified_by');
    }

    public function test_owner_transaction_list_and_detail_retain_payout_fields(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);
        $owner = User::create([
            'name' => 'Payout Owner',
            'email' => 'transaction-payout-owner@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $ownerRole->id,
        ]);

        $transaction = Transaction::create([
            'invoice_number' => 'LS-PAYOUT-OWNER-' . uniqid(),
            'user_id' => $owner->id,
            'sales_channel' => 'GRABFOOD',
            'order_status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'subtotal' => 50000,
            'discount' => 0,
            'total' => 50000,
            'platform_deduction' => 5000,
            'net_payout' => 45000,
            'payout_status' => 'PAID_OUT',
            'payout_date' => now(),
        ]);

        $transaction->payment()->create([
            'verified_by' => $owner->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => 50000,
            'cash_received' => null,
            'change_amount' => null,
            'reference_number' => null,
            'paid_at' => now(),
        ]);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/transactions')
            ->assertOk()
            ->assertJsonPath('data.data.0.platform_deduction', 5000)
            ->assertJsonPath('data.data.0.net_payout', 45000)
            ->assertJsonPath('data.data.0.payout_status', 'PAID_OUT')
            ->assertJsonPath('data.data.0.payment.method', 'GRAB_PLATFORM')
            ->assertJsonPath('data.data.0.payment.cash_received', null)
            ->assertJsonPath('data.data.0.payment.change_amount', null)
            ->assertJsonPath('data.data.0.payment.verified_by', $owner->id);

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}")
            ->assertOk()
            ->assertJsonPath('data.platform_deduction', 5000)
            ->assertJsonPath('data.net_payout', 45000)
            ->assertJsonPath('data.payout_status', 'PAID_OUT')
            ->assertJsonPath('data.payment.method', 'GRAB_PLATFORM')
            ->assertJsonPath('data.payment.cash_received', null)
            ->assertJsonPath('data.payment.change_amount', null)
            ->assertJsonPath('data.payment.verified_by', $owner->id);
    }



    public function test_transaction_reads_are_forbidden_before_query_without_view_permission(): void
    {
        $staff = $this->createUser(
            'transaction-read-no-permission@example.com'
        );

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->getJson('/api/transactions')
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->getJson('/api/transactions/999999')
            ->assertForbidden();
    }

}
