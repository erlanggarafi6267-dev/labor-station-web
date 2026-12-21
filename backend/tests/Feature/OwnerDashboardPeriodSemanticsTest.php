<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OwnerDashboardPeriodSemanticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function authenticateOwner(): User
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Dashboard Period Owner',
            'email' => 'dashboard-period-owner@example.test',
            'password' => 'Strong-Dashboard-Password-2026!',
            'role_id' => $role->id,
        ]);

        Sanctum::actingAs($owner);

        return $owner;
    }

    private function createTransaction(
        User $owner,
        string $invoice,
        string $channel,
        string $createdAt,
        int $amount,
        string $orderStatus = 'COMPLETED'
    ): Transaction {
        $transaction = Transaction::create([
            'invoice_number' => $invoice,
            'user_id' => $owner->id,
            'customer_name' => 'Period Test',
            'sales_channel' => $channel,
            'order_status' => $orderStatus,
            'payment_status' => 'PAID',
            'subtotal' => $amount,
            'discount' => 0,
            'total' => $amount,
        ]);

        // created_at is Eloquent-managed and is not mass assignable.
        DB::table('transactions')
            ->where('id', $transaction->id)
            ->update([
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

        return $transaction->fresh();
    }

    public function test_payment_confirmations_are_grouped_by_paid_at_not_order_creation_time(): void
    {
        $owner = $this->authenticateOwner();

        $offlineOrder = $this->createTransaction(
            $owner,
            'LS-PERIOD-OFFLINE-001',
            'OFFLINE',
            '2026-12-21 10:00:00',
            20000
        );

        $offlineOrder->payment()->create([
            'verified_by' => $owner->id,
            'method' => 'CASH',
            'amount' => 20000,
            'paid_at' => '2026-12-22 09:00:00',
        ]);

        $grabFoodOrder = $this->createTransaction(
            $owner,
            'LS-PERIOD-GRAB-001',
            'GRABFOOD',
            '2026-12-21 11:00:00',
            30000
        );

        $grabFoodOrder->payment()->create([
            'verified_by' => $owner->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => 30000,
            'paid_at' => '2026-12-22 10:00:00',
        ]);

        $previousPaymentOrder = $this->createTransaction(
            $owner,
            'LS-PERIOD-PAST-001',
            'OFFLINE',
            '2026-12-20 10:00:00',
            15000
        );

        $previousPaymentOrder->payment()->create([
            'verified_by' => $owner->id,
            'method' => 'CASH',
            'amount' => 15000,
            'paid_at' => '2026-12-21 18:00:00',
        ]);

        $this->getJson('/api/owner/dashboard?period=today')
            ->assertOk()
            // All three orders were created before today, so they do not
            // belong to today's sales volume.
            ->assertJsonPath('sales.offline', 0)
            ->assertJsonPath('sales.grabfood', 0)
            ->assertJsonPath('transactions.total', 0)
            // Two payments were actually confirmed today, including those
            // for orders created on the previous day.
            ->assertJsonPath('customer_payment_confirmations.offline', 20000)
            ->assertJsonPath('customer_payment_confirmations.grabfood_platform', 30000)
            ->assertJsonPath('customer_payment_confirmations.total', 50000);
    }

    public function test_payouts_and_expenses_are_grouped_by_their_business_dates(): void
    {
        $owner = $this->authenticateOwner();

        $paidOutToday = $this->createTransaction(
            $owner,
            'LS-PERIOD-PAYOUT-TODAY',
            'GRABFOOD',
            '2026-12-20 10:00:00',
            50000
        );
        $paidOutToday->update([
            'platform_deduction' => 5000,
            'net_payout' => 45000,
            'payout_status' => 'PAID_OUT',
            'payout_date' => '2026-12-22 08:00:00',
        ]);

        $paidOutYesterday = $this->createTransaction(
            $owner,
            'LS-PERIOD-PAYOUT-YESTERDAY',
            'GRABFOOD',
            '2026-12-22 09:00:00',
            40000
        );
        $paidOutYesterday->update([
            'platform_deduction' => 4000,
            'net_payout' => 36000,
            'payout_status' => 'PAID_OUT',
            'payout_date' => '2026-12-21 08:00:00',
        ]);

        $category = ExpenseCategory::create([
            'name' => 'Dashboard Period Expense',
            'slug' => 'dashboard-period-expense',
            'description' => 'Period boundary test',
            'is_active' => true,
        ]);

        $backfilledExpense = Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => $owner->id,
            'description' => 'Expense date today, record backfilled',
            'amount' => 12000,
            'expense_date' => '2026-12-22',
        ]);
        DB::table('expenses')
            ->where('id', $backfilledExpense->id)
            ->update([
                'created_at' => '2026-12-20 08:00:00',
                'updated_at' => '2026-12-20 08:00:00',
            ]);

        $olderExpense = Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => $owner->id,
            'description' => 'Expense date yesterday, record created today',
            'amount' => 7000,
            'expense_date' => '2026-12-21',
        ]);
        DB::table('expenses')
            ->where('id', $olderExpense->id)
            ->update([
                'created_at' => '2026-12-22 08:00:00',
                'updated_at' => '2026-12-22 08:00:00',
            ]);

        $this->assertTrue(
            DB::table('expenses')
                ->where('id', $backfilledExpense->id)
                ->whereDate('expense_date', '2026-12-22')
                ->where('amount', 12000)
                ->exists()
        );

        $this->getJson('/api/owner/dashboard?period=today')
            ->assertOk()
            ->assertJsonPath('period.start_date', '2026-12-22')
            ->assertJsonPath('grabfood_payout.total_transactions', 1)
            ->assertJsonPath('grabfood_payout.platform_deduction', 5000)
            ->assertJsonPath('grabfood_payout.net_payout_received', 45000)
            ->assertJsonPath('expenses.total', 12000);
    }
}
