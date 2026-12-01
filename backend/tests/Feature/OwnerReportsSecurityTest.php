<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OwnerReportsSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email, string $roleSlug = 'owner'): User
    {
        $role = Role::create([
            'name' => ucfirst($roleSlug),
            'slug' => $roleSlug,
        ]);

        return User::create([
            'name' => 'Report Test User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    private function createTransaction(
        User $user,
        string $channel,
        string $status,
        int $total,
        array $attributes = []
    ): Transaction {
        return Transaction::create(array_merge([
            'invoice_number' => 'LS-REPORT-' . uniqid(),
            'user_id' => $user->id,
            'sales_channel' => $channel,
            'order_status' => $status,
            'payment_status' => 'PAID',
            'subtotal' => $total,
            'discount' => 0,
            'total' => $total,
        ], $attributes));
    }

    public function test_owner_can_view_financial_report_with_event_date_attribution(): void
    {
        $owner = $this->createUser('owner-report@example.com');
        $date = now()->toDateString();

        $offline = $this->createTransaction(
            $owner,
            'OFFLINE',
            'COMPLETED',
            100000
        );

        Payment::create([
            'transaction_id' => $offline->id,
            'verified_by' => $owner->id,
            'method' => 'CASH',
            'amount' => 100000,
            'paid_at' => now(),
        ]);

        Refund::create([
            'transaction_id' => $offline->id,
            'processed_by' => $owner->id,
            'amount' => 15000,
            'method' => 'CASH',
            'reason' => 'Refund report test.',
            'refunded_at' => now(),
        ]);

        TransactionItem::create([
            'transaction_id' => $offline->id,
            'product_id' => null,
            'item_type' => 'MANUAL',
            'product_name_snapshot' => 'Es Teh Test',
            'unit_price' => 10000,
            'quantity' => 2,
            'subtotal' => 20000,
        ]);

        $grabFood = $this->createTransaction(
            $owner,
            'GRABFOOD',
            'COMPLETED',
            70000,
            [
                'platform_deduction' => 10000,
                'net_payout' => 60000,
                'payout_status' => 'PAID_OUT',
                'payout_date' => now(),
            ]
        );

        Payment::create([
            'transaction_id' => $grabFood->id,
            'verified_by' => $owner->id,
            'method' => 'GRABFOOD',
            'amount' => 70000,
            'paid_at' => now(),
        ]);

        $category = ExpenseCategory::create([
            'name' => 'Operasional',
            'slug' => 'operasional-report-test',
            'description' => 'Biaya operasional.',
            'is_active' => true,
        ]);

        Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => $owner->id,
            'description' => 'Pembelian kebutuhan toko',
            'amount' => 20000,
            'expense_date' => $date,
        ]);

        $cancelled = $this->createTransaction(
            $owner,
            'OFFLINE',
            'CANCELLED',
            90000
        );

        Payment::create([
            'transaction_id' => $cancelled->id,
            'verified_by' => $owner->id,
            'method' => 'CASH',
            'amount' => 90000,
            'paid_at' => now(),
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/owner/reports?date_from={$date}&date_to={$date}");

        $response->assertOk()
            ->assertJsonPath('sales.OFFLINE.transaction_count', 1)
            ->assertJsonPath('sales.OFFLINE.gross_sales', 100000)
            ->assertJsonPath('sales.GRABFOOD.transaction_count', 1)
            ->assertJsonPath('sales.GRABFOOD.gross_sales', 70000)
            ->assertJsonPath('grabfood_payout.transaction_count', 1)
            ->assertJsonPath('grabfood_payout.platform_deduction', 10000)
            ->assertJsonPath('grabfood_payout.net_payout_received', 60000)
            ->assertJsonPath('expenses.total', 20000)
            ->assertJsonPath('expenses.by_category.0.category_id', $category->id)
            ->assertJsonPath('expenses.by_category.0.total_amount', 20000)
            ->assertJsonPath('refunds.0.refund_count', 1)
            ->assertJsonPath('refunds.0.total_amount', 15000)
            ->assertJsonPath('definitions.profit', 'Laba bersih tidak dihitung karena data harga pokok/COGS belum tersedia.')
            ->assertJsonFragment([
                'sales_channel' => 'OFFLINE',
                'method' => 'CASH',
                'payment_count' => 1,
                'total_amount' => 100000,
            ])
            ->assertJsonFragment([
                'sales_channel' => 'GRABFOOD',
                'method' => 'GRABFOOD',
                'payment_count' => 1,
                'total_amount' => 70000,
            ])
            ->assertJsonFragment([
                'product_name' => 'Es Teh Test',
                'total_quantity' => 2,
                'total_sales' => 20000,
            ]);

        $this->assertDatabaseHas('transactions', ['id' => $cancelled->id]);
        $response->assertJsonMissing([
            'invoice_number' => $cancelled->invoice_number,
        ]);
    }

    public function test_refunds_and_grabfood_payouts_use_their_event_dates(): void
    {
        $owner = $this->createUser('owner-report-event-dates@example.com');
        $date = now()->toDateString();

        $oldOffline = $this->createTransaction(
            $owner,
            'OFFLINE',
            'COMPLETED',
            25000
        );

        Payment::create([
            'transaction_id' => $oldOffline->id,
            'verified_by' => $owner->id,
            'method' => 'CASH',
            'amount' => 25000,
            'paid_at' => now(),
        ]);

        DB::table('transactions')
            ->where('id', $oldOffline->id)
            ->update(['created_at' => now()->subDays(2)]);

        Refund::create([
            'transaction_id' => $oldOffline->id,
            'processed_by' => $owner->id,
            'amount' => 25000,
            'method' => 'CASH',
            'reason' => 'Refund pada periode berjalan.',
            'refunded_at' => now(),
        ]);

        $oldGrabFood = $this->createTransaction(
            $owner,
            'GRABFOOD',
            'COMPLETED',
            80000,
            [
                'platform_deduction' => 12000,
                'net_payout' => 68000,
                'payout_status' => 'PAID_OUT',
                'payout_date' => now(),
            ]
        );

        Payment::create([
            'transaction_id' => $oldGrabFood->id,
            'verified_by' => $owner->id,
            'method' => 'GRABFOOD',
            'amount' => 80000,
            'paid_at' => now(),
        ]);

        DB::table('transactions')
            ->where('id', $oldGrabFood->id)
            ->update(['created_at' => now()->subDays(2)]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/owner/reports?date_from={$date}&date_to={$date}");

        $response->assertOk()
            ->assertJsonPath('sales.OFFLINE.transaction_count', 0)
            ->assertJsonPath('sales.GRABFOOD.transaction_count', 0)
            ->assertJsonPath('refunds.0.total_amount', 25000)
            ->assertJsonPath('grabfood_payout.transaction_count', 1)
            ->assertJsonPath('grabfood_payout.net_payout_received', 68000)
            ->assertJsonFragment([
                'sales_channel' => 'OFFLINE',
                'method' => 'CASH',
                'payment_count' => 1,
                'total_amount' => 25000,
            ])
            ->assertJsonFragment([
                'sales_channel' => 'GRABFOOD',
                'method' => 'GRABFOOD',
                'payment_count' => 1,
                'total_amount' => 80000,
            ]);
    }

    public function test_guest_cannot_access_owner_reports(): void
    {
        $this->getJson('/api/owner/reports?date_from=2026-11-01&date_to=2026-11-30')
            ->assertUnauthorized();
    }

    public function test_staff_cannot_access_owner_reports(): void
    {
        $staff = $this->createUser('staff-report@example.com', 'staff');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/reports?date_from=2026-11-01&date_to=2026-11-30')
            ->assertForbidden();
    }

    public function test_report_controller_rechecks_owner_role_when_middleware_is_bypassed(): void
    {
        $staff = $this->createUser('staff-report-bypass@example.com', 'staff');

        $this->withoutMiddleware(EnsureUserHasRole::class);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/reports?date_from=2026-11-01&date_to=2026-11-30')
            ->assertForbidden();
    }

    public function test_report_rejects_ranges_longer_than_367_calendar_days(): void
    {
        $owner = $this->createUser('owner-report-range@example.com');

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/reports?date_from=2025-01-01&date_to=2026-01-04')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_to']);
    }
}
