<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasPermission;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderStatusSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createCashier(
        string $email,
        bool $hasPermission = true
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
                ['slug' => 'transaction.status.update'],
                ['name' => 'Transaction Status Update']
            );

            $user->permissions()->attach($permission->id);
        }

        return $user;
    }

    private function createTransaction(
        User $user,
        string $orderStatus = 'NEW',
        string $paymentStatus = 'UNPAID'
    ): Transaction {
        $transaction = Transaction::create([
            'invoice_number' => 'LS-STATUS-' . uniqid(),
            'user_id' => $user->id,
            'customer_name' => 'Pelanggan Test',
            'sales_channel' => 'OFFLINE',
            'order_status' => $orderStatus,
            'payment_status' => $paymentStatus,
            'subtotal' => 15000,
            'discount' => 0,
            'total' => 15000,
        ]);

        if ($paymentStatus === 'PAID') {
            $transaction->payment()->create([
                'verified_by' => $user->id,
                'method' => 'CASH',
                'amount' => 15000,
                'paid_at' => now(),
            ]);
        }

        return $transaction;
    }

    public function test_controller_denies_status_update_before_validation_without_permission(): void
    {
        $user = $this->createCashier(
            'status-validation-probe@example.com',
            false
        );
        $transaction = $this->createTransaction($user);

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'INVALID',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'NEW',
        ]);
    }

    public function test_new_order_can_move_to_preparing(): void
    {
        $user = $this->createCashier('status-preparing@example.com');
        $transaction = $this->createTransaction($user);

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'PREPARING',
            ]);

        $response->assertOk();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'PREPARING',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'UPDATE_TRANSACTION_STATUS',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_preparing_order_can_move_to_ready(): void
    {
        $user = $this->createCashier('status-ready@example.com');

        $transaction = $this->createTransaction(
            $user,
            orderStatus: 'PREPARING'
        );

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'READY',
            ]);

        $response->assertOk();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'READY',
        ]);
    }

    public function test_ready_unpaid_order_cannot_move_to_completed(): void
    {
        $user = $this->createCashier('status-completed-unpaid@example.com');

        $transaction = $this->createTransaction(
            $user,
            orderStatus: 'READY',
            paymentStatus: 'UNPAID'
        );

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'COMPLETED',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'READY',
            'payment_status' => 'UNPAID',
            'completed_at' => null,
        ]);
    }

    public function test_ready_paid_order_cannot_be_completed_through_generic_status_endpoint(): void
    {
        $user = $this->createCashier('status-completed-paid@example.com');

        $transaction = $this->createTransaction(
            $user,
            orderStatus: 'READY',
            paymentStatus: 'PAID'
        );

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'COMPLETED',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'READY',
            'payment_status' => 'PAID',
            'completed_at' => null,
        ]);
    }


    public function test_ready_paid_order_without_payment_record_cannot_be_completed(): void
    {
        $user = $this->createCashier('status-completed-missing-ledger@example.com');

        $transaction = $this->createTransaction(
            $user,
            orderStatus: 'READY',
            paymentStatus: 'PAID'
        );

        DB::table('payments')
            ->where('transaction_id', $transaction->id)
            ->delete();

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'COMPLETED',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'READY',
            'payment_status' => 'PAID',
            'completed_at' => null,
        ]);

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_TRANSACTION_STATUS',
            'entity_id' => $transaction->id,
        ]);
    }


    public function test_staff_status_update_does_not_expose_owner_payout_fields(): void
    {
        $user = $this->createCashier('status-payout-private@example.com');
        $transaction = $this->createTransaction($user);

        $transaction->update([
            'platform_deduction' => 2500,
            'net_payout' => 12500,
            'payout_status' => 'PENDING',
            'payout_date' => now(),
        ]);

        $transaction->payment()->create([
            'verified_by' => $user->id,
            'method' => 'QRIS',
            'amount' => 15000,
            'cash_received' => null,
            'change_amount' => null,
            'reference_number' => 'INTERNAL-REFERENCE',
            'paid_at' => now(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'PREPARING',
            ])
            ->assertOk()
            ->assertJsonMissingPath('data.platform_deduction')
            ->assertJsonMissingPath('data.net_payout')
            ->assertJsonMissingPath('data.payout_status')
            ->assertJsonMissingPath('data.payout_date')
            ->assertJsonMissingPath('data.payment.cash_received')
            ->assertJsonMissingPath('data.payment.change_amount')
            ->assertJsonMissingPath('data.payment.verified_by');
    }

    public function test_refunded_order_cannot_be_advanced_or_prepared(): void
    {
        $user = $this->createCashier('status-refunded-order@example.com');

        $refundPermission = Permission::firstOrCreate(
            ['slug' => 'transaction.refund'],
            ['name' => 'Transaction Refund']
        );
        $user->permissions()->attach($refundPermission->id);

        $transaction = $this->createTransaction(
            $user,
            orderStatus: 'NEW',
            paymentStatus: 'PAID'
        );

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Pelanggan membatalkan pesanan.',
            ])
            ->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'PREPARING',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'NEW',
            'payment_status' => 'REFUNDED',
        ]);

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_TRANSACTION_STATUS',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_existing_refund_ledger_blocks_status_change_even_if_payment_flag_is_inconsistent(): void
    {
        $user = $this->createCashier('status-refund-ledger@example.com');
        $transaction = $this->createTransaction(
            $user,
            orderStatus: 'NEW',
            paymentStatus: 'PAID'
        );

        // Simulate a legacy/inconsistent record: a refund exists while the
        // transaction payment flag still says PAID.
        $transaction->refund()->create([
            'processed_by' => $user->id,
            'amount' => 15000,
            'method' => 'CASH',
            'reason' => 'Legacy refund ledger integrity test.',
            'refunded_at' => now(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'PREPARING',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'NEW',
            'payment_status' => 'PAID',
        ]);
    }

    public function test_new_order_can_be_cancelled(): void
    {
        $user = $this->createCashier('status-cancel@example.com');
        $transaction = $this->createTransaction($user);

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'CANCELLED',
            ]);

        $response->assertOk();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'CANCELLED',
        ]);

        $this->assertNotNull(
            DB::table('transactions')
                ->where('id', $transaction->id)
                ->value('cancelled_at')
        );
    }

    public function test_paid_order_cannot_be_cancelled(): void
    {
        $user = $this->createCashier('status-paid@example.com');

        $transaction = $this->createTransaction(
            $user,
            orderStatus: 'NEW',
            paymentStatus: 'PAID'
        );

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'CANCELLED',
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'NEW',
            'payment_status' => 'PAID',
            'cancelled_at' => null,
        ]);
    }

    public function test_completed_order_cannot_change_to_another_status(): void
    {
        $user = $this->createCashier('status-final@example.com');

        $transaction = $this->createTransaction(
            $user,
            orderStatus: 'COMPLETED',
            paymentStatus: 'PAID'
        );

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'CANCELLED',
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'COMPLETED',
        ]);
    }

    public function test_cancelled_order_cannot_be_reactivated(): void
    {
        $user = $this->createCashier('status-reactivate@example.com');

        $transaction = $this->createTransaction(
            $user,
            orderStatus: 'CANCELLED'
        );

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'PREPARING',
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'CANCELLED',
        ]);
    }

    public function test_invalid_order_status_is_rejected(): void
    {
        $user = $this->createCashier('status-invalid@example.com');
        $transaction = $this->createTransaction($user);

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'HACKED',
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'NEW',
        ]);
    }

    public function test_staff_without_status_permission_cannot_update_order(): void
    {
        $user = $this->createCashier(
            'status-no-permission@example.com',
            false
        );

        $transaction = $this->createTransaction($user);

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'PREPARING',
            ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'NEW',
        ]);
    }

    public function test_controller_rechecks_status_permission_without_middleware(): void
    {
        $user = $this->createCashier(
            'status-controller-recheck@example.com',
            false
        );

        $transaction = $this->createTransaction($user);

        // Lewati middleware permission untuk menguji pemeriksaan controller.
        $this->withoutMiddleware(EnsureUserHasPermission::class);

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'PREPARING',
            ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'NEW',
        ]);
    }

    public function test_revoked_status_permission_blocks_subsequent_order_update(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Test Owner',
            'email' => 'status-revoke-owner@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $ownerRole->id,
        ]);

        $staff = $this->createCashier('status-revoked-staff@example.com');
        $transaction = $this->createTransaction($staff);

        $permission = Permission::firstOrCreate(
            ['slug' => 'transaction.status.update'],
            ['name' => 'Transaction Status Update']
        );

        $this->assertDatabaseHas('user_permissions', [
            'user_id' => $staff->id,
            'permission_id' => $permission->id,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/users/{$staff->id}/permissions", [
                'permissions' => [],
            ])
            ->assertOk();

        $this->assertDatabaseMissing('user_permissions', [
            'user_id' => $staff->id,
            'permission_id' => $permission->id,
        ]);

        $response = $this->actingAs($staff, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'PREPARING',
            ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'NEW',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'REVOKE_USER_PERMISSIONS',
            'entity_type' => 'USER',
            'entity_id' => $staff->id,
        ]);
    }

    public function test_guest_cannot_update_order_status(): void
    {
        $user = $this->createCashier('status-guest@example.com');
        $transaction = $this->createTransaction($user);

        $response = $this->patchJson(
            "/api/transactions/{$transaction->id}/status",
            [
                'order_status' => 'PREPARING',
            ]
        );

        $response->assertUnauthorized();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'NEW',
        ]);
    }
}