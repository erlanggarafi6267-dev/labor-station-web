<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\Refund;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OwnerDashboardSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createOwner(): User
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        return User::create([
            'name' => 'Test Owner',
            'email' => 'owner-dashboard@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    private function createTransaction(
        User $user,
        string $orderStatus,
        int $total,
        string $paymentStatus = 'UNPAID'
    ): Transaction {
        $transaction = Transaction::create([
            'invoice_number' => 'LS-DASH-' . uniqid(),
            'user_id' => $user->id,
            'customer_name' => 'Pelanggan Test',
            'sales_channel' => 'OFFLINE',
            'order_status' => $orderStatus,
            'payment_status' => $paymentStatus,
            'subtotal' => $total,
            'discount' => 0,
            'total' => $total,
        ]);

        if (in_array($paymentStatus, ['PAID', 'REFUNDED'], true)) {
            $transaction->payment()->create([
                'verified_by' => $user->id,
                'method' => 'CASH',
                'amount' => $total,
                'paid_at' => now(),
            ]);
        }

        return $transaction;
    }

    public function test_cancelled_orders_are_counted_in_order_statuses(): void
    {
        $owner = $this->createOwner();

        $this->createTransaction($owner, 'NEW', 15000, 'PAID');
        $this->createTransaction($owner, 'PREPARING', 20000);
        $this->createTransaction($owner, 'CANCELLED', 10000);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today');

        $response->assertOk();

        $response->assertJsonPath(
            'transactions.order_statuses.NEW',
            1
        );

        $response->assertJsonPath(
            'transactions.order_statuses.PREPARING',
            1
        );

        $response->assertJsonPath(
            'transactions.order_statuses.CANCELLED',
            1
        );
    }

    public function test_cancelled_orders_are_excluded_from_sales_and_total_transactions(): void
    {
        $owner = $this->createOwner();

        $this->createTransaction($owner, 'NEW', 15000, 'PAID');
        $this->createTransaction($owner, 'CANCELLED', 10000);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today');

        $response->assertOk();

        $response->assertJsonPath(
            'sales.offline',
            15000
        );

        $response->assertJsonPath(
            'sales.gross_total',
            15000
        );

        $response->assertJsonPath(
            'transactions.total',
            1
        );

        $response->assertJsonPath(
            'transactions.order_statuses.CANCELLED',
            1
        );
    }

    public function test_refunds_are_aggregated_by_refund_date_not_original_transaction_date(): void
    {
        $owner = $this->createOwner();

        $transaction = $this->createTransaction(
            $owner,
            'COMPLETED',
            50000,
            'REFUNDED'
        );

        $transaction->forceFill([
            'created_at' => now()->subDay(),
        ])->save();

        Refund::create([
            'transaction_id' => $transaction->id,
            'processed_by' => $owner->id,
            'amount' => 50000,
            'method' => 'CASH',
            'reason' => 'Refund diproses hari ini.',
            'refunded_at' => now(),
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today');

        $response->assertOk()
            ->assertJsonPath('refunds.total', 50000)
            ->assertJsonPath('sales.net_total', -50000);
    }


    public function test_unpaid_transactions_are_not_counted_as_sales_or_best_sellers(): void
    {
        $owner = $this->createOwner();

        $unpaid = $this->createTransaction($owner, 'COMPLETED', 25000);

        $unpaid->items()->create([
            'product_id' => null,
            'item_type' => 'MANUAL',
            'product_name_snapshot' => 'Item Belum Dibayar',
            'unit_price' => 25000,
            'quantity' => 1,
            'subtotal' => 25000,
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today');

        $response->assertOk()
            ->assertJsonPath('sales.offline', 0)
            ->assertJsonPath('sales.gross_total', 0)
            ->assertJsonPath('transactions.total', 1)
            ->assertJsonPath('transactions.unpaid', 1)
            ->assertJsonCount(0, 'best_sellers');
    }

    public function test_sales_require_a_payment_record_matching_the_transaction_total(): void
    {
        $owner = $this->createOwner();

        $transaction = $this->createTransaction(
            $owner,
            'COMPLETED',
            25000,
            'PAID'
        );

        $transaction->items()->create([
            'product_id' => null,
            'item_type' => 'MANUAL',
            'product_name_snapshot' => 'Catatan Pembayaran Tidak Valid',
            'unit_price' => 25000,
            'quantity' => 1,
            'subtotal' => 25000,
        ]);

        // Simulate inconsistent legacy data: PAID status with a partial payment.
        $transaction->payment()->update(['amount' => 24000]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today');

        $response->assertOk()
            ->assertJsonPath('sales.offline', 0)
            ->assertJsonPath('customer_payment_confirmations.offline', 0)
            ->assertJsonCount(0, 'best_sellers');
    }



    /**
     * Simulate a legacy/corrupt row so endpoint defenses remain testable even
     * when PostgreSQL normally blocks mismatched channel/payment pairs.
     */
    private function forcePaymentMethodForDefensiveValidation(
        int $transactionId,
        string $method
    ): void {
        $isPostgres = DB::connection()->getDriverName() === 'pgsql';

        if ($isPostgres) {
            DB::statement(
                'ALTER TABLE payments DISABLE TRIGGER payments_channel_method_consistency'
            );
        }

        try {
            DB::table('payments')
                ->where('transaction_id', $transactionId)
                ->update(['method' => $method]);
        } finally {
            if ($isPostgres) {
                DB::statement(
                    'ALTER TABLE payments ENABLE TRIGGER payments_channel_method_consistency'
                );
            }
        }
    }

    public function test_sales_reject_payment_methods_that_do_not_match_the_sales_channel(): void
    {
        $owner = $this->createOwner();

        $transaction = $this->createTransaction(
            $owner,
            'COMPLETED',
            18000,
            'PAID'
        );

        $transaction->items()->create([
            'product_id' => null,
            'item_type' => 'MANUAL',
            'product_name_snapshot' => 'Metode Pembayaran Salah Kanal',
            'unit_price' => 18000,
            'quantity' => 1,
            'subtotal' => 18000,
        ]);

        // A GrabFood payment method must never validate an OFFLINE sale.
        $this->forcePaymentMethodForDefensiveValidation(
            $transaction->id,
            'GRAB_PLATFORM'
        );

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today');

        $response->assertOk()
            ->assertJsonPath('sales.offline', 0)
            ->assertJsonPath('customer_payment_confirmations.offline', 0)
            ->assertJsonCount(0, 'best_sellers');
    }


    public function test_dashboard_controller_rechecks_owner_role_without_role_middleware(): void
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $staff = User::create([
            'name' => 'Test Staff',
            'email' => 'staff-dashboard-controller@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        $response = $this
            ->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/dashboard');

        $response->assertForbidden();
    }

    public function test_guest_cannot_access_owner_dashboard(): void
    {
        $response = $this->getJson('/api/owner/dashboard');

        $response->assertUnauthorized();
    }

    public function test_staff_cannot_access_owner_dashboard(): void
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $staff = User::create([
            'name' => 'Test Staff',
            'email' => 'staff-dashboard@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        $response = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/dashboard');

        $response->assertForbidden();
    }

    public function test_grabfood_payout_report_uses_payout_date_and_excludes_pending_payouts(): void
    {
        $owner = $this->createOwner();

        Transaction::create([
            'invoice_number' => 'LS-PAYOUT-SETTLED-BY-DATE',
            'user_id' => $owner->id,
            'customer_name' => 'Pelanggan GrabFood',
            'sales_channel' => 'GRABFOOD',
            'order_status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'subtotal' => 40000,
            'discount' => 0,
            'total' => 40000,
            'platform_deduction' => 5000,
            'net_payout' => 35000,
            'payout_status' => 'PAID_OUT',
            'payout_date' => now(),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        Transaction::create([
            'invoice_number' => 'LS-PAYOUT-STILL-PENDING',
            'user_id' => $owner->id,
            'customer_name' => 'Pelanggan GrabFood',
            'sales_channel' => 'GRABFOOD',
            'order_status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'subtotal' => 30000,
            'discount' => 0,
            'total' => 30000,
            'platform_deduction' => null,
            'net_payout' => null,
            'payout_status' => 'PENDING',
            'payout_date' => now(),
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today');

        $response->assertOk()
            ->assertJsonPath('grabfood_payout.total_transactions', 1)
            ->assertJsonPath('grabfood_payout.platform_deduction', 5000)
            ->assertJsonPath('grabfood_payout.net_payout_received', 35000);
    }

}