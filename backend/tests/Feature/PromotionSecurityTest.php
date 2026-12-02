<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Promotion;
use App\Models\PromotionRedemption;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PromotionSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(string $email, array $permissions = []): User
    {
        $role = Role::firstOrCreate(
            ['slug' => 'staff'],
            ['name' => 'Staff']
        );

        $user = User::create([
            'name' => 'Staff Test',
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

    private function createPromotion(
        User $creator,
        array $overrides = []
    ): Promotion {
        return Promotion::create(array_merge([
            'code' => 'SAVE10',
            'name' => 'Diskon Sepuluh Persen',
            'description' => 'Promosi pengujian',
            'discount_type' => 'PERCENTAGE',
            'discount_value' => 10,
            'max_discount' => null,
            'min_order_amount' => 0,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'usage_limit' => null,
            'is_active' => true,
            'created_by' => $creator->id,
        ], $overrides));
    }

    private function transactionPayload(array $overrides = []): array
    {
        return array_merge([
            'sales_channel' => 'OFFLINE',
            'items' => [
                [
                    'item_type' => 'MANUAL',
                    'name' => 'Kopi Susu',
                    'unit_price' => 12000,
                    'quantity' => 1,
                ],
            ],
        ], $overrides);
    }

    private function createPromotionPayload(array $overrides = []): array
    {
        return array_merge([
            'code' => ' promo10 ',
            'name' => 'Diskon Sepuluh Persen',
            'description' => 'Promo awal',
            'discount_type' => 'PERCENTAGE',
            'discount_value' => 10,
            'max_discount' => 5000,
            'min_order_amount' => 10000,
            'starts_at' => now()->subDay()->toIso8601String(),
            'ends_at' => now()->addDay()->toIso8601String(),
            'usage_limit' => 10,
            'is_active' => true,
        ], $overrides);
    }

    public function test_promotion_can_be_created_with_normalized_code_and_viewed(): void
    {
        $manager = $this->createStaff('promotion-manager@example.com', [
            'promotion.manage',
        ]);

        $response = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/promotions', $this->createPromotionPayload())
            ->assertCreated()
            ->assertJsonPath('data.code', 'PROMO10')
            ->assertJsonPath('data.discount_type', 'PERCENTAGE')
            ->assertJsonPath('data.discount_value', 10)
            ->assertJsonPath('data.is_active', true);

        $promotionId = $response->json('data.id');

        $this->assertDatabaseHas('promotions', [
            'id' => $promotionId,
            'code' => 'PROMO10',
            'created_by' => $manager->id,
        ]);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/promotions')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.code', 'PROMO10');
    }

    public function test_promotion_code_is_unique_case_insensitively(): void
    {
        $manager = $this->createStaff('promotion-unique@example.com', [
            'promotion.manage',
        ]);
        $this->createPromotion($manager, ['code' => 'SAVE10']);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/promotions', $this->createPromotionPayload([
                'code' => ' save10 ',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $this->assertDatabaseCount('promotions', 1);
    }

    public function test_percentage_value_and_fixed_discount_cap_are_validated(): void
    {
        $manager = $this->createStaff('promotion-value-validation@example.com', [
            'promotion.manage',
        ]);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/promotions', $this->createPromotionPayload([
                'code' => 'TOOHIGH',
                'discount_value' => 101,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('discount_value');

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/promotions', $this->createPromotionPayload([
                'code' => 'FIXEDCAP',
                'discount_type' => 'FIXED',
                'discount_value' => 2000,
                'max_discount' => 1000,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('max_discount');

        $this->assertDatabaseCount('promotions', 0);
    }

    public function test_partial_promotion_update_does_not_reactivate_inactive_promotion(): void
    {
        $manager = $this->createStaff('promotion-preserve-status@example.com', [
            'promotion.manage',
        ]);
        $promotion = $this->createPromotion($manager, [
            'is_active' => false,
        ]);
        $payload = $this->createPromotionPayload([
            'code' => $promotion->code,
            'name' => $promotion->name,
            'is_active' => false,
        ]);
        unset($payload['is_active']);

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/promotions/{$promotion->id}", $payload)
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('promotions', [
            'id' => $promotion->id,
            'is_active' => false,
        ]);
    }

    public function test_percentage_promotion_is_calculated_by_backend_and_capped(): void
    {
        $cashier = $this->createStaff('promotion-percentage@example.com', [
            'transaction.create',
            'promotion.view',
        ]);
        $this->createPromotion($cashier, [
            'discount_value' => 50,
            'max_discount' => 3000,
            'min_order_amount' => 10000,
        ]);

        $response = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => ' save10 ',
            ]))
            ->assertCreated()
            ->assertJsonPath('data.subtotal', 12000)
            ->assertJsonPath('data.discount', 3000)
            ->assertJsonPath('data.total', 9000)
            ->assertJsonPath('data.promotion_code_snapshot', 'SAVE10');

        $transactionId = $response->json('data.id');

        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'subtotal' => 12000,
            'discount' => 3000,
            'total' => 9000,
            'promotion_code_snapshot' => 'SAVE10',
        ]);

        $this->assertDatabaseHas('promotion_redemptions', [
            'transaction_id' => $transactionId,
            'code_snapshot' => 'SAVE10',
            'discount_amount' => 3000,
            'user_id' => $cashier->id,
        ]);
    }

    public function test_fixed_promotion_applies_exact_amount_without_client_control(): void
    {
        $cashier = $this->createStaff('promotion-fixed@example.com', [
            'transaction.create',
            'promotion.view',
        ]);
        $this->createPromotion($cashier, [
            'discount_type' => 'FIXED',
            'discount_value' => 5000,
            'max_discount' => null,
        ]);

        $response = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => 'SAVE10',
                'discount' => 11999,
            ]))
            ->assertCreated()
            ->assertJsonPath('data.discount', 5000)
            ->assertJsonPath('data.total', 7000);

        $this->assertDatabaseHas('transactions', [
            'id' => $response->json('data.id'),
            'discount' => 5000,
            'total' => 7000,
        ]);
    }

    public function test_client_cannot_apply_discount_without_a_valid_promotion_code(): void
    {
        $cashier = $this->createStaff('promotion-client-discount@example.com', [
            'transaction.create',
        ]);

        $response = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'discount' => 11999,
            ]))
            ->assertCreated()
            ->assertJsonPath('data.subtotal', 12000)
            ->assertJsonPath('data.discount', 0)
            ->assertJsonPath('data.total', 12000);

        $this->assertDatabaseHas('transactions', [
            'id' => $response->json('data.id'),
            'discount' => 0,
            'total' => 12000,
        ]);
    }

    public function test_payment_finalizes_reserved_promotion_redemption(): void
    {
        $cashier = $this->createStaff('promotion-payment@example.com', [
            'transaction.create',
            'transaction.payment',
            'promotion.view',
        ]);
        $this->createPromotion($cashier);

        $transactionResponse = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => 'SAVE10',
            ]))
            ->assertCreated();

        $transactionId = $transactionResponse->json('data.id');

        $this->assertDatabaseHas('promotion_redemptions', [
            'transaction_id' => $transactionId,
            'status' => 'RESERVED',
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transactionId}/payment", [
                'method' => 'CASH',
                'cash_received' => 10800,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('promotion_redemptions', [
            'transaction_id' => $transactionId,
            'status' => 'REDEEMED',
            'reserved_until' => null,
        ]);
    }

    public function test_cancelled_transaction_releases_reserved_promotion_quota(): void
    {
        $cashier = $this->createStaff('promotion-cancel-release@example.com', [
            'transaction.create',
            'promotion.view',
            'transaction.status.update',
        ]);
        $this->createPromotion($cashier, ['usage_limit' => 1]);

        $first = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => 'SAVE10',
            ]))
            ->assertCreated();

        $firstId = $first->json('data.id');

        $this->actingAs($cashier, 'sanctum')
            ->patchJson("/api/transactions/{$firstId}/status", [
                'order_status' => 'CANCELLED',
            ])
            ->assertOk();

        $this->assertDatabaseHas('promotion_redemptions', [
            'transaction_id' => $firstId,
            'status' => 'RELEASED',
        ]);

        $second = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => 'SAVE10',
            ]))
            ->assertCreated();

        $this->assertDatabaseHas('promotion_redemptions', [
            'transaction_id' => $second->json('data.id'),
            'status' => 'RESERVED',
        ]);
    }

    public function test_expired_reservation_does_not_consume_quota_and_payment_rechecks_capacity(): void
    {
        $cashier = $this->createStaff('promotion-expired-reservation@example.com', [
            'transaction.create',
            'transaction.payment',
            'promotion.view',
        ]);
        $this->createPromotion($cashier, ['usage_limit' => 1]);

        $first = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => 'SAVE10',
            ]))
            ->assertCreated();
        $firstId = $first->json('data.id');

        $this->travel(16)->minutes();

        $second = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => 'SAVE10',
            ]))
            ->assertCreated();

        $this->assertDatabaseHas('promotion_redemptions', [
            'transaction_id' => $firstId,
            'status' => 'RESERVED',
        ]);
        $this->assertDatabaseHas('promotion_redemptions', [
            'transaction_id' => $second->json('data.id'),
            'status' => 'RESERVED',
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$firstId}/payment", [
                'method' => 'CASH',
                'cash_received' => 10800,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('promotion_code');

        $this->assertDatabaseHas('promotion_redemptions', [
            'transaction_id' => $firstId,
            'status' => 'RESERVED',
        ]);
    }

    public function test_promotion_cannot_be_redeemed_without_promotion_view_permission(): void
    {
        $creator = $this->createStaff('promotion-owner@example.com', [
            'promotion.manage',
        ]);
        $this->createPromotion($creator);

        $cashier = $this->createStaff('promotion-no-view@example.com', [
            'transaction.create',
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => 'SAVE10',
            ]))
            ->assertForbidden();

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('promotion_redemptions', 0);
    }

    public function test_inactive_expired_and_future_promotions_are_rejected(): void
    {
        $cashier = $this->createStaff('promotion-date-check@example.com', [
            'transaction.create',
            'promotion.view',
        ]);

        $inactive = $this->createPromotion($cashier, [
            'code' => 'INACTIVE',
            'is_active' => false,
        ]);
        $expired = $this->createPromotion($cashier, [
            'code' => 'EXPIRED',
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDay(),
        ]);
        $future = $this->createPromotion($cashier, [
            'code' => 'FUTURE',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
        ]);

        foreach ([$inactive, $expired, $future] as $promotion) {
            $this->actingAs($cashier, 'sanctum')
                ->postJson('/api/transactions', $this->transactionPayload([
                    'promotion_code' => $promotion->code,
                ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('promotion_code');
        }

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_minimum_order_and_usage_limit_are_enforced_atomically(): void
    {
        $cashier = $this->createStaff('promotion-limit@example.com', [
            'transaction.create',
            'promotion.view',
        ]);
        $promotion = $this->createPromotion($cashier, [
            'code' => 'LIMITED',
            'discount_type' => 'FIXED',
            'discount_value' => 1000,
            'min_order_amount' => 15000,
            'usage_limit' => 1,
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => 'LIMITED',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('promotion_code');

        $this->assertDatabaseCount('transactions', 0);

        $promotion->update(['min_order_amount' => 10000]);

        $first = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => 'LIMITED',
            ]))
            ->assertCreated();

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => 'LIMITED',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('promotion_code');

        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('promotion_redemptions', 1);
        $this->assertDatabaseHas('transactions', [
            'id' => $first->json('data.id'),
            'promotion_id' => $promotion->id,
        ]);
    }

    public function test_promotion_cannot_reduce_payable_total_to_zero(): void
    {
        $cashier = $this->createStaff('promotion-zero-total@example.com', [
            'transaction.create',
            'promotion.view',
        ]);
        $this->createPromotion($cashier, [
            'discount_type' => 'FIXED',
            'discount_value' => 12000,
            'max_discount' => null,
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => 'SAVE10',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('promotion_code');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('promotion_redemptions', 0);
    }

    public function test_promotion_can_be_updated_and_deactivated_without_deleting_redemptions(): void
    {
        $manager = $this->createStaff('promotion-update@example.com', [
            'promotion.manage',
        ]);
        $promotion = $this->createPromotion($manager);

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/promotions/{$promotion->id}", $this->createPromotionPayload([
                'code' => 'NEWCODE',
                'name' => 'Promo Baru',
                'discount_type' => 'FIXED',
                'discount_value' => 2000,
                'max_discount' => null,
            ]))
            ->assertOk()
            ->assertJsonPath('data.code', 'NEWCODE')
            ->assertJsonPath('data.discount_type', 'FIXED');

        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/promotions/{$promotion->id}/status", [
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('promotions', [
            'id' => $promotion->id,
            'code' => 'NEWCODE',
            'is_active' => false,
        ]);
    }

    public function test_guest_and_viewer_cannot_manage_promotions(): void
    {
        $this->getJson('/api/promotions')->assertUnauthorized();
        $this->postJson('/api/promotions', $this->createPromotionPayload())
            ->assertUnauthorized();

        $viewer = $this->createStaff('promotion-viewer@example.com', [
            'promotion.view',
        ]);

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/promotions')
            ->assertOk();

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/promotions', $this->createPromotionPayload())
            ->assertForbidden();

        $this->assertDatabaseCount('promotions', 0);
    }

    public function test_promotion_redemption_keeps_code_and_discount_snapshots_after_promotion_edit(): void
    {
        $cashier = $this->createStaff('promotion-snapshot@example.com', [
            'transaction.create',
            'promotion.view',
        ]);
        $manager = $this->createStaff('promotion-snapshot-manager@example.com', [
            'promotion.manage',
        ]);
        $promotion = $this->createPromotion($manager);

        $transactionResponse = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', $this->transactionPayload([
                'promotion_code' => 'SAVE10',
            ]))
            ->assertCreated();

        $transactionId = $transactionResponse->json('data.id');

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/promotions/{$promotion->id}", $this->createPromotionPayload([
                'code' => 'CHANGED',
                'discount_value' => 20,
            ]))
            ->assertOk();

        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'promotion_code_snapshot' => 'SAVE10',
            'discount' => 1200,
            'total' => 10800,
        ]);

        $this->assertDatabaseHas('promotion_redemptions', [
            'transaction_id' => $transactionId,
            'code_snapshot' => 'SAVE10',
            'discount_amount' => 1200,
        ]);
    }
}
