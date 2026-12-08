<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasPermission;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockReceiptFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(
        string $email,
        string $roleSlug = 'staff',
        array $permissions = []
    ): User {
        $role = Role::firstOrCreate(
            ['slug' => $roleSlug],
            ['name' => ucfirst($roleSlug)]
        );

        $user = User::create([
            'name' => 'Stock Receipt Operator',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        foreach ($permissions as $slug) {
            $permission = Permission::firstOrCreate(
                ['slug' => $slug],
                ['name' => ucwords(str_replace('.', ' ', $slug))]
            );

            $user->permissions()->attach($permission->id);
        }

        return $user;
    }

    private function createIngredient(
        string $stock = '5.000',
        bool $active = true
    ): Ingredient {
        return Ingredient::create([
            'name' => 'Bahan Penerimaan ' . uniqid(),
            'unit' => 'gram',
            'current_stock' => $stock,
            'minimum_stock' => '1.000',
            'is_active' => $active,
        ]);
    }

    private function receiptPayload(
        Ingredient $ingredient,
        string $supplier = 'Supplier Kopi Nusantara',
        ?string $invoice = 'INV-2026-001',
        string $quantity = '2.500',
        string $unitCost = '12000.00',
        string $idempotencyKey = ''
    ): array {
        return [
            'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : (string) Str::uuid(),
            'supplier_name' => $supplier,
            'supplier_invoice_number' => $invoice,
            'received_at' => now()->toIso8601String(),
            'notes' => 'Penerimaan stok untuk pengujian.',
            'items' => [
                [
                    'ingredient_id' => $ingredient->id,
                    'quantity' => $quantity,
                    'unit_cost' => $unitCost,
                ],
            ],
        ];
    }

    public function test_staff_with_stock_permission_receives_stock_atomically_with_cost_and_audit_snapshots(): void
    {
        $operator = $this->createUser(
            'stock-receipt-create@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient();

        $response = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receiptPayload($ingredient));

        $response->assertCreated()
            ->assertJsonPath('data.supplier_name', 'Supplier Kopi Nusantara')
            ->assertJsonPath('data.items.0.ingredient_name', $ingredient->name)
            ->assertJsonPath('data.items.0.quantity', '2.500')
            ->assertJsonPath('data.items.0.unit_cost', '12000.00')
            ->assertJsonMissingPath('data.received_by.email');

        $receiptId = $response->json('data.id');

        $this->assertDatabaseHas('stock_receipts', [
            'id' => $receiptId,
            'received_by' => $operator->id,
            'supplier_key' => 'supplier kopi nusantara',
            'supplier_invoice_number' => 'INV-2026-001',
            'total_amount' => '30000.00',
        ]);

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '7.500',
        ]);

        $this->assertDatabaseHas('stock_receipt_items', [
            'stock_receipt_id' => $receiptId,
            'ingredient_id' => $ingredient->id,
            'quantity' => '2.500',
            'unit_cost' => '12000.00',
            'line_total' => '30000.00',
        ]);

        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingredient->id,
            'user_id' => $operator->id,
            'type' => 'IN',
            'quantity' => '2.500',
            'stock_before' => '5.000',
            'stock_after' => '7.500',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $operator->id,
            'action' => 'RECEIVE_STOCK',
            'entity_type' => 'STOCK_RECEIPT',
            'entity_id' => $receiptId,
        ]);

        $this->assertSame(1, StockReceipt::query()->count());
        $this->assertSame(1, StockReceiptItem::query()->count());
        $this->assertSame(1, StockMovement::query()->where('ingredient_id', $ingredient->id)->count());
    }

    public function test_repeated_request_with_same_idempotency_key_returns_original_receipt_without_duplicate_stock(): void
    {
        $operator = $this->createUser(
            'stock-receipt-idempotent@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient();
        $payload = $this->receiptPayload(
            $ingredient,
            'Supplier Tanpa Faktur',
            null
        );

        $first = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $payload);
        $first->assertCreated();

        $second = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $payload);
        $second->assertCreated()
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertSame(1, StockReceipt::query()->count());
        $this->assertSame(1, StockReceiptItem::query()->count());
        $this->assertSame(1, StockMovement::query()->where('ingredient_id', $ingredient->id)->count());
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '7.500',
        ]);
    }

    public function test_receipt_rejects_malformed_existing_cost_basis_without_changing_stock(): void
    {
        if (\Illuminate\Support\Facades\DB::getDriverName() === 'pgsql') {
            $this->markTestSkipped('Malformed DECIMAL values cannot be stored by PostgreSQL.');
        }

        $operator = $this->createUser(
            'stock-receipt-corrupt-cost@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient();

        \Illuminate\Support\Facades\DB::table('ingredients')
            ->where('id', $ingredient->id)
            ->update([
                'average_unit_cost' => 'not-a-money-value',
            ]);

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receiptPayload($ingredient))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '5.000',
            'average_unit_cost' => 'not-a-money-value',
        ]);
        $this->assertDatabaseCount('stock_receipts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_idempotency_key_cannot_replay_another_operators_receipt(): void
    {
        $firstOperator = $this->createUser(
            'stock-receipt-idempotency-first-actor@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $secondOperator = $this->createUser(
            'stock-receipt-idempotency-second-actor@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient();
        $payload = $this->receiptPayload(
            $ingredient,
            'Supplier Idempotency Actor',
            null
        );

        $this->actingAs($firstOperator, 'sanctum')
            ->postJson('/api/inventory/receipts', $payload)
            ->assertCreated();

        $this->actingAs($secondOperator, 'sanctum')
            ->postJson('/api/inventory/receipts', $payload)
            ->assertStatus(409);

        $this->assertDatabaseCount('stock_receipts', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('stock_receipts', [
            'received_by' => $firstOperator->id,
            'idempotency_key' => $payload['idempotency_key'],
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '7.500',
        ]);
    }

    public function test_idempotency_key_cannot_be_reused_with_a_different_receipt_payload(): void
    {
        $operator = $this->createUser(
            'stock-receipt-idempotency-conflict@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient();
        $payload = $this->receiptPayload(
            $ingredient,
            'Supplier Tanpa Faktur',
            null
        );

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $payload)
            ->assertCreated();

        $conflictingPayload = $payload;
        $conflictingPayload['items'][0]['quantity'] = '3.500';

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $conflictingPayload)
            ->assertStatus(409);

        $this->assertSame(1, StockReceipt::query()->count());
        $this->assertSame(1, StockMovement::query()->where('ingredient_id', $ingredient->id)->count());
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '7.500',
        ]);
    }

    public function test_receipt_requires_authentication_and_stock_permission(): void
    {
        $ingredient = $this->createIngredient();

        $this->postJson('/api/inventory/receipts', $this->receiptPayload($ingredient))
            ->assertUnauthorized();

        $staff = $this->createUser('stock-receipt-denied@example.com');

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receiptPayload($ingredient))
            ->assertForbidden();

        $this->assertSame(0, StockReceipt::query()->count());
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '5.000',
        ]);
    }

    public function test_user_without_stock_permission_is_rejected_before_ingredient_validation(): void
    {
        $staff = $this->createUser('stock-receipt-invalid-payload@example.com');
        $response = $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->postJson('/api/inventory/receipts', [
                'supplier_name' => 'Attempted Supplier',
                'received_at' => now()->toIso8601String(),
                'items' => [[
                    'ingredient_id' => 99999999,
                    'quantity' => '1.000',
                    'unit_cost' => '100.00',
                ]],
            ]);

        $response->assertForbidden();
        $this->assertDatabaseCount('stock_receipts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_duplicate_supplier_invoice_is_rejected_without_second_stock_increase(): void
    {
        $operator = $this->createUser(
            'stock-receipt-duplicate@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient();

        $first = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receiptPayload($ingredient));

        $first->assertCreated();

        $second = $this->actingAs($operator, 'sanctum')
            ->postJson(
                '/api/inventory/receipts',
                $this->receiptPayload(
                    $ingredient,
                    '  SUPPLIER KOPI NUSANTARA  ',
                    'inv-2026-001',
                    '4.000',
                    '15000.00'
                )
            );

        $second->assertUnprocessable()
            ->assertJsonValidationErrors('supplier_invoice_number');

        $this->assertSame(1, StockReceipt::query()->count());
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '7.500',
        ]);
        $this->assertSame(1, StockMovement::query()->where('ingredient_id', $ingredient->id)->count());
    }

    public function test_invoice_duplicate_check_handles_legacy_mixed_case_rows(): void
    {
        $operator = $this->createUser(
            'stock-receipt-legacy-invoice@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient();

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receiptPayload(
                $ingredient,
                'Supplier Legacy Case',
                'INV-LEGACY-CASE'
            ))
            ->assertCreated();

        // Simulate a historical row written before invoice normalization shipped.
        DB::table('stock_receipts')
            ->where('id', StockReceipt::query()->value('id'))
            ->update(['supplier_invoice_number' => 'inv-legacy-case']);

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receiptPayload(
                $ingredient,
                'SUPPLIER LEGACY CASE',
                'INV-LEGACY-CASE',
                '1.000',
                '12000.00'
            ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('supplier_invoice_number');

        $this->assertDatabaseCount('stock_receipts', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '7.500',
        ]);
    }

    public function test_blank_supplier_name_is_rejected_after_trimming(): void
    {
        $operator = $this->createUser(
            'stock-receipt-blank-supplier@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient();
        $payload = $this->receiptPayload($ingredient, '   ', null);

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('supplier_name');

        $this->assertDatabaseCount('stock_receipts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '5.000',
        ]);
    }

    public function test_inactive_ingredient_cannot_be_received(): void
    {
        $operator = $this->createUser(
            'stock-receipt-inactive@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient('5.000', false);

        $response = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receiptPayload($ingredient));

        $response->assertUnprocessable();

        $this->assertSame(0, StockReceipt::query()->count());
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '5.000',
        ]);
    }

    public function test_stock_capacity_failure_rolls_back_receipt_items_movements_and_audit(): void
    {
        $operator = $this->createUser(
            'stock-receipt-overflow@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient('99999999999.999');

        $response = $this->actingAs($operator, 'sanctum')
            ->postJson(
                '/api/inventory/receipts',
                $this->receiptPayload($ingredient, 'Supplier Overflow', 'INV-OVERFLOW', '0.001', '1.00')
            );

        $response->assertUnprocessable();

        $this->assertSame(0, StockReceipt::query()->count());
        $this->assertSame(0, StockReceiptItem::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'RECEIVE_STOCK',
            'entity_type' => 'STOCK_RECEIPT',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '99999999999.999',
        ]);
    }

    public function test_invalid_quantity_or_money_precision_is_rejected_before_writes(): void
    {
        $operator = $this->createUser(
            'stock-receipt-validation@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient();

        $invalidQuantity = $this->receiptPayload($ingredient, 'Supplier A', 'INV-A', '1.0001');
        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $invalidQuantity)
            ->assertUnprocessable();

        $invalidMoney = $this->receiptPayload($ingredient, 'Supplier B', 'INV-B', '1.000', '1000000000000.00');
        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $invalidMoney)
            ->assertUnprocessable();

        $this->assertSame(0, StockReceipt::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '5.000',
        ]);
    }

    public function test_stock_receipt_history_requires_inventory_view_and_returns_allowlisted_details(): void
    {
        $operator = $this->createUser(
            'stock-receipt-history-create@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $viewer = $this->createUser(
            'stock-receipt-history-view@example.com',
            'staff',
            ['inventory.view']
        );
        $ingredient = $this->createIngredient();

        $created = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receiptPayload($ingredient))
            ->assertCreated();

        $receiptId = $created->json('data.id');

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/inventory/receipts')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $receiptId)
            ->assertJsonMissingPath('data.data.0.supplier_key')
            ->assertJsonMissingPath('data.data.0.total_amount');

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/inventory/receipts/' . $receiptId)
            ->assertOk()
            ->assertJsonPath('data.items.0.ingredient_name', $ingredient->name)
            ->assertJsonMissingPath('data.total_amount')
            ->assertJsonMissingPath('data.items.0.unit_cost')
            ->assertJsonMissingPath('data.items.0.line_total')
            ->assertJsonMissingPath('data.items.0.stock_movement.user.email');
    }

    public function test_receipt_updates_weighted_average_cost_when_existing_cost_basis_is_known(): void
    {
        $operator = $this->createUser(
            'stock-receipt-weighted-cost@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient('5.000');
        $ingredient->update(['average_unit_cost' => '100.00']);

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receiptPayload(
                $ingredient,
                'Supplier Cost Weighted',
                'INV-WEIGHTED-001',
                '2.500',
                '12000.00'
            ))
            ->assertCreated();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '7.500',
            'average_unit_cost' => '4066.67',
        ]);
    }

    public function test_receipt_does_not_invent_cost_basis_for_existing_unvalued_opening_stock(): void
    {
        $operator = $this->createUser(
            'stock-receipt-unknown-cost@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient('5.000');

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receiptPayload(
                $ingredient,
                'Supplier Cost Unknown',
                'INV-UNKNOWN-001',
                '2.500',
                '12000.00'
            ))
            ->assertCreated();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '7.500',
            'average_unit_cost' => null,
        ]);
    }


    public function test_receipt_cost_fields_are_hidden_when_cached_owner_role_is_stale_after_demotion(): void
    {
        $operator = $this->createUser(
            'receipt-stale-owner-role@example.com',
            'staff',
            ['inventory.stock.manage']
        );
        $ingredient = $this->createIngredient();

        $created = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receiptPayload($ingredient))
            ->assertCreated();
        $receiptId = $created->json('data.id');

        $staffRole = Role::firstOrCreate(['slug' => 'staff'], ['name' => 'Staff']);
        $ownerRole = Role::firstOrCreate(['slug' => 'owner'], ['name' => 'Owner']);
        $operator->update(['role_id' => $staffRole->id]);
        $viewPermission = Permission::firstOrCreate(
            ['slug' => 'inventory.view'],
            ['name' => 'Inventory View']
        );
        $operator->permissions()->sync([$viewPermission->id]);
        $operator->setRelation('role', $ownerRole);

        $this->actingAs($operator, 'sanctum')
            ->getJson("/api/inventory/receipts/{$receiptId}")
            ->assertOk()
            ->assertJsonMissingPath('data.total_amount')
            ->assertJsonMissingPath('data.items.0.unit_cost')
            ->assertJsonMissingPath('data.items.0.line_total');
    }

}
