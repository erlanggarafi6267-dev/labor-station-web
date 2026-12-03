<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Permission;
use App\Models\Refund;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashShiftSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email, array $permissions = [], string $roleSlug = 'staff'): User
    {
        $role = Role::firstOrCreate(
            ['slug' => $roleSlug],
            ['name' => ucfirst($roleSlug)]
        );

        $user = User::create([
            'name' => 'Cash Shift User',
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

    private function openPayload(int $openingCash = 50000, ?string $key = null): array
    {
        return [
            'idempotency_key' => $key ?? (string) Str::uuid(),
            'opening_cash' => $openingCash,
            'opening_notes' => 'Modal awal kasir.',
        ];
    }

    private function createTransaction(User $user, int $amount): Transaction
    {
        return Transaction::create([
            'invoice_number' => 'LS-CASH-' . Str::ulid(),
            'user_id' => $user->id,
            'customer_name' => 'Pelanggan Cash',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'subtotal' => $amount,
            'discount' => 0,
            'total' => $amount,
            'notes' => null,
            'payout_status' => null,
        ]);
    }

    public function test_cashier_can_open_one_shift_and_replay_same_request_idempotently(): void
    {
        $cashier = $this->createUser('cash-shift-open@example.com', [
            'cash_shift.manage',
        ]);
        $payload = $this->openPayload(75000);

        $first = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/cash-shifts/open', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'OPEN')
            ->assertJsonPath('data.opening_cash', '75000')
            ->assertJsonPath('data.expected_cash', '75000');

        $shiftId = $first->json('data.id');

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/cash-shifts/open', $payload)
            ->assertCreated()
            ->assertJsonPath('data.id', $shiftId);

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/cash-shifts/open', $this->openPayload(10000))
            ->assertStatus(409);

        $this->assertDatabaseCount('cash_shifts', 1);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $cashier->id,
            'action' => 'CASH_SHIFT_OPENED',
            'entity_type' => 'CASH_SHIFT',
            'entity_id' => $shiftId,
        ]);
    }

    public function test_cash_shift_idempotency_key_cannot_be_replayed_by_another_cashier(): void
    {
        $firstCashier = $this->createUser('cash-shift-first@example.com', [
            'cash_shift.manage',
        ]);
        $secondCashier = $this->createUser('cash-shift-second@example.com', [
            'cash_shift.manage',
        ]);
        $payload = $this->openPayload(50000);

        $first = $this->actingAs($firstCashier, 'sanctum')
            ->postJson('/api/cash-shifts/open', $payload)
            ->assertCreated();

        $this->actingAs($secondCashier, 'sanctum')
            ->postJson('/api/cash-shifts/open', $payload)
            ->assertStatus(409);

        $this->assertDatabaseCount('cash_shifts', 1);
        $this->assertDatabaseHas('cash_shifts', [
            'id' => $first->json('data.id'),
            'cashier_id' => $firstCashier->id,
        ]);
    }

    public function test_drawer_movements_and_sales_refunds_are_reconciled_atomically_on_close(): void
    {
        $cashier = $this->createUser('cash-shift-reconcile@example.com', [
            'cash_shift.manage',
            'transaction.payment',
            'transaction.refund',
        ]);

        $opened = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/cash-shifts/open', $this->openPayload(50000))
            ->assertCreated();
        $shiftId = $opened->json('data.id');

        $sale = $this->createTransaction($cashier, 15000);
        $sale->payment()->create([
            'verified_by' => $cashier->id,
            'cash_shift_id' => $shiftId,
            'method' => 'CASH',
            'amount' => 15000,
            'cash_received' => 20000,
            'change_amount' => 5000,
            'paid_at' => now(),
        ]);

        $refundTransaction = $this->createTransaction($cashier, 3000);
        $refundTransaction->refund()->create([
            'processed_by' => $cashier->id,
            'cash_shift_id' => $shiftId,
            'amount' => 3000,
            'method' => 'CASH',
            'reason' => 'Refund tunai test.',
            'refunded_at' => now(),
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cash-shifts/{$shiftId}/movements", [
                'idempotency_key' => (string) Str::uuid(),
                'type' => 'IN',
                'amount' => 10000,
                'reason' => 'Tambahan uang kecil.',
            ])
            ->assertCreated();

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cash-shifts/{$shiftId}/movements", [
                'idempotency_key' => (string) Str::uuid(),
                'type' => 'OUT',
                'amount' => 5000,
                'reason' => 'Pembelian kebutuhan kasir.',
            ])
            ->assertCreated();

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/cash-shifts/current')
            ->assertOk()
            ->assertJsonPath('data.cash_sales', '15000')
            ->assertJsonPath('data.cash_refunds', '3000')
            ->assertJsonPath('data.cash_in', '10000')
            ->assertJsonPath('data.cash_out', '5000')
            ->assertJsonPath('data.expected_cash', '67000');

        $closed = $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cash-shifts/{$shiftId}/close", [
                'closing_cash' => 66000,
                'closing_notes' => 'Selisih seribu rupiah.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'CLOSED')
            ->assertJsonPath('data.expected_cash', 67000)
            ->assertJsonPath('data.closing_cash', '66000')
            ->assertJsonPath('data.variance', '-1000');

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cash-shifts/{$shiftId}/close", [
                'closing_cash' => 66000,
                'closing_notes' => 'Selisih seribu rupiah.',
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $closed->json('data.id'));

        $this->assertDatabaseHas('cash_shifts', [
            'id' => $shiftId,
            'status' => 'CLOSED',
            'expected_cash' => 67000,
            'closing_cash' => 66000,
            'variance' => -1000,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $cashier->id,
            'action' => 'CASH_SHIFT_CLOSED',
            'entity_id' => $shiftId,
        ]);
    }

    public function test_cash_out_cannot_exceed_available_drawer_balance(): void
    {
        $cashier = $this->createUser('cash-shift-overdraw@example.com', [
            'cash_shift.manage',
        ]);
        $opened = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/cash-shifts/open', $this->openPayload(1000))
            ->assertCreated();
        $shiftId = $opened->json('data.id');

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cash-shifts/{$shiftId}/movements", [
                'idempotency_key' => (string) Str::uuid(),
                'type' => 'OUT',
                'amount' => 1001,
                'reason' => 'Pengeluaran melebihi saldo.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseHas('cash_shifts', [
            'id' => $shiftId,
            'status' => 'OPEN',
        ]);
    }

    public function test_closed_shift_rejects_additional_cash_movements(): void
    {
        $cashier = $this->createUser('cash-shift-closed-movement@example.com', [
            'cash_shift.manage',
        ]);
        $opened = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/cash-shifts/open', $this->openPayload(1000))
            ->assertCreated();
        $shiftId = $opened->json('data.id');

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cash-shifts/{$shiftId}/close", [
                'closing_cash' => 1000,
            ])
            ->assertOk();

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cash-shifts/{$shiftId}/movements", [
                'idempotency_key' => (string) Str::uuid(),
                'type' => 'IN',
                'amount' => 500,
                'reason' => 'Setelah shift ditutup.',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_cashier_can_only_read_own_shifts_while_owner_can_read_all(): void
    {
        $firstCashier = $this->createUser('cash-shift-owner-a@example.com', [
            'cash_shift.manage',
        ]);
        $secondCashier = $this->createUser('cash-shift-owner-b@example.com', [
            'cash_shift.manage',
        ]);
        $first = $this->actingAs($firstCashier, 'sanctum')
            ->postJson('/api/cash-shifts/open', $this->openPayload(1000))
            ->assertCreated();
        $second = $this->actingAs($secondCashier, 'sanctum')
            ->postJson('/api/cash-shifts/open', $this->openPayload(2000))
            ->assertCreated();

        $this->actingAs($firstCashier, 'sanctum')
            ->getJson('/api/cash-shifts')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $first->json('data.id'));

        $this->actingAs($firstCashier, 'sanctum')
            ->getJson("/api/cash-shifts/{$second->json('data.id')}")
            ->assertForbidden();

        $owner = $this->createUser('cash-shift-owner@example.com', [], 'owner');

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/cash-shifts')
            ->assertOk()
            ->assertJsonPath('data.total', 2);
    }

    public function test_user_without_cash_shift_permission_cannot_open_or_read_shifts(): void
    {
        $user = $this->createUser('cash-shift-no-permission@example.com');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/cash-shifts/open', $this->openPayload())
            ->assertForbidden();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/cash-shifts')
            ->assertForbidden();

        $this->assertDatabaseCount('cash_shifts', 0);
    }

    public function test_cash_shift_manager_permission_includes_read_access(): void
    {
        $cashier = $this->createUser('cash-shift-manage-read@example.com', [
            'cash_shift.manage',
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/cash-shifts/current')
            ->assertOk()
            ->assertJsonPath('data', null);
    }
}
