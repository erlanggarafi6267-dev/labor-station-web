<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TransactionCreationSecurityTest extends TestCase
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
        bool $active = true,
        string $offlinePriceStatus = 'AVAILABLE',
        array $temperatures = []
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
            'is_active' => $active,
            'offline_status' => $offlinePriceStatus,
            'grabfood_status' => 'UNAVAILABLE',
            'temperature_options' => $temperatures,
        ]);

        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 6000,
            'is_active' => $offlinePriceStatus === 'AVAILABLE',
        ]);

        return $product;
    }

    public function test_catalog_product_uses_database_price_not_client_price(): void
    {
        $user = $this->createUser(
            'staff',
            'catalog-price@example.com',
            ['transaction.create']
        );

        $product = $this->createCatalogProduct();

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [
                    [
                        'item_type' => 'CATALOG',
                        'product_id' => $product->id,
                        'quantity' => 2,
                        'unit_price' => 1,
                    ],
                ],
            ]);

        $response->assertCreated();

        $transactionId = $response->json('data.id');

        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'subtotal' => 12000,
            'total' => 12000,
        ]);

        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transactionId,
            'product_id' => $product->id,
            'unit_price' => 6000,
            'quantity' => 2,
            'subtotal' => 12000,
        ]);

        $auditLog = AuditLog::query()
            ->where('action', 'TRANSACTION_CREATED')
            ->where('entity_id', $transactionId)
            ->firstOrFail();

        $this->assertSame($user->id, $auditLog->user_id);
        $this->assertSame('OFFLINE', $auditLog->metadata['sales_channel']);
        $this->assertSame(1, $auditLog->metadata['item_count']);
        $this->assertSame(12000, $auditLog->metadata['total']);
        $this->assertArrayNotHasKey('customer_name', $auditLog->metadata);
        $this->assertArrayNotHasKey('notes', $auditLog->metadata);
    }

    public function test_manual_item_price_is_calculated_by_backend(): void
    {
        $user = $this->createUser(
            'staff',
            'manual-item@example.com',
            ['transaction.create']
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [
                    [
                        'item_type' => 'MANUAL',
                        'name' => 'Mix Platter',
                        'unit_price' => 10000,
                        'quantity' => 2,
                    ],
                    [
                        'item_type' => 'MANUAL',
                        'name' => 'Cireng',
                        'unit_price' => 5000,
                        'quantity' => 3,
                    ],
                ],
            ]);

        $response->assertCreated();

        $transactionId = $response->json('data.id');

        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'subtotal' => 35000,
            'total' => 35000,
        ]);

        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transactionId,
            'product_name_snapshot' => 'Mix Platter',
            'unit_price' => 10000,
            'quantity' => 2,
            'subtotal' => 20000,
            'product_id' => null,
        ]);

        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transactionId,
            'product_name_snapshot' => 'Cireng',
            'unit_price' => 5000,
            'quantity' => 3,
            'subtotal' => 15000,
            'product_id' => null,
        ]);
    }

    public function test_staff_without_transaction_permission_cannot_create_transaction(): void
    {
        $user = $this->createUser(
            'staff',
            'no-transaction-permission@example.com'
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [
                    [
                        'item_type' => 'MANUAL',
                        'name' => 'Cireng',
                        'unit_price' => 5000,
                        'quantity' => 1,
                    ],
                ],
            ]);

        $response->assertForbidden();

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_guest_cannot_create_transaction(): void
    {
        $response = $this->postJson('/api/transactions', [
            'sales_channel' => 'OFFLINE',
            'items' => [
                [
                    'item_type' => 'MANUAL',
                    'name' => 'Cireng',
                    'unit_price' => 5000,
                    'quantity' => 1,
                ],
            ],
        ]);

        $response->assertUnauthorized();

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_inactive_catalog_product_cannot_be_sold(): void
    {
        $user = $this->createUser(
            'staff',
            'inactive-product@example.com',
            ['transaction.create']
        );

        $product = $this->createCatalogProduct(active: false);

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

    public function test_catalog_product_without_active_channel_price_cannot_be_sold(): void
    {
        $user = $this->createUser(
            'staff',
            'unavailable-price@example.com',
            ['transaction.create']
        );

        $product = $this->createCatalogProduct(
            active: true,
            offlinePriceStatus: 'UNAVAILABLE'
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

    public function test_catalog_product_requires_valid_temperature_selection(): void
    {
        $user = $this->createUser(
            'staff',
            'temperature-check@example.com',
            ['transaction.create']
        );

        $product = $this->createCatalogProduct(
            active: true,
            offlinePriceStatus: 'AVAILABLE',
            temperatures: ['HOT', 'ICED']
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [
                    [
                        'item_type' => 'CATALOG',
                        'product_id' => $product->id,
                        'quantity' => 1,
                        'temperature' => 'FROZEN',
                    ],
                ],
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_manual_item_cannot_use_catalog_temperature_option(): void
    {
        $user = $this->createUser(
            'staff',
            'manual-temperature@example.com',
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
                        'quantity' => 1,
                        'temperature' => 'HOT',
                    ],
                ],
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_transaction_requires_at_least_one_item(): void
    {
        $user = $this->createUser(
            'staff',
            'empty-transaction@example.com',
            ['transaction.create']
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [],
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_transaction_records_authenticated_cashier_as_creator(): void
    {
        $user = $this->createUser(
            'staff',
            'transaction-owner@example.com',
            ['transaction.create']
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'user_id' => 999999, // Untrusted caller-supplied identity must be ignored.
                'items' => [
                    [
                        'item_type' => 'MANUAL',
                        'name' => 'Kopi Susu',
                        'unit_price' => 12000,
                        'quantity' => 1,
                    ],
                ],
            ]);

        $response->assertCreated();

        $this->assertDatabaseHas('transactions', [
            'id' => $response->json('data.id'),
            'user_id' => $user->id,
            'payment_status' => 'UNPAID',
            'order_status' => 'NEW',
            'total' => 12000,
        ]);
    }

    public function test_create_response_excludes_internal_user_fields(): void
    {
        $user = $this->createUser(
            'staff',
            'transaction-payload@example.com',
            ['transaction.create']
        );

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [[
                    'item_type' => 'MANUAL',
                    'name' => 'Kopi Susu',
                    'unit_price' => 12000,
                    'quantity' => 1,
                ]],
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.total', 12000)
            ->assertJsonMissingPath('data.user_id')
            ->assertJsonMissingPath('data.user.email')
            ->assertJsonMissingPath('data.items.0.transaction_id');
    }

    public function test_controller_rechecks_create_permission_without_permission_middleware(): void
    {
        $user = $this->createUser(
            'staff',
            'transaction-create-bypass@example.com'
        );

        $response = $this->withoutMiddleware(\App\Http\Middleware\EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [[
                    'item_type' => 'MANUAL',
                    'name' => 'Cireng',
                    'unit_price' => 5000,
                    'quantity' => 1,
                ]],
            ]);

        $response->assertForbidden();
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_transaction_search_is_case_insensitive_across_supported_databases(): void
    {
        $user = $this->createUser(
            'staff',
            'transaction-search@example.com',
            ['transaction.create', 'transaction.view']
        );

        $created = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'customer_name' => 'Rafi Search Case',
                'sales_channel' => 'OFFLINE',
                'items' => [[
                    'item_type' => 'MANUAL',
                    'name' => 'Kopi Susu',
                    'unit_price' => 12000,
                    'quantity' => 1,
                ]],
            ]);

        $created->assertCreated();
        $invoice = $created->json('data.invoice_number');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/transactions?search=rafi%20search%20case')
            ->assertOk()
            ->assertJsonPath('data.data.0.invoice_number', $invoice)
            ->assertJsonPath('data.data.0.customer_name', 'Rafi Search Case');
    }

    public function test_controller_rechecks_view_permission_without_permission_middleware(): void
    {
        $user = $this->createUser(
            'staff',
            'transaction-view-bypass@example.com'
        );

        $response = $this->withoutMiddleware(\App\Http\Middleware\EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->getJson('/api/transactions');

        $response->assertForbidden();
    }
    public function test_store_rechecks_permission_after_preflight_before_writing_transaction(): void
    {
        $user = $this->createUser(
            'staff',
            'transaction-permission-race@example.com',
            ['transaction.create']
        );

        $permissionId = $user->permissions()
            ->where('slug', 'transaction.create')
            ->value('permissions.id');

        $actorReads = 0;

        DB::listen(function (QueryExecuted $query) use (
            &$actorReads,
            $user,
            $permissionId
        ): void {
            $sql = strtolower(ltrim($query->sql));

            if (
                str_starts_with($sql, 'select')
                && str_contains($sql, 'from "users"')
                && str_contains($sql, 'where "users"."id" = ?')
            ) {
                $actorReads++;

                // Revoke after the preflight check but before the write-time
                // authorization query evaluates the permission relation.
                if ($actorReads === 2) {
                    DB::table('user_permissions')
                        ->where('user_id', $user->id)
                        ->where('permission_id', $permissionId)
                        ->delete();
                }
            }
        });

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [[
                    'item_type' => 'MANUAL',
                    'name' => 'Cireng',
                    'unit_price' => 5000,
                    'quantity' => 1,
                ]],
            ]);

        $response->assertForbidden();

        $this->assertGreaterThanOrEqual(2, $actorReads);
        $this->assertDatabaseCount('transactions', 0);

        // The simulated revocation is inside the failed write transaction,
        // so rollback correctly restores the permission row. The 403 response
        // and absent sale prove the write-time recheck blocked the operation.
    }


    public function test_product_catalog_search_is_case_insensitive(): void
    {
        $user = $this->createUser(
            'staff',
            'catalog-search@example.com',
            ['product.view']
        );
        $product = $this->createCatalogProduct();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/products?sales_channel=OFFLINE&search=es%20teh')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $product->id,
                'name' => 'Es Teh',
            ])
            ->assertJsonPath('data.products.0.category.id', $product->category_id)
            ->assertJsonPath('data.products.0.prices.0.sales_channel', 'OFFLINE')
            ->assertJsonMissingPath('data.products.0.deleted_at')
            ->assertJsonMissingPath('data.products.0.created_at')
            ->assertJsonMissingPath('data.products.0.updated_at');
    }


    public function test_user_without_view_permission_cannot_read_another_cashiers_transaction(): void
    {
        $cashier = $this->createUser('staff', 'bola-transaction-owner@example.com');
        $reader = User::create([
            'name' => 'Transaction Reader',
            'email' => 'bola-transaction-reader@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $cashier->role_id,
        ]);

        $transaction = Transaction::create([
            'invoice_number' => 'LS-BOLA-' . bin2hex(random_bytes(6)),
            'user_id' => $cashier->id,
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
            'subtotal' => 12000,
            'discount' => 0,
            'total' => 12000,
        ]);

        $this->actingAs($reader, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}")
            ->assertForbidden();
    }

}
