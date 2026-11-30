<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(
        string $roleSlug,
        string $email,
        array $permissions = []
    ): User {
        $role = Role::create([
            'name' => ucfirst($roleSlug),
            'slug' => $roleSlug,
        ]);

        $user = User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        foreach ($permissions as $slug) {
            $permission = Permission::firstOrCreate(
                ['slug' => $slug],
                ['name' => ucfirst(str_replace('.', ' ', $slug))]
            );

            $user->permissions()->attach($permission->id);
        }

        return $user;
    }

    private function createCatalogProduct(
        string $offlineStatus = 'AVAILABLE',
        int $price = 6000
    ): Product {
        $category = Category::create([
            'name' => 'Minuman',
            'slug' => 'minuman',
            'description' => 'Kategori minuman',
            'is_active' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Es Teh',
            'slug' => 'es-teh',
            'sku' => 'TEST-001',
            'description' => 'Produk pengujian',
            'is_active' => true,
            'offline_status' => $offlineStatus,
            'grabfood_status' => 'UNAVAILABLE',
            'temperature_options' => [],
        ]);

        // Sengaja dibuat aktif agar pengujian status kanal
        // tidak tercampur dengan pengujian harga yang tidak aktif.
        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => $price,
            'is_active' => true,
        ]);

        return $product;
    }

    public function test_product_unavailable_on_offline_channel_cannot_be_sold(): void
    {
        $user = $this->createUser(
            'staff',
            'offline-unavailable@example.com',
            ['transaction.create']
        );

        $product = $this->createCatalogProduct(
            offlineStatus: 'UNAVAILABLE'
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [
                    [
                        'item_type' => 'CATALOG',
                        'product_id' => $product->id,
                        'quantity' => 1,
                    ],
                ],
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_product_available_on_offline_channel_can_be_sold(): void
    {
        $user = $this->createUser(
            'staff',
            'offline-available@example.com',
            ['transaction.create']
        );

        $product = $this->createCatalogProduct(
            offlineStatus: 'AVAILABLE'
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [
                    [
                        'item_type' => 'CATALOG',
                        'product_id' => $product->id,
                        'quantity' => 1,
                    ],
                ],
            ]);

        $response->assertCreated();

        $this->assertDatabaseHas('transactions', [
            'id' => $response->json('data.id'),
            'subtotal' => 6000,
            'total' => 6000,
        ]);
    }

    public function test_transaction_cannot_contain_more_than_100_items(): void
    {
        $user = $this->createUser(
            'staff',
            'too-many-items@example.com',
            ['transaction.create']
        );

        $items = [];

        for ($i = 1; $i <= 101; $i++) {
            $items[] = [
                'item_type' => 'MANUAL',
                'name' => 'Produk Manual ' . $i,
                'unit_price' => 5000,
                'quantity' => 1,
            ];
        }

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => $items,
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
    }

    public function test_manual_item_price_cannot_exceed_maximum_limit(): void
    {
        $user = $this->createUser(
            'staff',
            'price-limit@example.com',
            ['transaction.create']
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [
                    [
                        'item_type' => 'MANUAL',
                        'name' => 'Produk Harga Tidak Wajar',
                        'unit_price' => 1000000001,
                        'quantity' => 1,
                    ],
                ],
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
    }

    public function test_item_quantity_cannot_exceed_maximum_limit(): void
    {
        $user = $this->createUser(
            'staff',
            'quantity-limit@example.com',
            ['transaction.create']
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [
                    [
                        'item_type' => 'MANUAL',
                        'name' => 'Cireng',
                        'unit_price' => 5000,
                        'quantity' => 10001,
                    ],
                ],
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
    }

    public function test_transaction_detail_exposes_only_minimum_cashier_identity(): void
    {
        $user = $this->createUser(
            'staff',
            'cashier-private@example.com',
            ['transaction.view']
        );

        $transaction = Transaction::create([
            'invoice_number' => 'LS-PRIVACY-' . uniqid(),
            'user_id' => $user->id,
            'customer_name' => 'Pelanggan Uji',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
            'subtotal' => 10000,
            'discount' => 0,
            'total' => 10000,
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}");

        $response->assertOk()
            ->assertJsonPath('data.user.name', 'Test User')
            ->assertJsonMissingPath('data.user_id')
            ->assertJsonMissingPath('data.user.email')
            ->assertJsonMissingPath('data.user.role_id');
    }



    public function test_transaction_detail_minimizes_payment_and_refund_relations(): void
    {
        $user = $this->createUser(
            'staff',
            'detail-relations-private@example.com',
            ['transaction.view']
        );

        $transaction = Transaction::create([
            'invoice_number' => 'LS-DETAIL-RELATIONS-' . uniqid(),
            'user_id' => $user->id,
            'customer_name' => 'Pelanggan Uji',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'COMPLETED',
            'payment_status' => 'REFUNDED',
            'subtotal' => 15000,
            'discount' => 0,
            'total' => 15000,
        ]);

        $transaction->payment()->create([
            'verified_by' => $user->id,
            'method' => 'QRIS',
            'amount' => 15000,
            'reference_number' => 'PAYMENT-PRIVATE-001',
            'paid_at' => now(),
        ]);

        $transaction->refund()->create([
            'processed_by' => $user->id,
            'amount' => 15000,
            'method' => 'CASH',
            'reason' => 'Pelanggan membatalkan pesanan.',
            'refunded_at' => now(),
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}");

        $response->assertOk()
            ->assertJsonPath('data.payment.method', 'QRIS')
            ->assertJsonPath('data.payment.reference_number', 'PAYMENT-PRIVATE-001')
            ->assertJsonMissingPath('data.payment.transaction_id')
            ->assertJsonMissingPath('data.payment.verified_by')
            ->assertJsonPath('data.refund.amount', 15000)
            ->assertJsonPath('data.refund.method', 'CASH')
            ->assertJsonPath('data.refund.processor.name', 'Test User')
            ->assertJsonMissingPath('data.refund.transaction_id')
            ->assertJsonMissingPath('data.refund.processed_by')
            ->assertJsonMissingPath('data.refund.processor.id');
    }

    public function test_transaction_history_returns_only_list_fields_and_cashier_name(): void
    {
        $user = $this->createUser(
            'staff',
            'history-payload@example.com',
            ['transaction.view']
        );

        $transaction = Transaction::create([
            'invoice_number' => 'LS-HISTORY-' . uniqid(),
            'user_id' => $user->id,
            'customer_name' => 'Pelanggan Riwayat',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'subtotal' => 15000,
            'discount' => 0,
            'total' => 15000,
            'notes' => 'Catatan internal yang tidak diperlukan di daftar.',
        ]);

        $transaction->payment()->create([
            'verified_by' => $user->id,
            'method' => 'QRIS',
            'amount' => 15000,
            'reference_number' => 'PRIVATE-REFERENCE-001',
            'paid_at' => now(),
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/transactions');

        $response->assertOk()
            ->assertJsonPath('data.data.0.invoice_number', $transaction->invoice_number)
            ->assertJsonPath('data.data.0.user.name', 'Test User')
            ->assertJsonMissingPath('data.data.0.notes')
            ->assertJsonMissingPath('data.data.0.payment')
            ->assertJsonMissingPath('data.data.0.items')
            ->assertJsonMissingPath('data.data.0.refund')
            ->assertJsonMissingPath('data.data.0.user.email');
    }




    public function test_grabfood_payout_details_are_visible_only_to_owner(): void
    {
        $staff = $this->createUser(
            'staff',
            'payout-private-staff@example.com',
            ['transaction.view']
        );

        $owner = $this->createUser(
            'owner',
            'payout-private-owner@example.com'
        );

        $transaction = Transaction::create([
            'invoice_number' => 'LS-PAYOUT-PRIVATE-' . uniqid(),
            'user_id' => $staff->id,
            'customer_name' => 'Pelanggan Uji',
            'sales_channel' => 'GRABFOOD',
            'order_status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'subtotal' => 25000,
            'discount' => 0,
            'total' => 25000,
            'platform_deduction' => 5000,
            'net_payout' => 20000,
            'payout_status' => 'PENDING',
            'payout_date' => now(),
        ]);

        $staffResponse = $this->actingAs($staff, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}");

        $staffResponse->assertOk()
            ->assertJsonMissingPath('data.platform_deduction')
            ->assertJsonMissingPath('data.net_payout')
            ->assertJsonMissingPath('data.payout_status')
            ->assertJsonMissingPath('data.payout_date');

        $ownerResponse = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}");

        $ownerResponse->assertOk()
            ->assertJsonPath('data.platform_deduction', 5000)
            ->assertJsonPath('data.net_payout', 20000)
            ->assertJsonPath('data.payout_status', 'PENDING')
            ->assertJsonPath('data.payout_date', $transaction->payout_date->toISOString());
    }

}
