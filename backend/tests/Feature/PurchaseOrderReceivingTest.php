<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Role;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\Supplier;
use App\Models\User;
use App\Support\StockQuantity;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchaseOrderReceivingTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email, array $permissions): User
    {
        $role = Role::firstOrCreate(['slug' => 'staff'], ['name' => 'Staff']);
        $user = User::create([
            'name' => 'Receiving Operator',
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

    private function createSupplier(User $creator): Supplier
    {
        return Supplier::create([
            'name' => 'Supplier Receive ' . Str::upper(Str::random(5)),
            'email' => Str::lower(Str::random(8)) . '@supplier.example',
            'is_active' => true,
            'created_by' => $creator->id,
        ]);
    }

    private function createIngredient(): Ingredient
    {
        return Ingredient::create([
            'name' => 'Ingredient Receive ' . Str::upper(Str::random(5)),
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '2.000',
            'is_active' => true,
        ]);
    }

    private function createApprovedOrder(
        User $manager,
        Supplier $supplier,
        Ingredient $ingredient,
        string $quantity = '10.000',
        string $unitCost = '12500.00'
    ): array {
        $created = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/purchase-orders', [
                'idempotency_key' => (string) Str::uuid(),
                'supplier_id' => $supplier->id,
                'ordered_at' => now()->toDateString(),
                'expected_at' => now()->addDays(3)->toDateString(),
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => $quantity,
                    'unit_cost' => $unitCost,
                ]],
            ])
            ->assertCreated();

        $orderId = $created->json('data.id');
        $itemId = $created->json('data.items.0.id');

        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/purchase-orders/{$orderId}/approve")
            ->assertOk();

        return [
            'order_id' => $orderId,
            'item_id' => $itemId,
        ];
    }

    private function receivePayload(int $orderId, int $itemId, string $quantity, array $overrides = []): array
    {
        return array_merge([
            'idempotency_key' => (string) Str::uuid(),
            'purchase_order_id' => $orderId,
            'supplier_invoice_number' => 'INV-' . Str::upper(Str::random(8)),
            'received_at' => now()->toIso8601String(),
            'items' => [[
                'purchase_order_item_id' => $itemId,
                'quantity' => $quantity,
            ]],
        ], $overrides);
    }

    public function test_partial_receipt_uses_purchase_order_price_and_updates_remaining_quantity(): void
    {
        $operator = $this->createUser('po-receive-partial@example.com', [
            'purchase_order.manage',
            'purchase_order.approve',
            'inventory.stock.manage',
            'inventory.view',
        ]);
        $supplier = $this->createSupplier($operator);
        $ingredient = $this->createIngredient();
        $originalSupplierName = $supplier->name;
        $order = $this->createApprovedOrder($operator, $supplier, $ingredient);
        $supplier->update(['name' => 'Supplier Renamed After PO Approval']);

        $response = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receivePayload(
                $order['order_id'],
                $order['item_id'],
                '4.000'
            ))
            ->assertCreated()
            ->assertJsonPath('data.purchase_order_id', $order['order_id'])
            ->assertJsonPath('data.supplier_name', $originalSupplierName)
            ->assertJsonPath('data.total_amount', '50000.00');

        $receiptId = $response->json('data.id');

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $order['order_id'],
            'status' => 'PARTIALLY_RECEIVED',
        ]);
        $this->assertDatabaseHas('purchase_order_items', [
            'id' => $order['item_id'],
            'received_quantity' => '4.000',
        ]);
        $this->assertDatabaseHas('stock_receipt_items', [
            'stock_receipt_id' => $receiptId,
            'purchase_order_item_id' => $order['item_id'],
            'unit_cost' => '12500.00',
            'line_total' => '50000.00',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '14.000',
        ]);
    }

    public function test_remaining_quantity_uses_exact_milli_units_for_fractional_receipts(): void
    {
        $operator = $this->createUser('po-receive-fractional@example.com', [
            'purchase_order.manage',
            'purchase_order.approve',
            'inventory.stock.manage',
        ]);
        $supplier = $this->createSupplier($operator);
        $ingredient = $this->createIngredient();
        $order = $this->createApprovedOrder($operator, $supplier, $ingredient, '1.001');

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receivePayload(
                $order['order_id'],
                $order['item_id'],
                '0.333'
            ))
            ->assertCreated();

        $this->actingAs($operator, 'sanctum')
            ->getJson("/api/purchase-orders/{$order['order_id']}")
            ->assertOk()
            ->assertJsonPath('data.items.0.ordered_quantity', '1.001')
            ->assertJsonPath('data.items.0.received_quantity', '0.333')
            ->assertJsonPath('data.items.0.remaining_quantity', '0.668');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '10.333',
        ]);
    }

    public function test_final_receipt_completes_order_after_multiple_deliveries(): void
    {
        $operator = $this->createUser('po-receive-complete@example.com', [
            'purchase_order.manage',
            'purchase_order.approve',
            'inventory.stock.manage',
        ]);
        $supplier = $this->createSupplier($operator);
        $ingredient = $this->createIngredient();
        $order = $this->createApprovedOrder($operator, $supplier, $ingredient, '10.000');

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receivePayload(
                $order['order_id'],
                $order['item_id'],
                '4.000'
            ))
            ->assertCreated();

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receivePayload(
                $order['order_id'],
                $order['item_id'],
                '6.000'
            ))
            ->assertCreated();

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $order['order_id'],
            'status' => 'RECEIVED',
        ]);
        $this->assertDatabaseHas('purchase_order_items', [
            'id' => $order['item_id'],
            'received_quantity' => '10.000',
        ]);
        $this->assertDatabaseCount('stock_receipts', 2);
        $this->assertDatabaseCount('stock_receipt_items', 2);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '20.000',
        ]);
    }

    public function test_over_receiving_is_rejected_without_stock_or_order_mutation(): void
    {
        $operator = $this->createUser('po-over-receive@example.com', [
            'purchase_order.manage',
            'purchase_order.approve',
            'inventory.stock.manage',
        ]);
        $supplier = $this->createSupplier($operator);
        $ingredient = $this->createIngredient();
        $order = $this->createApprovedOrder($operator, $supplier, $ingredient, '2.000');

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receivePayload(
                $order['order_id'],
                $order['item_id'],
                '3.000'
            ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.quantity');

        $this->assertDatabaseCount('stock_receipts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('purchase_order_items', [
            'id' => $order['item_id'],
            'received_quantity' => '0.000',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '10.000',
        ]);
    }

    public function test_purchase_order_item_from_another_order_cannot_be_received(): void
    {
        $operator = $this->createUser('po-cross-order@example.com', [
            'purchase_order.manage',
            'purchase_order.approve',
            'inventory.stock.manage',
        ]);
        $supplier = $this->createSupplier($operator);
        $ingredientA = $this->createIngredient();
        $ingredientB = $this->createIngredient();
        $first = $this->createApprovedOrder($operator, $supplier, $ingredientA);
        $second = $this->createApprovedOrder($operator, $supplier, $ingredientB);

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receivePayload(
                $first['order_id'],
                $second['item_id'],
                '1.000'
            ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.purchase_order_item_id');

        $this->assertDatabaseCount('stock_receipts', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredientA->id,
            'current_stock' => '10.000',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredientB->id,
            'current_stock' => '10.000',
        ]);
    }

    public function test_client_cannot_override_purchase_order_unit_cost_or_supplier_identity(): void
    {
        $operator = $this->createUser('po-tamper@example.com', [
            'purchase_order.manage',
            'purchase_order.approve',
            'inventory.stock.manage',
        ]);
        $supplier = $this->createSupplier($operator);
        $ingredient = $this->createIngredient();
        $order = $this->createApprovedOrder($operator, $supplier, $ingredient);

        $payload = $this->receivePayload($order['order_id'], $order['item_id'], '1.000');
        $payload['items'][0]['unit_cost'] = '1.00';

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0');

        $payload = $this->receivePayload($order['order_id'], $order['item_id'], '1.000');
        $payload['supplier_name'] = 'Supplier Palsu';

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('purchase_order_id');

        $this->assertDatabaseCount('stock_receipts', 0);
    }

    public function test_cancelled_purchase_order_cannot_receive_stock(): void
    {
        $operator = $this->createUser('po-cancelled-receive@example.com', [
            'purchase_order.manage',
            'purchase_order.approve',
            'inventory.stock.manage',
        ]);
        $supplier = $this->createSupplier($operator);
        $ingredient = $this->createIngredient();
        $order = $this->createApprovedOrder($operator, $supplier, $ingredient);

        $this->actingAs($operator, 'sanctum')
            ->patchJson("/api/purchase-orders/{$order['order_id']}/cancel")
            ->assertOk();

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receivePayload(
                $order['order_id'],
                $order['item_id'],
                '1.000'
            ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('purchase_order_id');

        $this->assertDatabaseCount('stock_receipts', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '10.000',
        ]);
    }

    public function test_legacy_manual_receipt_idempotency_hash_remains_compatible(): void
    {
        $operator = $this->createUser('legacy-receipt-idempotency@example.com', [
            'inventory.stock.manage',
        ]);
        $ingredient = $this->createIngredient();
        $supplierName = 'Supplier Manual Legacy';
        $receivedAt = now()->toIso8601String();
        $payload = [
            'idempotency_key' => (string) Str::uuid(),
            'supplier_name' => $supplierName,
            'supplier_invoice_number' => null,
            'received_at' => $receivedAt,
            'notes' => null,
            'items' => [[
                'ingredient_id' => $ingredient->id,
                'quantity' => '2.000',
                'unit_cost' => '10000.00',
            ]],
        ];

        $created = $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $payload)
            ->assertCreated();

        $legacyHash = hash('sha256', json_encode([
            'supplier_id' => null,
            'supplier_key' => mb_strtolower($supplierName),
            'supplier_invoice_number' => null,
            'received_at' => Carbon::parse($receivedAt)->toIso8601String(),
            'notes' => null,
            'items' => [[
                'ingredient_id' => $ingredient->id,
                'quantity_milli' => StockQuantity::parse('2.000'),
                'unit_cost_cents' => 1000000,
            ]],
        ], JSON_THROW_ON_ERROR));

        DB::table('stock_receipts')
            ->where('id', $created->json('data.id'))
            ->update(['request_hash' => $legacyHash]);

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $payload)
            ->assertCreated()
            ->assertJsonPath('data.id', $created->json('data.id'));

        $this->assertDatabaseCount('stock_receipts', 1);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '12.000',
        ]);
    }

    public function test_partial_cancellation_keeps_received_quantity_and_blocks_remaining_delivery(): void
    {
        $operator = $this->createUser('po-partial-cancel@example.com', [
            'purchase_order.manage',
            'purchase_order.approve',
            'inventory.stock.manage',
        ]);
        $supplier = $this->createSupplier($operator);
        $ingredient = $this->createIngredient();
        $order = $this->createApprovedOrder($operator, $supplier, $ingredient, '5.000');

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receivePayload(
                $order['order_id'],
                $order['item_id'],
                '2.000'
            ))
            ->assertCreated();

        $this->actingAs($operator, 'sanctum')
            ->patchJson("/api/purchase-orders/{$order['order_id']}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');

        $this->assertDatabaseHas('purchase_order_items', [
            'id' => $order['item_id'],
            'received_quantity' => '2.000',
        ]);

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/inventory/receipts', $this->receivePayload(
                $order['order_id'],
                $order['item_id'],
                '1.000'
            ))
            ->assertUnprocessable();

        $this->assertDatabaseCount('stock_receipts', 1);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '12.000',
        ]);
    }
}
