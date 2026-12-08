<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchaseOrderHistoryImmutableTest extends TestCase
{
    use RefreshDatabase;

    private function createDraftOrder(): array
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $user = User::create([
            'name' => 'Purchase Order Audit Owner',
            'email' => 'po-history-owner@example.test',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        $supplier = Supplier::create([
            'name' => 'Purchase Order History Supplier',
            'email' => 'po-history-supplier@example.test',
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        $ingredient = Ingredient::create([
            'name' => 'Purchase Order History Ingredient',
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $order = PurchaseOrder::create([
            'po_number' => 'PO-HISTORY-IMMUTABLE-001',
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('a', 64),
            'supplier_id' => $supplier->id,
            'status' => 'DRAFT',
            'ordered_at' => now()->toDateString(),
            'expected_at' => now()->addDays(3)->toDateString(),
            'subtotal' => '62500.00',
            'notes' => 'Draft purchase order snapshot',
            'created_by' => $user->id,
        ]);

        $item = PurchaseOrderItem::create([
            'purchase_order_id' => $order->id,
            'ingredient_id' => $ingredient->id,
            'ingredient_name_snapshot' => $ingredient->name,
            'unit_snapshot' => $ingredient->unit,
            'ordered_quantity' => '5.000',
            'received_quantity' => '0.000',
            'unit_cost' => '12500.00',
            'line_total' => '62500.00',
        ]);

        return compact('user', 'supplier', 'ingredient', 'order', 'item');
    }

    public function test_draft_order_remains_editable_but_identity_and_lifecycle_fields_are_protected(): void
    {
        ['user' => $user, 'ingredient' => $ingredient, 'order' => $order, 'item' => $item] = $this->createDraftOrder();

        $order->update([
            'notes' => 'Updated while still a draft',
            'expected_at' => now()->addDays(5)->toDateString(),
        ]);

        $this->assertSame('Updated while still a draft', $order->fresh()->notes);

        $item->delete();
        $this->assertDatabaseMissing('purchase_order_items', ['id' => $item->id]);

        $replacement = PurchaseOrderItem::create([
            'purchase_order_id' => $order->id,
            'ingredient_id' => $ingredient->id,
            'ingredient_name_snapshot' => $ingredient->name,
            'unit_snapshot' => $ingredient->unit,
            'ordered_quantity' => '6.000',
            'received_quantity' => '0.000',
            'unit_cost' => '11000.00',
            'line_total' => '66000.00',
        ]);

        $this->assertDatabaseHas('purchase_order_items', [
            'id' => $replacement->id,
            'ordered_quantity' => '6.000',
        ]);

        try {
            $order->update(['approved_by' => $user->id]);
            $this->fail('A draft purchase order must not accept approval metadata without an approval transition.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Draft purchase order identity and lifecycle metadata are immutable.',
                $exception->getMessage()
            );
        }

        $order->refresh();
        $this->assertNull($order->approved_by);
        $this->assertSame('DRAFT', $order->status);
    }

    public function test_approved_order_snapshots_are_immutable_and_received_quantity_only_increases(): void
    {
        ['user' => $user, 'order' => $order, 'item' => $item] = $this->createDraftOrder();

        $order->update([
            'status' => 'APPROVED',
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        try {
            $order->update(['notes' => 'Tampered after approval']);
            $this->fail('Approved purchase order header snapshots must be immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Approved purchase order snapshots are immutable outside the receiving and cancellation lifecycle.',
                $exception->getMessage()
            );
        }

        $order->refresh();

        try {
            $item->update(['unit_cost' => '1.00']);
            $this->fail('Approved purchase order line snapshots must be immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Purchase order line snapshots are immutable and received quantity cannot decrease.',
                $exception->getMessage()
            );
        }

        $item->refresh();
        $item->update(['received_quantity' => '2.000']);
        $order->update(['status' => 'PARTIALLY_RECEIVED']);
        $this->assertSame('2.000', $item->fresh()->received_quantity);

        try {
            $item->update(['received_quantity' => '1.000']);
            $this->fail('Received quantity must never decrease.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Purchase order line snapshots are immutable and received quantity cannot decrease.',
                $exception->getMessage()
            );
        }

        $item->refresh();
        $this->assertSame('2.000', $item->received_quantity);
    }

    public function test_purchase_order_cannot_be_created_in_an_approved_or_terminal_state(): void
    {
        ['user' => $user, 'supplier' => $supplier] = $this->createDraftOrder();

        try {
            PurchaseOrder::create([
                'po_number' => 'PO-HISTORY-INVALID-STATE',
                'idempotency_key' => (string) Str::uuid(),
                'request_hash' => str_repeat('b', 64),
                'supplier_id' => $supplier->id,
                'status' => 'APPROVED',
                'ordered_at' => now()->toDateString(),
                'subtotal' => '1000.00',
                'created_by' => $user->id,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            $this->fail('Purchase order must not be created directly in APPROVED state.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Purchase order records must start as a draft without lifecycle metadata.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseMissing('purchase_orders', [
            'po_number' => 'PO-HISTORY-INVALID-STATE',
        ]);
    }

    public function test_purchase_order_receipt_status_must_match_item_quantities(): void
    {
        ['user' => $user, 'order' => $order, 'item' => $item] = $this->createDraftOrder();

        $order->update([
            'status' => 'APPROVED',
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        try {
            $order->update(['status' => 'PARTIALLY_RECEIVED']);
            $this->fail('A purchase order without received quantities must not become PARTIALLY_RECEIVED.');
        } catch (\\LogicException $exception) {
            $this->assertSame(
                'Partially received purchase order must contain received and outstanding quantities.',
                $exception->getMessage()
            );
        }

        $order->refresh();

        try {
            $order->update(['status' => 'RECEIVED']);
            $this->fail('A purchase order with outstanding quantities must not become RECEIVED.');
        } catch (\\LogicException $exception) {
            $this->assertSame(
                'Received purchase order must have every item fully received.',
                $exception->getMessage()
            );
        }

        $order->refresh();
        $item->update(['received_quantity' => '2.000']);
        $order->update(['status' => 'PARTIALLY_RECEIVED']);
        $this->assertSame('PARTIALLY_RECEIVED', $order->fresh()->status);

        $item->refresh();
        $item->update(['received_quantity' => '5.000']);
        $order->update(['status' => 'RECEIVED']);

        $this->assertSame('RECEIVED', $order->fresh()->status);
        $this->assertSame('5.000', $item->fresh()->received_quantity);
    }

    public function test_purchase_order_items_must_start_with_zero_received_quantity(): void
    {
        ['ingredient' => $ingredient, 'order' => $order] = $this->createDraftOrder();

        try {
            PurchaseOrderItem::create([
                'purchase_order_id' => $order->id,
                'ingredient_id' => $ingredient->id,
                'ingredient_name_snapshot' => $ingredient->name,
                'unit_snapshot' => $ingredient->unit,
                'ordered_quantity' => '5.000',
                'received_quantity' => '1.000',
                'unit_cost' => '12500.00',
                'line_total' => '62500.00',
            ]);

            $this->fail('A draft purchase order line must not start with received quantity.');
        } catch (\\LogicException $exception) {
            $this->assertSame(
                'Purchase order lines must start with zero received quantity.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            1,
            PurchaseOrderItem::query()
                ->where('purchase_order_id', $order->id)
                ->count()
        );
    }

    public function test_partially_received_order_can_be_cancelled_but_terminal_history_cannot_change(): void
    {
        ['user' => $user, 'order' => $order, 'item' => $item] = $this->createDraftOrder();

        $order->update([
            'status' => 'APPROVED',
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);
        $item->update(['received_quantity' => '2.000']);
        $order->update(['status' => 'PARTIALLY_RECEIVED']);

        $order->update([
            'status' => 'CANCELLED',
            'cancelled_by' => $user->id,
            'cancelled_at' => now(),
        ]);

        try {
            $order->update(['notes' => 'Rewritten after cancellation']);
            $this->fail('Cancelled purchase order history must be immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Received or cancelled purchase order records are immutable.',
                $exception->getMessage()
            );
        }

        $order->refresh();

        try {
            $item->update(['received_quantity' => '3.000']);
            $this->fail('Cancelled purchase order line must be immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Purchase order line items are immutable outside approved receiving.',
                $exception->getMessage()
            );
        }

        $item->refresh();

        try {
            $item->delete();
            $this->fail('Cancelled purchase order line must not be deleted.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Approved or received purchase order line items cannot be deleted.',
                $exception->getMessage()
            );
        }

        try {
            $order->delete();
            $this->fail('Purchase order records must never be deleted.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Purchase order records cannot be deleted.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $order->id,
            'status' => 'CANCELLED',
            'cancelled_by' => $user->id,
        ]);
        $this->assertDatabaseHas('purchase_order_items', [
            'id' => $item->id,
            'received_quantity' => '2.000',
        ]);
    }
}
