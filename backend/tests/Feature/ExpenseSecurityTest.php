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

class ExpenseSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(
        string $email,
        string $roleName = 'Owner',
        string $roleSlug = 'owner',
        array $permissions = []
    ): User {
        $role = Role::create([
            'name' => $roleName,
            'slug' => $roleSlug,
        ]);

        $user = User::create([
            'name' => 'Expense Test User',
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

    private function createCategory(
        bool $isActive = true
    ): ExpenseCategory {
        return ExpenseCategory::create([
            'name' => 'Kategori Pengeluaran Test',
            'slug' => 'kategori-pengeluaran-test-' . uniqid(),
            'description' => 'Kategori untuk pengujian.',
            'is_active' => $isActive,
        ]);
    }

    private function createExpense(
        User $user,
        ExpenseCategory $category
    ): Expense {
        return Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => $user->id,
            'description' => 'Pengeluaran Test',
            'amount' => 25000,
            'expense_date' => now()->toDateString(),
            'notes' => 'Catatan awal.',
        ]);
    }

    public function test_owner_can_create_expense_and_audit_log(): void
    {
        $owner = $this->createUser(
            'expense-create@example.com'
        );

        $category = $this->createCategory();

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/expenses', [
                'expense_category_id' => $category->id,
                'description' => 'Pembelian bahan baku',
                'amount' => 50000,
                'expense_date' => now()->toDateString(),
                'notes' => 'Pembelian bahan dapur.',
            ]);

        $response->assertCreated();

        $expenseId = $response->json('data.id');

        $this->assertDatabaseHas('expenses', [
            'id' => $expenseId,
            'user_id' => $owner->id,
            'amount' => 50000,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'CREATE_EXPENSE',
            'entity_type' => 'EXPENSE',
            'entity_id' => $expenseId,
        ]);

        $audit = AuditLog::where(
            'entity_id',
            $expenseId
        )->firstOrFail();

        $this->assertSame(
            50000,
            $audit->metadata['after']['amount']
        );
    }

    public function test_owner_can_update_expense_and_audit_before_after(): void
    {
        $owner = $this->createUser(
            'expense-update@example.com'
        );

        $category = $this->createCategory();

        $expense = $this->createExpense(
            $owner,
            $category
        );

        $response = $this->actingAs($owner, 'sanctum')
            ->putJson("/api/expenses/{$expense->id}", [
                'description' => 'Pembelian bahan baku baru',
                'amount' => 75000,
            ]);

        $response->assertOk();

        $this->assertDatabaseHas('expenses', [
            'id' => $expense->id,
            'description' => 'Pembelian bahan baku baru',
            'amount' => 75000,
        ]);

        $audit = AuditLog::where(
            'action',
            'UPDATE_EXPENSE'
        )->where(
            'entity_id',
            $expense->id
        )->firstOrFail();

        $this->assertSame(
            25000,
            $audit->metadata['before']['amount']
        );

        $this->assertSame(
            75000,
            $audit->metadata['after']['amount']
        );
    }

    public function test_owner_can_delete_expense_and_audit_log_is_preserved(): void
    {
        $owner = $this->createUser(
            'expense-delete@example.com'
        );

        $category = $this->createCategory();

        $expense = $this->createExpense(
            $owner,
            $category
        );

        $response = $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/expenses/{$expense->id}");

        $response->assertOk();

        $this->assertDatabaseMissing('expenses', [
            'id' => $expense->id,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'DELETE_EXPENSE',
            'entity_type' => 'EXPENSE',
            'entity_id' => $expense->id,
        ]);

        $audit = AuditLog::where(
            'action',
            'DELETE_EXPENSE'
        )->where(
            'entity_id',
            $expense->id
        )->firstOrFail();

        $this->assertSame(
            25000,
            $audit->metadata['before']['amount']
        );
    }

    public function test_inactive_category_cannot_be_used_for_new_expense(): void
    {
        $owner = $this->createUser(
            'expense-inactive-category@example.com'
        );

        $category = $this->createCategory(false);

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/expenses', [
                'expense_category_id' => $category->id,
                'description' => 'Pengeluaran kategori nonaktif',
                'amount' => 50000,
                'expense_date' => now()->toDateString(),
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseMissing('expenses', [
            'expense_category_id' => $category->id,
        ]);

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'CREATE_EXPENSE',
            'entity_type' => 'EXPENSE',
        ]);
    }

    public function test_inactive_category_cannot_be_selected_during_update(): void
    {
        $owner = $this->createUser(
            'expense-update-category@example.com'
        );

        $activeCategory = $this->createCategory();

        $inactiveCategory = ExpenseCategory::create([
            'name' => 'Kategori Nonaktif',
            'slug' => 'kategori-nonaktif-test',
            'description' => 'Kategori nonaktif.',
            'is_active' => false,
        ]);

        $expense = $this->createExpense(
            $owner,
            $activeCategory
        );

        $response = $this->actingAs($owner, 'sanctum')
            ->putJson("/api/expenses/{$expense->id}", [
                'expense_category_id' => $inactiveCategory->id,
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseHas('expenses', [
            'id' => $expense->id,
            'expense_category_id' => $activeCategory->id,
        ]);
    }

    public function test_expense_amount_must_be_positive(): void
    {
        $owner = $this->createUser(
            'expense-invalid-amount@example.com'
        );

        $category = $this->createCategory();

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/expenses', [
                'expense_category_id' => $category->id,
                'description' => 'Nominal tidak valid',
                'amount' => 0,
                'expense_date' => now()->toDateString(),
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_expense_notes_cannot_exceed_5000_characters(): void
    {
        $owner = $this->createUser(
            'expense-long-notes@example.com'
        );

        $category = $this->createCategory();

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/expenses', [
                'expense_category_id' => $category->id,
                'description' => 'Catatan terlalu panjang',
                'amount' => 10000,
                'expense_date' => now()->toDateString(),
                'notes' => str_repeat('A', 5001),
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_staff_without_expense_permission_cannot_create_expense(): void
    {
        $staff = $this->createUser(
            'expense-no-permission@example.com',
            'Staff',
            'staff'
        );

        $category = $this->createCategory();

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/expenses', [
                'expense_category_id' => $category->id,
                'description' => 'Percobaan tanpa permission',
                'amount' => 10000,
                'expense_date' => now()->toDateString(),
            ]);

        $response->assertForbidden();

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_staff_with_expense_create_permission_can_create_expense(): void
    {
        $staff = $this->createUser(
            'expense-with-permission@example.com',
            'Staff',
            'staff',
            ['expense.create']
        );

        $category = $this->createCategory();

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/expenses', [
                'expense_category_id' => $category->id,
                'description' => 'Pengeluaran oleh staff',
                'amount' => 30000,
                'expense_date' => now()->toDateString(),
            ]);

        $response->assertCreated();

        $this->assertDatabaseHas('expenses', [
            'user_id' => $staff->id,
            'description' => 'Pengeluaran oleh staff',
            'amount' => 30000,
        ]);
    }

    public function test_owner_can_search_expenses_case_insensitively_by_description_and_notes(): void
    {
        $owner = $this->createUser(
            'expense-search@example.com'
        );

        $category = $this->createCategory();

        Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => $owner->id,
            'description' => 'Pembelian BAHAN BAKU',
            'amount' => 42000,
            'expense_date' => now()->toDateString(),
            'notes' => 'Belanja dapur pagi.',
        ]);

        Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => $owner->id,
            'description' => 'Biaya transportasi',
            'amount' => 15000,
            'expense_date' => now()->toDateString(),
            'notes' => 'ONGKOS KIRIM BAHAN',
        ]);

        $descriptionResponse = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/expenses?search=BAHAN%20BAKU');

        $descriptionResponse->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.description', 'Pembelian BAHAN BAKU');

        $notesResponse = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/expenses?search=ONGKOS');

        $notesResponse->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.description', 'Biaya transportasi');
    }

    public function test_guest_cannot_access_expenses(): void
    {
        $response = $this->getJson('/api/expenses');

        $response->assertUnauthorized();
    }

    public function test_expense_controller_rechecks_create_permission_without_middleware(): void
    {
        $staff = $this->createUser(
            'expense-controller-bypass@example.com',
            'Staff',
            'staff'
        );
        $category = $this->createCategory();

        $response = $this->withoutMiddleware(\App\Http\Middleware\EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->postJson('/api/expenses', [
                'expense_category_id' => $category->id,
                'description' => 'Percobaan bypass controller',
                'amount' => 15000,
                'expense_date' => now()->toDateString(),
            ]);

        $response->assertForbidden();
        $this->assertDatabaseCount('expenses', 0);
    }


    public function test_expense_categories_endpoint_returns_only_active_categories(): void
    {
        $owner = $this->createUser(
            'expense-category-list@example.com'
        );

        $activeCategory = $this->createCategory();
        $inactiveCategory = ExpenseCategory::create([
            'name' => 'Kategori Nonaktif',
            'slug' => 'kategori-nonaktif-list-test',
            'description' => 'Tidak boleh ditampilkan.',
            'is_active' => false,
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/expense-categories');

        $response->assertOk()
            ->assertJsonFragment([
                'id' => $activeCategory->id,
                'name' => $activeCategory->name,
                'slug' => $activeCategory->slug,
            ])
            ->assertJsonMissing([
                'id' => $inactiveCategory->id,
            ]);
    }

    public function test_staff_with_expense_create_permission_can_list_categories(): void
    {
        $staff = $this->createUser(
            'expense-category-permitted@example.com',
            'Staff',
            'staff',
            ['expense.create']
        );

        $category = $this->createCategory();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/expense-categories')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $category->id,
                'name' => $category->name,
            ]);
    }

    public function test_staff_without_expense_permissions_cannot_list_categories(): void
    {
        $staff = $this->createUser(
            'expense-category-denied@example.com',
            'Staff',
            'staff'
        );

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/expense-categories')
            ->assertForbidden();
    }

    public function test_guest_cannot_list_expense_categories(): void
    {
        $this->getJson('/api/expense-categories')
            ->assertUnauthorized();
    }


    public function test_expense_endpoints_return_only_allowlisted_fields(): void
    {
        $owner = $this->createUser('expense-payload-allowlist@example.com');
        $category = $this->createCategory();

        $created = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/expenses', [
                'expense_category_id' => $category->id,
                'description' => 'Payload pengeluaran',
                'amount' => 35000,
                'expense_date' => now()->toDateString(),
                'notes' => 'Catatan yang dipertahankan.',
            ]);

        $created->assertCreated()
            ->assertJsonPath('data.user_id', $owner->id)
            ->assertJsonPath('data.category.id', $category->id)
            ->assertJsonPath('data.user.id', $owner->id)
            ->assertJsonMissingPath('data.created_at')
            ->assertJsonMissingPath('data.updated_at')
            ->assertJsonMissingPath('data.user.email');

        $expenseId = $created->json('data.id');

        $listed = $this->getJson('/api/expenses');
        $listed->assertOk()
            ->assertJsonPath('data.data.0.id', $expenseId)
            ->assertJsonMissingPath('data.data.0.created_at')
            ->assertJsonMissingPath('data.data.0.updated_at')
            ->assertJsonMissingPath('data.data.0.user.email');

        $detail = $this->getJson("/api/expenses/{$expenseId}");
        $detail->assertOk()
            ->assertJsonPath('data.id', $expenseId)
            ->assertJsonMissingPath('data.created_at')
            ->assertJsonMissingPath('data.updated_at')
            ->assertJsonMissingPath('data.user.email');

        $updated = $this->putJson("/api/expenses/{$expenseId}", [
            'amount' => 40000,
        ]);
        $updated->assertOk()
            ->assertJsonPath('data.amount', 40000)
            ->assertJsonMissingPath('data.created_at')
            ->assertJsonMissingPath('data.updated_at')
            ->assertJsonMissingPath('data.user.email');
    }


}
