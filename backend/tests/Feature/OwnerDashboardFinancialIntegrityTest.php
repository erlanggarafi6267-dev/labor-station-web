<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerDashboardFinancialIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Owner', 'slug' => 'owner']);
        $this->owner = User::factory()->create(['role_id' => $role->id]);
    }

    private function transaction(array $attributes): Transaction
    {
        $transaction = Transaction::create(array_merge([
            'invoice_number' => 'LS-DASH-' . bin2hex(random_bytes(6)),
            'user_id' => $this->owner->id,
            'customer_name' => null,
            'sales_channel' => 'OFFLINE',
            'order_status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'subtotal' => 10000,
            'discount' => 0,
            'total' => 10000,
        ], $attributes));

        if (isset($attributes['_created_at'])) {
            $transaction->forceFill([
                'created_at' => $attributes['_created_at'],
                'updated_at' => $attributes['_created_at'],
            ])->save();
        }

        return $transaction;
    }

    public function test_dashboard_separates_transaction_payment_payout_and_expense_dates(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(12, 0));

        $paymentTransaction = $this->transaction([
            'invoice_number' => 'LS-DASH-PAYMENT-DATE',
            '_created_at' => now()->subDay(),
        ]);

        $paymentTransaction->payment()->create([
            'verified_by' => $this->owner->id,
            'method' => 'CASH',
            'amount' => 10000,
            'paid_at' => now(),
        ]);

        $payoutTransaction = $this->transaction([
            'invoice_number' => 'LS-DASH-PAYOUT-DATE',
            'sales_channel' => 'GRABFOOD',
            'payout_status' => 'PAID_OUT',
            'platform_deduction' => 1000,
            'net_payout' => 9000,
            'payout_date' => now(),
            '_created_at' => now()->subDays(2),
        ]);

        $payoutTransaction->payment()->create([
            'verified_by' => $this->owner->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => $payoutTransaction->total,
            'paid_at' => now()->subDay(),
        ]);

        $category = ExpenseCategory::create([
            'name' => 'Operasional',
            'slug' => 'operasional',
            'is_active' => true,
        ]);

        Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => $this->owner->id,
            'description' => 'Biaya operasional uji',
            'amount' => 2500,
            'expense_date' => now()->toDateString(),
        ]);

        $voidedExpense = Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => $this->owner->id,
            'description' => 'Biaya yang sudah dibatalkan',
            'amount' => 99000,
            'expense_date' => now()->toDateString(),
        ]);
        $voidedExpense->forceFill([
            'voided_at' => now(),
            'voided_by' => $this->owner->id,
            'void_reason' => 'Duplikat.',
        ])->save();

        $this->assertTrue(
            Expense::query()
                ->where('expense_category_id', $category->id)
                ->where('amount', 2500)
                ->whereDate('expense_date', now()->toDateString())
                ->exists()
        );

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today')
            ->assertOk()
            ->assertJsonPath('sales.gross_total', 0)
            ->assertJsonPath('customer_payment_confirmations.offline', 10000)
            ->assertJsonPath('grabfood_payout.total_transactions', 1)
            ->assertJsonPath('grabfood_payout.platform_deduction', 1000)
            ->assertJsonPath('grabfood_payout.net_payout_received', 9000)
            ->assertJsonPath('expenses.total', 2500)
            ->assertJsonPath('period.payment_basis', 'payments.paid_at')
            ->assertJsonPath('period.payout_basis', 'transactions.payout_date');

        $this->travelBack();
    }

    public function test_dashboard_status_counts_include_cancelled_orders_but_sales_exclude_them(): void
    {
        $this->transaction([
            'invoice_number' => 'LS-DASH-CANCELLED',
            'order_status' => 'CANCELLED',
            'payment_status' => 'UNPAID',
            'total' => 50000,
        ]);

        $response = $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today')
            ->assertOk()
            ->assertJsonPath('sales.gross_total', 0)
            ->assertJsonPath('transactions.total', 1)
            ->assertJsonPath('transactions.order_statuses.CANCELLED', 1);

        $this->assertSame(0, $response->json('transactions.unpaid'));
    }

    public function test_dashboard_best_sellers_do_not_merge_distinct_catalog_products_with_same_name(): void
    {
        $first = $this->transaction(['invoice_number' => 'LS-DASH-ITEM-1']);
        $second = $this->transaction(['invoice_number' => 'LS-DASH-ITEM-2']);

        $category = Category::create(['name' => 'Kopi', 'slug' => 'kopi', 'is_active' => true]);
        $firstProduct = Product::create(['category_id' => $category->id, 'name' => 'Latte', 'slug' => 'latte-a', 'is_active' => true]);
        $secondProduct = Product::create(['category_id' => $category->id, 'name' => 'Latte', 'slug' => 'latte-b', 'is_active' => true]);

        $first->items()->create([
            'product_id' => $firstProduct->id,
            'item_type' => 'CATALOG',
            'product_name_snapshot' => 'Latte',
            'unit_price' => 10000,
            'quantity' => 2,
            'subtotal' => 20000,
        ]);

        $second->items()->create([
            'product_id' => $secondProduct->id,
            'item_type' => 'CATALOG',
            'product_name_snapshot' => 'Latte',
            'unit_price' => 12000,
            'quantity' => 3,
            'subtotal' => 36000,
        ]);

        $response = $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today')
            ->assertOk();

        $this->assertCount(2, $response->json('best_sellers'));
        $this->assertEqualsCanonicalizing(
            [$firstProduct->id, $secondProduct->id],
            array_column($response->json('best_sellers'), 'product_id')
        );
    }

    public function test_gross_sales_include_unpaid_non_cancelled_orders_but_cash_confirmations_do_not(): void
    {
        $this->transaction([
            'invoice_number' => 'LS-DASH-UNPAID-SALES',
            'payment_status' => 'UNPAID',
            'order_status' => 'NEW',
            'total' => 32000,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/owner/dashboard?period=today')
            ->assertOk()
            ->assertJsonPath('sales.gross_total', 32000)
            ->assertJsonPath('transactions.unpaid', 1)
            ->assertJsonPath('customer_payment_confirmations.total', 0)
            ->assertJsonPath('period.sales_basis', 'transactions.created_at')
            ->assertJsonPath('period.payment_basis', 'payments.paid_at');
    }

}
