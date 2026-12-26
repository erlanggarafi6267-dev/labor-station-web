<?php

namespace Tests\Feature;

use App\Models\CashierShift;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createCashier(
        string $email,
        bool $hasPermission = true,
        bool $openShift = true
    ): User {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $user = User::create([
            'name' => 'Test Cashier',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        if ($hasPermission) {
            $permission = Permission::firstOrCreate(
                ['slug' => 'transaction.payment'],
                ['name' => 'Transaction Payment']
            );

            $user->permissions()->attach($permission->id);
        }

        if ($openShift) {
            CashierShift::create([
                'user_id' => $user->id,
                'opened_by' => $user->id,
                'status' => 'OPEN',
                'opening_cash' => 100000,
                'opened_at' => now(),
            ]);
        }

        return $user;
    }

    private function createTransaction(
        User $user,
        string $channel = 'OFFLINE',
        string $orderStatus = 'NEW',
        string $paymentStatus = 'UNPAID',
        int $total = 15000
    ): Transaction {
        return Transaction::create([
            'invoice_number' => 'LS-TEST-' . uniqid(),
            'user_id' => $user->id,
            'customer_name' => 'Pelanggan Test',
            'sales_channel' => $channel,
            'order_status' => $orderStatus,
            'payment_status' => $paymentStatus,
            'subtotal' => $total,
            'discount' => 0,
            'total' => $total,
            'notes' => null,
            'payout_status' => $channel === 'GRABFOOD'
                ? 'PENDING'
                : null,
        ]);
    }

    public function test_cash_payment_records_correct_amount_and_change(): void
    {
        $user = $this->createCashier('cash-success@example.com');
        $transaction = $this->createTransaction($user);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'CASH',
                'cash_received' => 20000,
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.payment.method', 'CASH')
            ->assertJsonPath('data.payment.amount', 15000)
            ->assertJsonPath('data.payment.cash_received', 20000)
            ->assertJsonPath('data.payment.change_amount', 5000)
            ->assertJsonMissingPath('data.payment.verified_by')
            ->assertJsonMissingPath('data.platform_deduction')
            ->assertJsonMissingPath('data.net_payout')
            ->assertJsonMissingPath('data.payout_status')
            ->assertJsonMissingPath('data.payout_date');

        $this->assertDatabaseHas('payments', [
            'transaction_id' => $transaction->id,
            'cashier_shift_id' => CashierShift::where('user_id', $user->id)
                ->where('status', 'OPEN')
                ->value('id'),
            'verified_by' => $user->id,
            'method' => 'CASH',
            'amount' => 15000,
            'cash_received' => 20000,
            'change_amount' => 5000,
        ]);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'TRANSACTION_PAYMENT_RECORDED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_cash_payment_requires_an_open_shift(): void
    {
        $user = $this->createCashier(
            'cash-without-shift@example.com',
            true,
            false
        );
        $transaction = $this->createTransaction($user);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'CASH',
                'cash_received' => 20000,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('shift');

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'UNPAID',
        ]);
    }

    public function test_cash_payment_rejects_insufficient_cash(): void
    {
        $user = $this->createCashier('cash-insufficient@example.com');
        $transaction = $this->createTransaction($user);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'CASH',
                'cash_received' => 10000,
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('payments', 0);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'UNPAID',
        ]);
    }

    public function test_client_cannot_manipulate_payment_amount(): void
    {
        $user = $this->createCashier('payment-amount@example.com');
        $transaction = $this->createTransaction($user);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'QRIS',
                'amount' => 1,
                'cash_received' => 1,
                'change_amount' => 999999,
            ]);

        $response->assertCreated();

        $this->assertDatabaseHas('payments', [
            'transaction_id' => $transaction->id,
            'method' => 'QRIS',
            'amount' => 15000,
            'cash_received' => null,
            'change_amount' => null,
        ]);
    }

    public function test_transaction_cannot_be_paid_twice(): void
    {
        $user = $this->createCashier('double-payment@example.com');
        $transaction = $this->createTransaction($user);

        $firstResponse = $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'CASH',
                'cash_received' => 20000,
            ]);

        $firstResponse->assertCreated();

        $secondResponse = $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'CASH',
                'cash_received' => 20000,
            ]);

        $secondResponse->assertUnprocessable();

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_cancelled_transaction_cannot_be_paid(): void
    {
        $user = $this->createCashier('cancelled-payment@example.com');

        $transaction = $this->createTransaction(
            $user,
            orderStatus: 'CANCELLED'
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'CASH',
                'cash_received' => 20000,
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_grabfood_transaction_rejects_offline_payment_method(): void
    {
        $user = $this->createCashier('grab-method@example.com');

        $transaction = $this->createTransaction(
            $user,
            channel: 'GRABFOOD'
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'CASH',
                'cash_received' => 20000,
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_offline_transaction_rejects_grab_platform_payment(): void
    {
        $user = $this->createCashier('offline-grab@example.com');
        $transaction = $this->createTransaction($user);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'GRAB_PLATFORM',
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_staff_without_payment_permission_is_forbidden(): void
    {
        $user = $this->createCashier(
            'no-payment-permission@example.com',
            false
        );

        $transaction = $this->createTransaction($user);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'CASH',
                'cash_received' => 20000,
            ]);

        $response->assertForbidden();

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_revoked_payment_permission_blocks_subsequent_payment(): void
    {
        $ownerRole = Role::create(['name' => 'Owner', 'slug' => 'owner']);
        $owner = User::create([
            'name' => 'Test Owner',
            'email' => 'payment-revoke-owner@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $ownerRole->id,
        ]);

        $cashier = $this->createCashier('payment-revoked-cashier@example.com');
        $transaction = $this->createTransaction($cashier);
        $permission = Permission::where('slug', 'transaction.payment')->firstOrFail();

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/users/{$cashier->id}/permissions", [
                'permissions' => [],
            ])
            ->assertOk();

        $this->assertDatabaseMissing('user_permissions', [
            'user_id' => $cashier->id,
            'permission_id' => $permission->id,
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'CASH',
                'cash_received' => 20000,
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'UNPAID',
        ]);
    }

    public function test_staff_grabfood_payment_does_not_expose_owner_payout_fields(): void
    {
        $user = $this->createCashier('grab-payout-fields-private@example.com');
        $transaction = $this->createTransaction(
            $user,
            channel: 'GRABFOOD'
        );

        $transaction->update([
            'platform_deduction' => 2500,
            'net_payout' => 12500,
            'payout_status' => 'PENDING',
            'payout_date' => now(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'GRAB_PLATFORM',
            ])
            ->assertCreated()
            ->assertJsonMissingPath('data.platform_deduction')
            ->assertJsonMissingPath('data.net_payout')
            ->assertJsonMissingPath('data.payout_status')
            ->assertJsonMissingPath('data.payout_date')
            ->assertJsonMissingPath('data.payment.cash_received')
            ->assertJsonMissingPath('data.payment.change_amount')
            ->assertJsonMissingPath('data.payment.verified_by');
    }

    public function test_guest_cannot_record_payment(): void
    {
        $user = $this->createCashier('guest-payment@example.com');
        $transaction = $this->createTransaction($user);

        $response = $this->postJson(
            "/api/transactions/{$transaction->id}/payment",
            [
                'method' => 'CASH',
                'cash_received' => 20000,
            ]
        );

        $response->assertUnauthorized();

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_zero_total_transaction_cannot_be_paid(): void
    {
        $user = $this->createCashier('zero-total@example.com');

        $transaction = $this->createTransaction(
            $user,
            total: 0
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'QRIS',
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_cash_payment_rejects_amount_above_postgresql_bigint_limit(): void
    {
        $user = $this->createCashier('cash-overflow@example.com');
        $transaction = $this->createTransaction($user);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'CASH',
                'cash_received' => '9223372036854775808',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cash_received');

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'UNPAID',
        ]);
    }



    public function test_cash_payment_requires_cash_received_amount(): void
    {
        $user = $this->createCashier('cash-missing-received@example.com');
        $transaction = $this->createTransaction($user);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/payment", [
                'method' => 'CASH',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cash_received');

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'UNPAID',
        ]);
    }


}