<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockOpnameHistoryImmutableTest extends TestCase
{
    use RefreshDatabase;

    private function createDraft(): array
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $user = User::create([
            'name' => 'Opname History Owner',
            'email' => 'opname-history-owner@example.test',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        $ingredient = Ingredient::create([
            'name' => 'Opname History Sugar',
            'unit' => 'gram',
            'current_stock' => '5.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $opname = StockOpname::create([
            'opname_number' => 'OPN-HISTORY-IMMUTABLE',
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('a', 64),
            'status' => 'DRAFT',
            'created_by' => $user->id,
            'notes' => 'Initial draft snapshot',
            'counted_at' => now(),
        ]);

        $item = StockOpnameItem::create([
            'stock_opname_id' => $opname->id,
            'ingredient_id' => $ingredient->id,
            'ingredient_name_snapshot' => $ingredient->name,
            'unit_snapshot' => $ingredient->unit,
            'system_quantity' => '5.000',
            'counted_quantity' => '4.000',
            'difference_quantity' => '-1.000',
        ]);

        return compact('user', 'ingredient', 'opname', 'item');
    }

    public function test_stock_opname_cannot_be_created_directly_in_a_terminal_state(): void
    {
        ['user' => $user] = $this->createDraft();

        try {
            StockOpname::create([
                'opname_number' => 'OPN-HISTORY-INVALID-INSERT',
                'idempotency_key' => (string) Str::uuid(),
                'request_hash' => str_repeat('b', 64),
                'status' => 'FINALIZED',
                'created_by' => $user->id,
                'counted_at' => now(),
                'finalized_at' => now(),
            ]);

            $this->fail('Stock opname must not be created directly in FINALIZED state.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Stock opname records must start as a draft without lifecycle timestamps.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseMissing('stock_opnames', [
            'opname_number' => 'OPN-HISTORY-INVALID-INSERT',
        ]);
    }

    public function test_draft_snapshot_fields_are_immutable_but_finalization_metadata_can_be_written(): void
    {
        ['opname' => $opname, 'item' => $item] = $this->createDraft();

        try {
            $opname->update(['notes' => 'Tampered draft notes']);
            $this->fail('Stock opname draft notes should be immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Stock opname identity and count snapshots are immutable.',
                $exception->getMessage()
            );
        }

        $opname->refresh();

        try {
            $item->update(['counted_quantity' => '4.500']);
            $this->fail('Stock opname counted quantity should be immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Stock opname count snapshots are immutable.',
                $exception->getMessage()
            );
        }

        // Eloquent retains attempted dirty attributes after an event exception.
        $item->refresh();
        $item->update(['difference_quantity' => '-1.000']);

        $opname->update([
            'status' => 'FINALIZED',
            'finalized_at' => now(),
        ]);

        $this->assertDatabaseHas('stock_opnames', [
            'id' => $opname->id,
            'status' => 'FINALIZED',
        ]);
    }

    public function test_finalized_opname_and_items_cannot_be_rewritten_or_deleted(): void
    {
        ['user' => $user, 'ingredient' => $ingredient, 'opname' => $opname, 'item' => $item] = $this->createDraft();

        $movement = StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'user_id' => $user->id,
            'type' => 'ADJUSTMENT',
            'quantity' => '4.000',
            'stock_before' => '5.000',
            'stock_after' => '4.000',
            'reason' => 'Stock opname immutable history test',
            'movement_at' => now(),
        ]);

        // The finalization flow may attach the generated adjustment while the
        // parent is still DRAFT, then transition the parent once.
        $item->update([
            'stock_movement_id' => $movement->id,
            'difference_quantity' => '-1.000',
        ]);
        $opname->update([
            'status' => 'FINALIZED',
            'finalized_at' => now(),
        ]);

        try {
            $item->update(['difference_quantity' => '0.000']);
            $this->fail('Finalized stock opname item should be immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Finalized or cancelled stock opname items are immutable.',
                $exception->getMessage()
            );
        }

        try {
            $item->delete();
            $this->fail('Stock opname items should never be deleted.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Stock opname items cannot be deleted.',
                $exception->getMessage()
            );
        }

        try {
            $opname->update(['notes' => 'Rewritten after finalization']);
            $this->fail('Finalized stock opname should be immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Finalized or cancelled stock opname records are immutable.',
                $exception->getMessage()
            );
        }

        try {
            $opname->delete();
            $this->fail('Stock opname records should never be deleted.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Stock opname records cannot be deleted.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseHas('stock_opname_items', [
            'id' => $item->id,
            'stock_movement_id' => $movement->id,
            'difference_quantity' => '-1.000',
        ]);
    }
}
