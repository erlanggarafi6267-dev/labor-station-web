<?php

namespace Tests\Feature;

use App\Models\CashDrawerMovement;
use App\Models\CashierShift;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CashierShiftFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(string $email, array $permissions = [
        'cashier_shift.view',
        'cashier_shift.manage',
    ]): User {
        $role = Role::firstOrCreate(['slug' => 'staff'], ['name' => 'Staff']);

        $user = User::create([
            'name' => 'Cashier ' . $email,
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        foreach ($permissions as $slug) {
            $permission = Permission::firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug]
            );
            $user->permissions()->attach($permission->id);
        }

        return $user;
    }

    private function openShift(User $user, int $openingCash = 10000): CashierShift
    {
        return CashierShift::create([
            'user_id' => $user->id,
            'opened_by' => $user->id,
            'status' => 'OPEN',
            'opening_cash' => $openingCash,
            'opened_at' => now(),
        ]);
    }

    public function test_cashier_can_open_shift_and_read_current_shift(): void
    {
        $cashier = $this->createStaff('shift-open@example.com');

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/cashier-shifts/open', [
                'opening_cash' => 50000,
                'opening_notes' => 'Modal awal laci kas.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'OPEN')
            ->assertJsonPath('data.opening_cash', 50000)
            ->assertJsonPath('data.expected_cash', 50000)
            ->assertJsonPath('data.cashier.id', $cashier->id);

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/cashier-shifts/current')
            ->assertOk()
            ->assertJsonPath('data.opening_cash', 50000);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $cashier->id,
            'action' => 'CASHIER_SHIFT_OPENED',
            'entity_type' => 'CASHIER_SHIFT',
        ]);
    }

    public function test_cashier_cannot_open_a_second_active_shift(): void
    {
        $cashier = $this->createStaff('shift-double-open@example.com');
        $this->openShift($cashier);

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/cashier-shifts/open', [
                'opening_cash' => 20000,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('shift');

        $this->assertDatabaseCount('cashier_shifts', 1);
    }

    public function test_cash_movements_update_expected_cash_and_prevent_negative_drawer(): void
    {
        $cashier = $this->createStaff('shift-movement@example.com');
        $shift = $this->openShift($cashier, 1000);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cashier-shifts/{$shift->id}/movements", [
                'type' => 'IN',
                'amount' => 500,
                'reason' => 'Tambahan uang kecil.',
                'idempotency_key' => '11111111-1111-4111-8111-111111111111',
            ])
            ->assertCreated();

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cashier-shifts/{$shift->id}/movements", [
                'type' => 'OUT',
                'amount' => 1500,
                'reason' => 'Setor kas sementara.',
                'idempotency_key' => '22222222-2222-4222-8222-222222222222',
            ])
            ->assertCreated();

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cashier-shifts/{$shift->id}/movements", [
                'type' => 'OUT',
                'amount' => 1,
                'reason' => 'Tidak boleh membuat saldo negatif.',
                'idempotency_key' => '33333333-3333-4333-8333-333333333333',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/cashier-shifts/current')
            ->assertOk()
            ->assertJsonPath('data.expected_cash', 0);

        $this->assertDatabaseCount('cash_drawer_movements', 2);
    }

    public function test_close_reconciles_opening_cash_payments_movements_and_variance(): void
    {
        $cashier = $this->createStaff('shift-close@example.com');
        $shift = $this->openShift($cashier, 10000);

        $transaction = Transaction::create([
            'invoice_number' => 'LS-SHIFT-' . uniqid(),
            'user_id' => $cashier->id,
            'customer_name' => 'Pelanggan Shift',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'PAID',
            'subtotal' => 15000,
            'discount' => 0,
            'total' => 15000,
        ]);

        Payment::create([
            'transaction_id' => $transaction->id,
            'cashier_shift_id' => $shift->id,
            'verified_by' => $cashier->id,
            'method' => 'CASH',
            'amount' => 15000,
            'cash_received' => 20000,
            'change_amount' => 5000,
            'paid_at' => now(),
        ]);

        CashDrawerMovement::create([
            'cashier_shift_id' => $shift->id,
            'user_id' => $cashier->id,
            'type' => 'IN',
            'amount' => 5000,
            'reason' => 'Modal tambahan.',
            'movement_at' => now(),
        ]);

        CashDrawerMovement::create([
            'cashier_shift_id' => $shift->id,
            'user_id' => $cashier->id,
            'type' => 'OUT',
            'amount' => 3000,
            'reason' => 'Pembelian uang kembalian.',
            'movement_at' => now(),
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cashier-shifts/{$shift->id}/close", [
                'closing_cash' => 26000,
                'closing_notes' => 'Selisih seribu rupiah.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'CLOSED')
            ->assertJsonPath('data.expected_cash', 27000)
            ->assertJsonPath('data.closing_cash', 26000)
            ->assertJsonPath('data.variance', -1000);

        $this->assertDatabaseHas('cashier_shifts', [
            'id' => $shift->id,
            'status' => 'CLOSED',
            'expected_cash' => 27000,
            'closing_cash' => 26000,
            'variance' => -1000,
            'closed_by' => $cashier->id,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $cashier->id,
            'action' => 'CASHIER_SHIFT_CLOSED',
            'entity_id' => $shift->id,
        ]);
    }

    public function test_cash_drawer_movement_is_idempotent_and_rejects_key_reuse(): void
    {
        $cashier = $this->createStaff('shift-idempotency@example.com');
        $shift = $this->openShift($cashier, 1000);
        $payload = [
            'type' => 'IN',
            'amount' => 500,
            'reason' => 'Tambahan kas operasional.',
            'idempotency_key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        ];

        $first = $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cashier-shifts/{$shift->id}/movements", $payload)
            ->assertCreated();
        $movementId = $first->json('data.id');

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cashier-shifts/{$shift->id}/movements", $payload)
            ->assertOk()
            ->assertJsonPath('data.id', $movementId);

        $conflictingPayload = array_merge($payload, ['amount' => 700]);
        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cashier-shifts/{$shift->id}/movements", $conflictingPayload)
            ->assertStatus(409);

        $this->assertDatabaseCount('cash_drawer_movements', 1);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $cashier->id,
            'action' => 'CASH_DRAWER_MOVEMENT_RECORDED',
            'entity_id' => $shift->id,
        ]);
    }

    public function test_cashier_cannot_view_another_cashiers_shift(): void
    {
        $cashierA = $this->createStaff('shift-owner-a@example.com');
        $cashierB = $this->createStaff('shift-owner-b@example.com');
        $this->openShift($cashierA);
        $this->openShift($cashierB);

        $response = $this->actingAs($cashierA, 'sanctum')
            ->getJson('/api/cashier-shifts')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.cashier.id', $cashierA->id);

        $response->assertJsonMissing([
            'id' => $cashierB->id,
            'name' => 'Cashier shift-owner-b@example.com',
        ]);
    }

    public function test_cashier_cannot_resolve_or_mutate_another_users_shift_id(): void
    {
        $cashierA = $this->createStaff('shift-bola-a@example.com');
        $cashierB = $this->createStaff('shift-bola-b@example.com');
        $foreignShift = $this->openShift($cashierB);

        $this->actingAs($cashierA, 'sanctum')
            ->getJson("/api/cashier-shifts/{$foreignShift->id}")
            ->assertNotFound();

        $this->actingAs($cashierA, 'sanctum')
            ->postJson("/api/cashier-shifts/{$foreignShift->id}/close", [
                'closing_cash' => 10000,
            ])
            ->assertNotFound();

        $this->actingAs($cashierA, 'sanctum')
            ->postJson("/api/cashier-shifts/{$foreignShift->id}/movements", [
                'type' => 'IN',
                'amount' => 1000,
                'reason' => 'Percobaan akses shift lain.',
                'idempotency_key' => '44444444-4444-4444-8444-444444444444',
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('cashier_shifts', [
            'id' => $foreignShift->id,
            'status' => 'OPEN',
            'closing_cash' => null,
        ]);
        $this->assertDatabaseCount('cash_drawer_movements', 0);
    }

    public function test_cashier_without_shift_permission_is_forbidden(): void
    {
        $cashier = $this->createStaff('shift-no-permission@example.com', []);

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/cashier-shifts/current')
            ->assertForbidden();

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/cashier-shifts/open', [
                'opening_cash' => 10000,
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('cashier_shifts', 0);
    }

    public function test_closed_shift_cannot_be_closed_or_receive_more_movements(): void
    {
        $cashier = $this->createStaff('shift-closed-immutable@example.com');
        $shift = $this->openShift($cashier, 10000);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cashier-shifts/{$shift->id}/close", [
                'closing_cash' => 10000,
            ])
            ->assertOk();

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cashier-shifts/{$shift->id}/close", [
                'closing_cash' => 10000,
            ])
            ->assertUnprocessable();

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/cashier-shifts/{$shift->id}/movements", [
                'type' => 'IN',
                'amount' => 1000,
                'reason' => 'Terlambat dicatat.',
                'idempotency_key' => '55555555-5555-4555-8555-555555555555',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('cash_drawer_movements', 0);
    }

    public function test_shift_management_permission_implies_view_but_not_the_reverse(): void
    {
        $manager = $this->createStaff(
            'shift-manager-only@example.com',
            ['cashier_shift.manage']
        );
        $viewer = $this->createStaff(
            'shift-viewer-only@example.com',
            ['cashier_shift.view']
        );

        $this->assertTrue($manager->hasPermission('cashier_shift.view'));
        $this->assertTrue($manager->hasPermission('cashier_shift.manage'));
        $this->assertTrue($viewer->hasPermission('cashier_shift.view'));
        $this->assertFalse($viewer->hasPermission('cashier_shift.manage'));

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/cashier-shifts/current')
            ->assertOk()
            ->assertJsonPath('data', null);

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/cashier-shifts/open', [
                'opening_cash' => 10000,
            ])
            ->assertForbidden();
    }

    public function test_guest_cannot_access_cashier_shifts(): void
    {
        $this->getJson('/api/cashier-shifts/current')
            ->assertUnauthorized();

        $this->postJson('/api/cashier-shifts/open', [
            'opening_cash' => 10000,
        ])->assertUnauthorized();
    }
}
