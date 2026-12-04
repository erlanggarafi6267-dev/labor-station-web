<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockMovementImmutableTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_movements_can_be_appended_but_not_updated_or_deleted_through_eloquent(): void
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $user = User::create([
            'name' => 'Ledger Owner',
            'email' => 'stock-ledger-owner@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        $ingredient = Ingredient::create([
            'name' => 'Ledger Sugar',
            'unit' => 'gram',
            'current_stock' => '5.000',
            'minimum_stock' => '1.000',
            'is_active' => true,
        ]);

        $movement = StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'user_id' => $user->id,
            'type' => 'IN',
            'quantity' => '5.000',
            'stock_before' => '0.000',
            'stock_after' => '5.000',
            'reason' => 'Initial ledger entry',
            'movement_at' => now(),
        ]);

        try {
            $movement->update(['reason' => 'Rewritten history']);
            $this->fail('Stock movement update should be rejected.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Stock movements are immutable.',
                $exception->getMessage()
            );
        }

        try {
            $movement->delete();
            $this->fail('Stock movement deletion should be rejected.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Stock movements are immutable.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseHas('stock_movements', [
            'id' => $movement->id,
            'reason' => 'Initial ledger entry',
            'quantity' => '5.000',
            'stock_before' => '0.000',
            'stock_after' => '5.000',
        ]);
    }
}
