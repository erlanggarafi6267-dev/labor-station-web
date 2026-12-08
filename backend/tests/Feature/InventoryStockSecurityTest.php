<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryStockSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private Ingredient $ingredient;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $this->staff = User::factory()->create(['role_id' => $role->id]);

        $permission = Permission::create([
            'name' => 'Manage Stock',
            'slug' => 'inventory.stock.manage',
        ]);
        $this->staff->permissions()->attach($permission->id);

        $this->ingredient = Ingredient::create([
            'name' => 'Coffee Beans',
            'unit' => 'gram',
            'current_stock' => '100.000',
            'minimum_stock' => '10.000',
            'is_active' => true,
        ]);
    }

    public function test_stock_movement_rejects_precision_beyond_database_scale(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', [
                'type' => 'IN',
                'quantity' => '1.2345',
                'reason' => 'Precision boundary test',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertSame('100.000', $this->ingredient->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_stock_movement_rejects_result_that_exceeds_decimal_capacity(): void
    {
        $this->ingredient->update(['current_stock' => '99999999999.500']);

        $this->actingAs($this->staff, 'sanctum')
            ->postJson('/api/inventory/' . $this->ingredient->id . '/movements', [
                'type' => 'IN',
                'quantity' => '0.500',
                'reason' => 'Overflow boundary test',
            ])
            ->assertUnprocessable();

        $this->assertSame('99999999999.500', $this->ingredient->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
