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
        $viewPermission = Permission::create([
            'name' => 'View Expense',
            'slug' => 'expense.view',
        ]);

        $this->actor->permissions()->attach([
            $permission->id,
            $updatePermission->id,
            $viewPermission->id,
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

    public function test_expense_delete_endpoint_voids_record_and_keeps_audit_snapshot(): void
    {
        $this->actor->permissions()->attach(
            Permission::create([
                'name' => 'Void Expense',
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

        $this->deleteJson('/api/expenses/' . $expense->id, [
            'reason' => 'Duplicate entry; corrected by new record.',
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $expense->id)
            ->assertJsonPath('data.void_reason', 'Duplicate entry; corrected by new record.');

        $this->assertDatabaseHas('expenses', [
            'id' => $expense->id,
            'description' => 'Cash expense',
            'amount' => 75000,
            'voided_by' => $this->actor->id,
            'void_reason' => 'Duplicate entry; corrected by new record.',
        ]);
        $this->assertNotNull($expense->fresh()->voided_at);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->actor->id,
            'action' => 'VOID_EXPENSE',
            'entity_type' => 'EXPENSE',
            'entity_id' => $expense->id,
        ]);

        $audit = AuditLog::query()->where('action', 'VOID_EXPENSE')->firstOrFail();
        $this->assertSame('Cash expense', $audit->metadata['before']['description']);
        $this->assertSame('Cash expense', $audit->metadata['after']['description']);
        $this->assertNotNull($audit->metadata['after']['voided_at']);
    }

    public function test_voided_expense_is_hidden_from_active_list_and_cannot_be_updated(): void
    {
        $this->actor->permissions()->attach(
            Permission::create([
                'name' => 'Void Expense',
                'slug' => 'expense.delete',
            ])->id
        );

        $expense = Expense::create([
            'expense_category_id' => $this->category->id,
            'user_id' => $this->actor->id,
            'description' => 'Voided expense',
            'amount' => 42000,
            'expense_date' => '2026-12-08',
        ]);

        $this->deleteJson('/api/expenses/' . $expense->id)->assertOk();

        $this->getJson('/api/expenses')
            ->assertOk()
            ->assertJsonPath('data.total', 0);
        $this->getJson('/api/expenses/' . $expense->id)->assertNotFound();

        $this->putJson('/api/expenses/' . $expense->id, [
            'description' => 'Attempt to rewrite voided record',
        ])->assertNotFound();

        $this->assertSame('Voided expense', $expense->fresh()->description);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_staff_cannot_list_voided_or_all_expenses(): void
    {
        $this->getJson('/api/expenses?status=voided')->assertForbidden();
        $this->getJson('/api/expenses?status=all')->assertForbidden();
    }

    public function test_owner_can_review_voided_expenses_without_restoring_them_to_totals(): void
    {
        $ownerRole = Role::create(['name' => 'Owner', 'slug' => 'owner']);
        $owner = User::factory()->create(['role_id' => $ownerRole->id]);

        $expense = Expense::create([
            'expense_category_id' => $this->category->id,
            'user_id' => $this->actor->id,
            'description' => 'Archived expense',
            'amount' => 90000,
            'expense_date' => '2026-12-08',
        ]);
        $expense->forceFill([
            'voided_at' => now(),
            'voided_by' => $this->actor->id,
            'void_reason' => 'Replaced by corrected record.',
        ])->save();

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/expenses?status=voided')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.description', 'Archived expense')
            ->assertJsonPath('data.data.0.void_reason', 'Replaced by corrected record.');

        $this->getJson('/api/expenses/' . $expense->id)
            ->assertOk()
            ->assertJsonPath('data.description', 'Archived expense');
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


    public function test_expense_responses_expose_only_allowlisted_fields(): void
    {
        $expense = Expense::create([
            'expense_category_id' => $this->category->id,
            'user_id' => $this->actor->id,
            'description' => 'Allowlist verification',
            'amount' => 125000,
            'expense_date' => '2026-12-08',
            'notes' => 'Internal note',
        ]);

        $this->getJson('/api/expenses')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $expense->id)
            ->assertJsonPath('data.data.0.category.id', $this->category->id)
            ->assertJsonPath('data.data.0.user.id', $this->actor->id)
            ->assertJsonMissingPath('data.data.0.user_id')
            ->assertJsonMissingPath('data.data.0.voided_by')
            ->assertJsonMissingPath('data.data.0.void_reason_internal');

        $this->getJson('/api/expenses/' . $expense->id)
            ->assertOk()
            ->assertJsonPath('data.id', $expense->id)
            ->assertJsonPath('data.user.name', $this->actor->name)
            ->assertJsonMissingPath('data.user_id')
            ->assertJsonMissingPath('data.voided_by');
    }

}
