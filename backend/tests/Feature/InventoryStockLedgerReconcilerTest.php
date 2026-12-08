<?php

namespace Tests\\Feature;

use App\\Models\\Ingredient;
use App\\Models\\Role;
use App\\Models\\StockMovement;
use App\\Models\\User;
use App\\Support\\InventoryStockLedgerReconciler;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Tests\\TestCase;

class InventoryStockLedgerReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private function createLedgerUser(): User
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        return User::create([
            'name' => 'Ledger Audit Owner',
            'email' => 'ledger-audit-owner@example.test',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    private function addMovement(
        Ingredient $ingredient,
        User $user,
        string $type,
        string $quantity,
        string $before,
        string $after,
        string $movementAt
    ): StockMovement {
        return StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'user_id' => $user->id,
            'type' => $type,
            'quantity' => $quantity,
            'stock_before' => $before,
            'stock_after' => $after,
            'reason' => 'Ledger reconciliation test',
            'movement_at' => $movementAt,
        ]);
    }

    public function test_reconciliation_uses_append_order_not_backdated_movement_time(): void
    {
        $user = $this->createLedgerUser();
        $ingredient = Ingredient::create([
            'name' => 'Ledger Ordered Sugar',
            'unit' => 'gram',
            'current_stock' => '8.500',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        // The second row has an earlier business date but was appended later.
        $this->addMovement(
            $ingredient,
            $user,
            'IN',
            '5.000',
            '0.000',
            '5.000',
            '2026-12-08 10:00:00'
        );
        $this->addMovement(
            $ingredient,
            $user,
            'OUT',
            '2.000',
            '5.000',
            '3.000',
            '2026-12-01 09:00:00'
        );
        $this->addMovement(
            $ingredient,
            $user,
            'IN',
            '5.500',
            '3.000',
            '8.500',
            '2026-12-08 11:00:00'
        );

        $report = app(InventoryStockLedgerReconciler::class)->reconcile();

        $this->assertSame(1, $report['tracked_ingredients']);
        $this->assertSame(3, $report['movements_checked']);
        $this->assertSame(0, $report['chain_breaks']);
        $this->assertSame(0, $report['current_stock_mismatches']);
        $this->assertSame(0, $report['invalid_movements']);
        $this->assertSame([], $report['issues']);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '8.500',
        ]);
    }

    public function test_reconciliation_reports_chain_break_and_current_balance_mismatch(): void
    {
        $user = $this->createLedgerUser();
        $ingredient = Ingredient::create([
            'name' => 'Ledger Mismatch Flour',
            'unit' => 'gram',
            'current_stock' => '6.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $this->addMovement(
            $ingredient,
            $user,
            'IN',
            '10.000',
            '0.000',
            '10.000',
            '2026-12-08 10:00:00'
        );
        $this->addMovement(
            $ingredient,
            $user,
            'OUT',
            '2.000',
            '11.000',
            '9.000',
            '2026-12-08 11:00:00'
        );

        $report = app(InventoryStockLedgerReconciler::class)->reconcile();

        $this->assertSame(1, $report['chain_breaks']);
        $this->assertSame(1, $report['current_stock_mismatches']);
        $this->assertSame(0, $report['invalid_movements']);
        $this->assertContains(
            'MOVEMENT_CHAIN_BREAK',
            array_column($report['issues'], 'code')
        );
        $this->assertContains(
            'CURRENT_STOCK_MISMATCH',
            array_column($report['issues'], 'code')
        );
        // The audit must not silently repair a discrepancy.
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '6.000',
        ]);
    }

    public function test_reconciliation_detects_invalid_movement_arithmetic(): void
    {
        $user = $this->createLedgerUser();
        $ingredient = Ingredient::create([
            'name' => 'Ledger Arithmetic Coffee',
            'unit' => 'gram',
            'current_stock' => '9.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $this->addMovement(
            $ingredient,
            $user,
            'IN',
            '5.000',
            '0.000',
            '9.000',
            '2026-12-08 10:00:00'
        );

        $report = app(InventoryStockLedgerReconciler::class)->reconcile();

        $this->assertSame(1, $report['invalid_movements']);
        $this->assertContains(
            'INVALID_MOVEMENT_ARITHMETIC',
            array_column($report['issues'], 'code')
        );
    }

    public function test_nonzero_balance_without_movement_history_is_reported_as_untracked_not_repaired(): void
    {
        $ingredient = Ingredient::create([
            'name' => 'Legacy Opening Balance Milk',
            'unit' => 'ml',
            'current_stock' => '12.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $report = app(InventoryStockLedgerReconciler::class)->reconcile();

        $this->assertSame(1, $report['untracked_ingredients']);
        $this->assertSame(0, $report['chain_breaks']);
        $this->assertSame(0, $report['current_stock_mismatches']);
        $this->assertContains(
            'UNTRACKED_OPENING_BALANCE',
            array_column($report['issues'], 'code')
        );
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '12.000',
        ]);
    }

    public function test_console_command_exits_with_failure_when_ledger_is_inconsistent(): void
    {
        $user = $this->createLedgerUser();
        $ingredient = Ingredient::create([
            'name' => 'Ledger Command Mismatch',
            'unit' => 'gram',
            'current_stock' => '4.000',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $this->addMovement(
            $ingredient,
            $user,
            'IN',
            '5.000',
            '0.000',
            '5.000',
            '2026-12-08 10:00:00'
        );

        $this->artisan('inventory:reconcile-stock-ledger')
            ->expectsOutputToContain('Selisih saldo akhir: 1')
            ->expectsOutputToContain('Tidak ada saldo yang diubah.')
            ->assertExitCode(1);
    }
}
