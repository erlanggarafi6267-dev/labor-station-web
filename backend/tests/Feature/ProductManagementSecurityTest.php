<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductManagementSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private Category $category;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $this->staff = User::factory()->create(['role_id' => $role->id]);

        $this->category = Category::create([
            'name' => 'Coffee',
            'slug' => 'coffee',
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Americano',
            'slug' => 'americano',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);

        ProductPrice::create([
            'product_id' => $this->product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 18000,
            'is_active' => true,
        ]);
    }

    private function grant(string $slug): void
    {
        $permission = Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => ucfirst(str_replace('.', ' ', $slug))]
        );

        $this->staff->permissions()->attach($permission->id);
    }

    public function test_price_update_requires_price_permission_and_does_not_mutate_without_it(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->putJson('/api/owner/products/' . $this->product->id, [
                'prices' => [[
                    'sales_channel' => 'OFFLINE',
                    'price' => 20000,
                ]],
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('product_prices', [
            'product_id' => $this->product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 18000,
        ]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_price_only_permission_can_update_price_without_general_product_permission(): void
    {
        $this->grant('product.price.update');

        $this->actingAs($this->staff, 'sanctum')
            ->putJson('/api/owner/products/' . $this->product->id, [
                'prices' => [[
                    'sales_channel' => 'OFFLINE',
                    'price' => 21000,
                ]],
            ])
            ->assertOk();

        $this->assertDatabaseHas('product_prices', [
            'product_id' => $this->product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 21000,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->staff->id,
            'action' => 'UPDATE_PRODUCT',
            'entity_type' => 'PRODUCT',
            'entity_id' => $this->product->id,
        ]);

        $this->assertDatabaseHas('product_price_histories', [
            'product_id' => $this->product->id,
            'changed_by' => $this->staff->id,
            'sales_channel' => 'OFFLINE',
            'old_price' => 18000,
            'new_price' => 21000,
            'change_type' => 'UPDATE',
        ]);

        $this->assertDatabaseHas('product_price_histories', [
            'product_id' => $this->product->id,
            'actor_user_id' => $this->staff->id,
            'actor_name' => $this->staff->name,
        ]);
    }

    public function test_status_permission_can_disable_channel_and_its_price_atomically(): void
    {
        $this->grant('product.status.update');

        $this->actingAs($this->staff, 'sanctum')
            ->putJson('/api/owner/products/' . $this->product->id, [
                'offline_status' => 'UNAVAILABLE',
            ])
            ->assertOk();

        $this->assertDatabaseHas('products', [
            'id' => $this->product->id,
            'offline_status' => 'UNAVAILABLE',
        ]);
        $this->assertDatabaseHas('product_prices', [
            'product_id' => $this->product->id,
            'sales_channel' => 'OFFLINE',
            'is_active' => false,
        ]);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_channel_can_be_reenabled_using_its_retained_price(): void
    {
        $this->grant('product.status.update');

        $this->actingAs($this->staff, 'sanctum')
            ->putJson('/api/owner/products/' . $this->product->id, [
                'offline_status' => 'UNAVAILABLE',
            ])
            ->assertOk();

        $this->putJson('/api/owner/products/' . $this->product->id, [
            'offline_status' => 'AVAILABLE',
        ])->assertOk();

        $this->assertDatabaseHas('products', [
            'id' => $this->product->id,
            'offline_status' => 'AVAILABLE',
        ]);
        $this->assertDatabaseHas('product_prices', [
            'product_id' => $this->product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 18000,
            'is_active' => true,
        ]);
        $this->assertDatabaseCount('product_price_histories', 0);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_product_creation_records_initial_price_history(): void
    {
        $this->grant('product.create');

        $this->actingAs($this->staff, 'sanctum')
            ->postJson('/api/owner/products', [
                'category_id' => $this->category->id,
                'name' => 'Cold Brew',
                'offline_status' => 'AVAILABLE',
                'grabfood_status' => 'UNAVAILABLE',
                'prices' => [[
                    'sales_channel' => 'OFFLINE',
                    'price' => 25000,
                ]],
            ])
            ->assertCreated();

        $this->assertDatabaseHas('product_price_histories', [
            'changed_by' => $this->staff->id,
            'sales_channel' => 'OFFLINE',
            'old_price' => null,
            'new_price' => 25000,
            'change_type' => 'INITIAL',
        ]);
    }

    public function test_repeating_the_same_price_does_not_create_a_fake_history_entry(): void
    {
        $this->grant('product.price.update');

        $this->actingAs($this->staff, 'sanctum')
            ->putJson('/api/owner/products/' . $this->product->id, [
                'prices' => [[
                    'sales_channel' => 'OFFLINE',
                    'price' => 18000,
                ]],
            ])
            ->assertOk();

        $this->assertDatabaseCount('product_price_histories', 0);
    }

    public function test_unauthorized_request_is_rejected_before_product_id_is_resolved(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->putJson('/api/owner/products/999999', [
                'name' => 'Attempted enumeration',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_price_history_keeps_actor_snapshot_after_user_deletion(): void
    {
        $this->grant('product.price.update');

        $this->actingAs($this->staff, 'sanctum')
            ->putJson('/api/owner/products/' . $this->product->id, [
                'prices' => [[
                    'sales_channel' => 'OFFLINE',
                    'price' => 22000,
                ]],
            ])
            ->assertOk();

        $history = \Illuminate\Support\Facades\DB::table('product_price_histories')
            ->where('product_id', $this->product->id)
            ->first();

        $this->assertNotNull($history);
        $this->assertSame($this->staff->id, (int) $history->actor_user_id);
        $this->assertSame($this->staff->name, $history->actor_name);

        $this->staff->delete();

        $this->assertDatabaseHas('product_price_histories', [
            'id' => $history->id,
            'changed_by' => null,
            'actor_user_id' => $history->actor_user_id,
            'actor_name' => $history->actor_name,
            'old_price' => 18000,
            'new_price' => 22000,
        ]);
    }

    public function test_price_history_response_exposes_actor_name_but_hides_internal_snapshot_id(): void
    {
        $this->grant('product.price.update');
        $this->grant('product.view');

        $this->actingAs($this->staff, 'sanctum')
            ->putJson('/api/owner/products/' . $this->product->id, [
                'prices' => [[
                    'sales_channel' => 'OFFLINE',
                    'price' => 19000,
                ]],
            ])
            ->assertOk();

        $this->getJson('/api/owner/products/' . $this->product->id)
            ->assertOk()
            ->assertJsonPath('data.price_histories.0.actor_name', $this->staff->name)
            ->assertJsonMissingPath('data.price_histories.0.actor_user_id');
    }


    public function test_product_list_create_update_and_detail_responses_use_allowlists(): void
    {
        $this->grant('product.view');
        $this->grant('product.create');
        $this->grant('product.update');

        $expectedKeys = [
            'id', 'category_id', 'name', 'slug', 'sku', 'description',
            'image_path', 'temperature_options', 'offline_status',
            'grabfood_status', 'is_active', 'created_at', 'updated_at',
        ];

        $list = $this->actingAs($this->staff, 'sanctum')
            ->getJson('/api/owner/products')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            array_merge($expectedKeys, ['category', 'prices']),
            array_keys($list->json('data.data.0'))
        );

        $created = $this->postJson('/api/owner/products', [
            'category_id' => $this->category->id,
            'name' => 'Flat White',
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
            'prices' => [['sales_channel' => 'OFFLINE', 'price' => 23000]],
        ])->assertCreated();

        $this->assertEqualsCanonicalizing(
            array_merge($expectedKeys, ['category', 'prices']),
            array_keys($created->json('data'))
        );

        $updated = $this->putJson('/api/owner/products/' . $this->product->id, [
            'name' => 'Americano Updated',
        ])->assertOk();
        $this->assertEqualsCanonicalizing(
            array_merge($expectedKeys, ['category', 'prices']),
            array_keys($updated->json('data'))
        );

        $detail = $this->getJson('/api/owner/products/' . $this->product->id)
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            array_merge($expectedKeys, ['category', 'prices', 'price_histories']),
            array_keys($detail->json('data'))
        );
        $this->assertArrayNotHasKey('deleted_at', $detail->json('data'));
        $this->assertArrayNotHasKey('actor_user_id', $detail->json('data.price_histories.0') ?? []);
        $this->assertArrayNotHasKey('changed_by', $detail->json('data.price_histories.0') ?? []);
        $this->assertArrayNotHasKey('product_id', $detail->json('data.prices.0'));
    }


    public function test_pos_catalog_response_exposes_only_public_product_and_price_fields(): void
    {
        $this->grant('product.view');

        $response = $this->actingAs($this->staff, 'sanctum')
            ->getJson('/api/products?sales_channel=OFFLINE')
            ->assertOk()
            ->assertJsonPath('data.products.0.name', 'Americano');

        $product = $response->json('data.products.0');
        $this->assertEqualsCanonicalizing([
            'id', 'category_id', 'name', 'slug', 'sku', 'description',
            'image_path', 'temperature_options', 'offline_status',
            'grabfood_status', 'is_active', 'category', 'prices',
        ], array_keys($product));
        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'slug'],
            array_keys($product['category'])
        );
        $this->assertEqualsCanonicalizing(
            ['id', 'sales_channel', 'price'],
            array_keys($product['prices'][0])
        );
        $this->assertArrayNotHasKey('deleted_at', $product);
        $this->assertArrayNotHasKey('product_id', $product['prices'][0]);
    }

}