<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductRecipe;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductRecipeFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $roleSlug, string $email): User
    {
        $role = Role::firstOrCreate(
            ['slug' => $roleSlug],
            ['name' => ucfirst($roleSlug)]
        );

        return User::create([
            'name' => ucfirst($roleSlug) . ' Recipe User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    private function createProduct(array $temperatureOptions = ['HOT', 'ICED']): Product
    {
        $suffix = bin2hex(random_bytes(5));
        $category = Category::create([
            'name' => 'Recipe Category ' . $suffix,
            'slug' => 'recipe-category-' . $suffix,
            'is_active' => true,
        ]);

        return Product::create([
            'category_id' => $category->id,
            'name' => 'Recipe Product ' . $suffix,
            'slug' => 'recipe-product-' . $suffix,
            'sku' => 'RCP-' . strtoupper($suffix),
            'temperature_options' => $temperatureOptions,
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'AVAILABLE',
        ]);
    }

    private function createIngredient(
        string $name,
        string $stock = '20.000',
        bool $active = true
    ): Ingredient {
        return Ingredient::create([
            'name' => $name . '-' . bin2hex(random_bytes(4)),
            'unit' => 'gram',
            'current_stock' => $stock,
            'minimum_stock' => '1.000',
            'is_active' => $active,
        ]);
    }

    private function createReadyPaidTransaction(User $owner): Transaction
    {
        $transaction = Transaction::create([
            'invoice_number' => 'LS-RECIPE-' . strtoupper(bin2hex(random_bytes(5))),
            'user_id' => $owner->id,
            'customer_name' => 'Pelanggan Resep',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'READY',
            'payment_status' => 'PAID',
            'subtotal' => 30000,
            'discount' => 0,
            'total' => 30000,
        ]);

        $transaction->payment()->create([
            'verified_by' => $owner->id,
            'method' => 'CASH',
            'amount' => 30000,
            'paid_at' => now(),
        ]);

        return $transaction;
    }

    public function test_owner_can_store_separate_hot_and_iced_recipe_variants_without_changing_stock(): void
    {
        $owner = $this->createUser('owner', 'recipe-owner-save@example.com');
        $product = $this->createProduct(['HOT', 'ICED']);
        $ingredient = $this->createIngredient('Gula Resep');

        $response = $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [
                    [
                        'ingredient_id' => $ingredient->id,
                        'temperature_key' => 'HOT',
                        'quantity_per_unit' => '1.250',
                    ],
                    [
                        'ingredient_id' => $ingredient->id,
                        'temperature_key' => 'ICED',
                        'quantity_per_unit' => '1.750',
                    ],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('data.product.id', $product->id)
            ->assertJsonCount(2, 'data.recipes');

        $this->assertDatabaseHas('product_recipes', [
            'product_id' => $product->id,
            'ingredient_id' => $ingredient->id,
            'temperature_key' => 'HOT',
            'quantity_per_unit' => '1.250',
        ]);
        $this->assertDatabaseHas('product_recipes', [
            'product_id' => $product->id,
            'ingredient_id' => $ingredient->id,
            'temperature_key' => 'ICED',
            'quantity_per_unit' => '1.750',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '20.000',
        ]);

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/owner/products/{$product->id}/recipe")
            ->assertOk()
            ->assertJsonPath('data.product.id', $product->id)
            ->assertJsonCount(2, 'data.recipes');

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'UPDATE_PRODUCT_RECIPE',
            'entity_type' => 'PRODUCT',
            'entity_id' => $product->id,
        ]);
    }

    public function test_products_without_temperature_options_only_accept_all_recipe_variant(): void
    {
        $owner = $this->createUser('owner', 'recipe-owner-all@example.com');
        $product = $this->createProduct([]);
        $ingredient = $this->createIngredient('Tepung Resep');

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => $ingredient->id,
                    'temperature_key' => 'ALL',
                    'quantity_per_unit' => '2.000',
                ]],
            ])
            ->assertOk();

        $this->assertDatabaseHas('product_recipes', [
            'product_id' => $product->id,
            'ingredient_id' => $ingredient->id,
            'temperature_key' => 'ALL',
            'quantity_per_unit' => '2.000',
        ]);

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => $ingredient->id,
                    'temperature_key' => 'ICED',
                    'quantity_per_unit' => '2.000',
                ]],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('product_recipes', [
            'product_id' => $product->id,
            'temperature_key' => 'ALL',
            'quantity_per_unit' => '2.000',
        ]);
    }

    public function test_non_owner_cannot_manage_recipe_even_when_role_middleware_is_bypassed(): void
    {
        $staff = $this->createUser('staff', 'recipe-staff-denied@example.com');
        $product = $this->createProduct();
        $ingredient = $this->createIngredient('Bahan Staff');

        $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => $ingredient->id,
                    'temperature_key' => 'ICED',
                    'quantity_per_unit' => '1.000',
                ]],
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('product_recipes', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_PRODUCT_RECIPE',
            'entity_id' => $product->id,
        ]);
    }

    public function test_non_owner_is_rejected_before_ingredient_existence_validation(): void
    {
        $staff = $this->createUser('staff', 'recipe-staff-validation@example.com');
        $product = $this->createProduct();

        $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => 99999999,
                    'temperature_key' => 'ICED',
                    'quantity_per_unit' => '1.000',
                ]],
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('product_recipes', 0);
    }

    public function test_inactive_ingredient_is_rejected_without_replacing_existing_recipe(): void
    {
        $owner = $this->createUser('owner', 'recipe-inactive@example.com');
        $product = $this->createProduct();
        $active = $this->createIngredient('Bahan Aktif');
        $inactive = $this->createIngredient('Bahan Nonaktif', '0.000', false);

        ProductRecipe::create([
            'product_id' => $product->id,
            'ingredient_id' => $active->id,
            'temperature_key' => 'HOT',
            'quantity_per_unit' => '1.000',
            'unit_snapshot' => $active->unit,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => $inactive->id,
                    'temperature_key' => 'ICED',
                    'quantity_per_unit' => '2.000',
                ]],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('product_recipes', [
            'product_id' => $product->id,
            'ingredient_id' => $active->id,
            'temperature_key' => 'HOT',
            'quantity_per_unit' => '1.000',
        ]);
        $this->assertDatabaseMissing('product_recipes', [
            'ingredient_id' => $inactive->id,
        ]);
    }

    public function test_recipe_rows_reject_duplicate_ingredient_temperature_and_invalid_precision(): void
    {
        $owner = $this->createUser('owner', 'recipe-validation@example.com');
        $product = $this->createProduct();
        $ingredient = $this->createIngredient('Bahan Validasi');

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [
                    [
                        'ingredient_id' => $ingredient->id,
                        'temperature_key' => 'ICED',
                        'quantity_per_unit' => '1.000',
                    ],
                    [
                        'ingredient_id' => $ingredient->id,
                        'temperature_key' => 'ICED',
                        'quantity_per_unit' => '2.000',
                    ],
                ],
            ])
            ->assertUnprocessable();

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => $ingredient->id,
                    'temperature_key' => 'ICED',
                    'quantity_per_unit' => '1.0001',
                ]],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('product_recipes', 0);
    }

    public function test_owner_can_clear_optional_recipe_with_empty_array(): void
    {
        $owner = $this->createUser('owner', 'recipe-clear@example.com');
        $product = $this->createProduct();
        $ingredient = $this->createIngredient('Bahan Hapus');

        ProductRecipe::create([
            'product_id' => $product->id,
            'ingredient_id' => $ingredient->id,
            'temperature_key' => 'ICED',
            'quantity_per_unit' => '1.000',
            'unit_snapshot' => $ingredient->unit,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [],
            ])
            ->assertOk()
            ->assertJsonCount(0, 'data.recipes');

        $this->assertDatabaseCount('product_recipes', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '20.000',
        ]);
    }

    public function test_owner_recipe_suggestion_multiplies_per_unit_quantity_by_transaction_quantity_and_never_changes_stock(): void
    {
        $owner = $this->createUser('owner', 'recipe-suggestion@example.com');
        $product = $this->createProduct(['HOT', 'ICED']);
        $ingredient = $this->createIngredient('Bahan Saran');

        $recipe = ProductRecipe::create([
            'product_id' => $product->id,
            'ingredient_id' => $ingredient->id,
            'temperature_key' => 'ICED',
            'quantity_per_unit' => '0.750',
            'unit_snapshot' => $ingredient->unit,
        ]);

        $transaction = $this->createReadyPaidTransaction($owner);
        $item = TransactionItem::create([
            'transaction_id' => $transaction->id,
            'product_id' => $product->id,
            'item_type' => 'CATALOG',
            'temperature' => 'ICED',
            'product_name_snapshot' => $product->name,
            'unit_price' => 10000,
            'quantity' => 3,
            'subtotal' => 30000,
            'recipe_snapshot' => [[
                'ingredient_id' => $ingredient->id,
                'ingredient_name_snapshot' => $ingredient->name,
                'temperature_key' => 'ICED',
                'quantity_per_unit' => '0.750',
                'unit_snapshot' => $ingredient->unit,
            ]],
        ]);

<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductRecipe;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductRecipeFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $roleSlug, string $email): User
    {
        $role = Role::firstOrCreate(
            ['slug' => $roleSlug],
            ['name' => ucfirst($roleSlug)]
        );

        return User::create([
            'name' => ucfirst($roleSlug) . ' Recipe User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    private function createProduct(array $temperatureOptions = ['HOT', 'ICED']): Product
    {
        $suffix = bin2hex(random_bytes(5));
        $category = Category::create([
            'name' => 'Recipe Category ' . $suffix,
            'slug' => 'recipe-category-' . $suffix,
            'is_active' => true,
        ]);

        return Product::create([
            'category_id' => $category->id,
            'name' => 'Recipe Product ' . $suffix,
            'slug' => 'recipe-product-' . $suffix,
            'sku' => 'RCP-' . strtoupper($suffix),
            'temperature_options' => $temperatureOptions,
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'AVAILABLE',
        ]);
    }

    private function createIngredient(
        string $name,
        string $stock = '20.000',
        bool $active = true
    ): Ingredient {
        return Ingredient::create([
            'name' => $name . '-' . bin2hex(random_bytes(4)),
            'unit' => 'gram',
            'current_stock' => $stock,
            'minimum_stock' => '1.000',
            'is_active' => $active,
        ]);
    }

    private function createReadyPaidTransaction(User $owner): Transaction
    {
        $transaction = Transaction::create([
            'invoice_number' => 'LS-RECIPE-' . strtoupper(bin2hex(random_bytes(5))),
            'user_id' => $owner->id,
            'customer_name' => 'Pelanggan Resep',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'READY',
            'payment_status' => 'PAID',
            'subtotal' => 30000,
            'discount' => 0,
            'total' => 30000,
        ]);

        $transaction->payment()->create([
            'verified_by' => $owner->id,
            'method' => 'CASH',
            'amount' => 30000,
            'paid_at' => now(),
        ]);

        return $transaction;
    }

    public function test_owner_can_store_separate_hot_and_iced_recipe_variants_without_changing_stock(): void
    {
        $owner = $this->createUser('owner', 'recipe-owner-save@example.com');
        $product = $this->createProduct(['HOT', 'ICED']);
        $ingredient = $this->createIngredient('Gula Resep');

        $response = $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [
                    [
                        'ingredient_id' => $ingredient->id,
                        'temperature_key' => 'HOT',
                        'quantity_per_unit' => '1.250',
                    ],
                    [
                        'ingredient_id' => $ingredient->id,
                        'temperature_key' => 'ICED',
                        'quantity_per_unit' => '1.750',
                    ],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('data.product.id', $product->id)
            ->assertJsonCount(2, 'data.recipes');

        $this->assertDatabaseHas('product_recipes', [
            'product_id' => $product->id,
            'ingredient_id' => $ingredient->id,
            'temperature_key' => 'HOT',
            'quantity_per_unit' => '1.250',
        ]);
        $this->assertDatabaseHas('product_recipes', [
            'product_id' => $product->id,
            'ingredient_id' => $ingredient->id,
            'temperature_key' => 'ICED',
            'quantity_per_unit' => '1.750',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '20.000',
        ]);

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/owner/products/{$product->id}/recipe")
            ->assertOk()
            ->assertJsonPath('data.product.id', $product->id)
            ->assertJsonCount(2, 'data.recipes');

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'UPDATE_PRODUCT_RECIPE',
            'entity_type' => 'PRODUCT',
            'entity_id' => $product->id,
        ]);
    }

    public function test_products_without_temperature_options_only_accept_all_recipe_variant(): void
    {
        $owner = $this->createUser('owner', 'recipe-owner-all@example.com');
        $product = $this->createProduct([]);
        $ingredient = $this->createIngredient('Tepung Resep');

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => $ingredient->id,
                    'temperature_key' => 'ALL',
                    'quantity_per_unit' => '2.000',
                ]],
            ])
            ->assertOk();

        $this->assertDatabaseHas('product_recipes', [
            'product_id' => $product->id,
            'ingredient_id' => $ingredient->id,
            'temperature_key' => 'ALL',
            'quantity_per_unit' => '2.000',
        ]);

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => $ingredient->id,
                    'temperature_key' => 'ICED',
                    'quantity_per_unit' => '2.000',
                ]],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('product_recipes', [
            'product_id' => $product->id,
            'temperature_key' => 'ALL',
            'quantity_per_unit' => '2.000',
        ]);
    }

    public function test_non_owner_cannot_manage_recipe_even_when_role_middleware_is_bypassed(): void
    {
        $staff = $this->createUser('staff', 'recipe-staff-denied@example.com');
        $product = $this->createProduct();
        $ingredient = $this->createIngredient('Bahan Staff');

        $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => $ingredient->id,
                    'temperature_key' => 'ICED',
                    'quantity_per_unit' => '1.000',
                ]],
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('product_recipes', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_PRODUCT_RECIPE',
            'entity_id' => $product->id,
        ]);
    }

    public function test_non_owner_is_rejected_before_ingredient_existence_validation(): void
    {
        $staff = $this->createUser('staff', 'recipe-staff-validation@example.com');
        $product = $this->createProduct();

        $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => 99999999,
                    'temperature_key' => 'ICED',
                    'quantity_per_unit' => '1.000',
                ]],
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('product_recipes', 0);
    }

    public function test_inactive_ingredient_is_rejected_without_replacing_existing_recipe(): void
    {
        $owner = $this->createUser('owner', 'recipe-inactive@example.com');
        $product = $this->createProduct();
        $active = $this->createIngredient('Bahan Aktif');
        $inactive = $this->createIngredient('Bahan Nonaktif', '0.000', false);

        ProductRecipe::create([
            'product_id' => $product->id,
            'ingredient_id' => $active->id,
            'temperature_key' => 'HOT',
            'quantity_per_unit' => '1.000',
            'unit_snapshot' => $active->unit,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => $inactive->id,
                    'temperature_key' => 'ICED',
                    'quantity_per_unit' => '2.000',
                ]],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('product_recipes', [
            'product_id' => $product->id,
            'ingredient_id' => $active->id,
            'temperature_key' => 'HOT',
            'quantity_per_unit' => '1.000',
        ]);
        $this->assertDatabaseMissing('product_recipes', [
            'ingredient_id' => $inactive->id,
        ]);
    }

    public function test_recipe_rows_reject_duplicate_ingredient_temperature_and_invalid_precision(): void
    {
        $owner = $this->createUser('owner', 'recipe-validation@example.com');
        $product = $this->createProduct();
        $ingredient = $this->createIngredient('Bahan Validasi');

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [
                    [
                        'ingredient_id' => $ingredient->id,
                        'temperature_key' => 'ICED',
                        'quantity_per_unit' => '1.000',
                    ],
                    [
                        'ingredient_id' => $ingredient->id,
                        'temperature_key' => 'ICED',
                        'quantity_per_unit' => '2.000',
                    ],
                ],
            ])
            ->assertUnprocessable();

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => $ingredient->id,
                    'temperature_key' => 'ICED',
                    'quantity_per_unit' => '1.0001',
                ]],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('product_recipes', 0);
    }

    public function test_owner_can_clear_optional_recipe_with_empty_array(): void
    {
        $owner = $this->createUser('owner', 'recipe-clear@example.com');
        $product = $this->createProduct();
        $ingredient = $this->createIngredient('Bahan Hapus');

        ProductRecipe::create([
            'product_id' => $product->id,
            'ingredient_id' => $ingredient->id,
            'temperature_key' => 'ICED',
            'quantity_per_unit' => '1.000',
            'unit_snapshot' => $ingredient->unit,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [],
            ])
            ->assertOk()
            ->assertJsonCount(0, 'data.recipes');

        $this->assertDatabaseCount('product_recipes', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '20.000',
        ]);
    }

    public function test_owner_recipe_suggestion_multiplies_per_unit_quantity_by_transaction_quantity_and_never_changes_stock(): void
    {
        $owner = $this->createUser('owner', 'recipe-suggestion@example.com');
        $product = $this->createProduct(['HOT', 'ICED']);
        $ingredient = $this->createIngredient('Bahan Saran');

        $recipe = ProductRecipe::create([
            'product_id' => $product->id,
            'ingredient_id' => $ingredient->id,
            'temperature_key' => 'ICED',
            'quantity_per_unit' => '0.750',
            'unit_snapshot' => $ingredient->unit,
        ]);

        $transaction = $this->createReadyPaidTransaction($owner);
        $item = TransactionItem::create([
            'transaction_id' => $transaction->id,
            'product_id' => $product->id,
            'item_type' => 'CATALOG',
            'temperature' => 'ICED',
            'product_name_snapshot' => $product->name,
            'unit_price' => 10000,
            'quantity' => 3,
            'subtotal' => 30000,
            'recipe_snapshot' => [[
                'ingredient_id' => $ingredient->id,
                'ingredient_name_snapshot' => $ingredient->name,
                'temperature_key' => 'ICED',
                'quantity_per_unit' => '0.750',
                'unit_snapshot' => $ingredient->unit,
            ]],
        ]);


        $response->assertOk()
            ->assertJsonPath('data.has_recipe', true)
            ->assertJsonPath('data.suggestion_count', 1)
            ->assertJsonPath('data.suggestions.0.transaction_item_id', $item->id)
            ->assertJsonPath('data.suggestions.0.quantity_per_unit', '0.750')
            ->assertJsonPath('data.suggestions.0.quantity', '2.250')
            ->assertJsonPath('data.suggestions.0.ingredient_id', $ingredient->id);

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '20.000',
        ]);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('transaction_inventory_consumptions', 0);
    }

    public function test_recipe_suggestion_uses_temperature_variant_and_returns_empty_for_missing_variant(): void
    {
        $owner = $this->createUser('owner', 'recipe-temperature@example.com');
        $product = $this->createProduct(['HOT', 'ICED']);
        $hotIngredient = $this->createIngredient('Bahan Hot');

        ProductRecipe::create([
            'product_id' => $product->id,
            'ingredient_id' => $hotIngredient->id,
            'temperature_key' => 'HOT',
            'quantity_per_unit' => '1.000',
            'unit_snapshot' => $hotIngredient->unit,
        ]);

        $transaction = $this->createReadyPaidTransaction($owner);
        $item = TransactionItem::create([
            'transaction_id' => $transaction->id,
            'product_id' => $product->id,
            'item_type' => 'CATALOG',
            'temperature' => 'ICED',
            'product_name_snapshot' => $product->name,
            'unit_price' => 30000,
            'quantity' => 1,
            'subtotal' => 30000,
            'recipe_snapshot' => [],
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}/inventory-suggestions");

        $response->assertOk()
            ->assertJsonPath('data.has_recipe', false)
            ->assertJsonPath('data.suggestion_count', 0)
            ->assertJsonCount(0, 'data.suggestions');

        $this->assertDatabaseHas('ingredients', [
            'id' => $hotIngredient->id,
            'current_stock' => '20.000',
        ]);
    }

    public function test_non_owner_cannot_request_inventory_recipe_suggestions(): void
    {
        $staff = $this->createUser('staff', 'recipe-suggestion-staff@example.com');
        $transaction = $this->createReadyPaidTransaction($staff);

        $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}/inventory-suggestions")
            ->assertForbidden();

        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('transaction_inventory_consumptions', 0);
    }

    public function test_recipe_suggestions_reject_when_ingredient_unit_changed_after_recipe_saved(): void
    {
        $owner = $this->createUser('owner', 'recipe-unit-change@example.com');
        $product = $this->createProduct(['HOT', 'ICED']);
        $ingredient = $this->createIngredient('Gula Unit Recipe');

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}/recipe", [
                'recipes' => [[
                    'ingredient_id' => $ingredient->id,
                    'temperature_key' => 'HOT',
                    'quantity_per_unit' => '1.000',
                ]],
            ])
            ->assertOk();

        $transaction = $this->createReadyPaidTransaction($owner);
        TransactionItem::create([
            'transaction_id' => $transaction->id,
            'product_id' => $product->id,
            'item_type' => 'CATALOG',
            'temperature' => 'HOT',
            'product_name_snapshot' => $product->name,
            'unit_price' => 30000,
            'quantity' => 1,
            'subtotal' => 30000,
            'recipe_snapshot' => [[
                'ingredient_id' => $ingredient->id,
                'ingredient_name_snapshot' => $ingredient->name,
                'temperature_key' => 'HOT',
                'quantity_per_unit' => '1.000',
                'unit_snapshot' => $ingredient->unit,
            ]],
        ]);

        $ingredient->update(['unit' => 'kg']);

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}/inventory-suggestions")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('recipes');

        $this->assertDatabaseHas('product_recipes', [
            'product_id' => $product->id,
            'ingredient_id' => $ingredient->id,
            'unit_snapshot' => 'gram',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'unit' => 'kg',
            'current_stock' => '20.000',
        ]);
        $this->assertDatabaseCount('transaction_inventory_consumptions', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

}
