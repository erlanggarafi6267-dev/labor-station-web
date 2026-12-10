<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseAuditSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private ExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $this->actor = User::factory()->create([
            'role_id' => $role->id,
        ]);

        $permission = Permission::create([
            'name' => 'Create Expense',
            'slug' => 'expense.create',
        ]);

        $updatePermission = Permission::create([
            'name' => 'Update Expense',
            'slug' => 'expense.update',
        ]);

        $this->actor->permissions()->attach([
            $permission->id,
            $updatePermission->id,
        ]);

        $this->category = ExpenseCategory::create([
            'name' => 'Operational',
            'slug' => 'operational',
            'is_active' => true,
        ]);

        $this->actingAs($this->actor, 'sanctum');
    }

    public function test_expense_creation_writes_audit_log_atomically(): void
    {
        $response = $this->postJson('/api/expenses', [
            'expense_category_id' => $this->category->id,
            'description' => 'Internet subscription',
            'amount' => 250000,
            'expense_date' => '2026-12-08',
            'notes' => 'Monthly payment',
        ]);

        $response->assertCreated();

        $expense = Expense::query()->firstOrFail();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->actor->id,
            'action' => 'CREATE_EXPENSE',
            'entity_type' => 'EXPENSE',
            'entity_id' => $expense->id,
        ]);

        $this->assertSame(
            'Internet subscription',
            AuditLog::query()->where('action', 'CREATE_EXPENSE')->firstOrFail()
                ->metadata['after']['description']
        );
    }

    public function test_inactive_category_cannot_be_used_to_create_expense(): void
    {
        $this->category->update(['is_active' => false]);

        $response = $this->postJson('/api/expenses', [
            'expense_category_id' => $this->category->id,
            'description' => 'Blocked expense',
            'amount' => 10000,
            'expense_date' => '2026-12-08',
        ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_empty_expense_update_is_rejected_without_audit_mutation(): void
    {
        $expense = Expense::create([
            'expense_category_id' => $this->category->id,
            'user_id' => $this->actor->id,
            'description' => 'Existing expense',
            'amount' => 50000,
            'expense_date' => '2026-12-08',
        ]);

        $this->putJson('/api/expenses/' . $expense->id, [])
            ->assertUnprocessable();

        $this->assertSame('Existing expense', $expense->fresh()->description);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_expense_deletion_records_audit_snapshot_before_delete(): void
    {
        $this->actor->permissions()->attach(
            Permission::create([
                'name' => 'Delete Expense',
                'slug' => 'expense.delete',
            ])->id
        );

        $expense = Expense::create([
            'expense_category_id' => $this->category->id,
            'user_id' => $this->actor->id,
            'description' => 'Cash expense',
            'amount' => 75000,
            'expense_date' => '2026-12-08',
        ]);

        $this->deleteJson('/api/expenses/' . $expense->id)
            ->assertOk();

        $this->assertDatabaseMissing('expenses', ['id' => $expense->id]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->actor->id,
            'action' => 'DELETE_EXPENSE',
            'entity_type' => 'EXPENSE',
            'entity_id' => $expense->id,
        ]);

        $this->assertSame(
            'Cash expense',
            AuditLog::query()->where('action', 'DELETE_EXPENSE')->firstOrFail()
                ->metadata['before']['description']
        );
    }

    public function test_expense_update_records_before_and_after_audit_snapshots(): void
    {
        $expense = Expense::create([
            'expense_category_id' => $this->category->id,
            'user_id' => $this->actor->id,
            'description' => 'Old description',
            'amount' => 50000,
            'expense_date' => '2026-12-08',
            'notes' => 'Old note',
        ]);

        $this->putJson('/api/expenses/' . $expense->id, [
            'description' => 'Updated description',
            'amount' => 65000,
        ])->assertOk();

        $this->assertDatabaseHas('expenses', [
            'id' => $expense->id,
            'description' => 'Updated description',
            'amount' => 65000,
        ]);

        $audit = AuditLog::query()
            ->where('action', 'UPDATE_EXPENSE')
            ->firstOrFail();

        $this->assertSame('Old description', $audit->metadata['before']['description']);
        $this->assertSame(50000, $audit->metadata['before']['amount']);
        $this->assertSame('Updated description', $audit->metadata['after']['description']);
        $this->assertSame(65000, $audit->metadata['after']['amount']);
    }

    public function test_inactive_category_cannot_be_assigned_during_expense_update(): void
    {
        $inactiveCategory = ExpenseCategory::create([
            'name' => 'Archived',
            'slug' => 'archived',
            'is_active' => false,
        ]);

        $expense = Expense::create([
            'expense_category_id' => $this->category->id,
            'user_id' => $this->actor->id,
            'description' => 'Existing expense',
            'amount' => 50000,
            'expense_date' => '2026-12-08',
        ]);

        $this->putJson('/api/expenses/' . $expense->id, [
            'expense_category_id' => $inactiveCategory->id,
        ])->assertUnprocessable();

        $this->assertSame($this->category->id, $expense->fresh()->expense_category_id);
        $this->assertDatabaseCount('audit_logs', 0);
    }


    public function test_future_expense_date_is_rejected_on_creation(): void
    {
        $this->postJson('/api/expenses', [
            'expense_category_id' => $this->category->id,
            'description' => 'Future expense',
            'amount' => 25000,
            'expense_date' => now()->addDay()->toDateString(),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense_date');

        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_future_expense_date_is_rejected_on_update_without_mutation(): void
    {
        $expense = Expense::create([
            'expense_category_id' => $this->category->id,
            'user_id' => $this->actor->id,
            'description' => 'Existing expense',
            'amount' => 50000,
            'expense_date' => now()->toDateString(),
        ]);

        $this->putJson('/api/expenses/' . $expense->id, [
            'expense_date' => now()->addDay()->toDateString(),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense_date');

        $this->assertSame(
            now()->toDateString(),
            $expense->fresh()->expense_date->toDateString()
        );
        $this->assertDatabaseCount('audit_logs', 0);
    }

}
