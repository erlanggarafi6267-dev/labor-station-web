<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OwnerDashboardStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancelled_orders_are_visible_in_status_counts_but_excluded_from_sales(): void
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Dashboard Owner',
            'email' => 'dashboard-owner@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);

        Sanctum::actingAs($owner);

        Transaction::create([
            'invoice_number' => 'LS-DASH-NEW-001',
            'user_id' => $owner->id,
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
            'subtotal' => 10000,
            'discount' => 0,
            'total' => 10000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Transaction::create([
            'invoice_number' => 'LS-DASH-CANCEL-001',
            'user_id' => $owner->id,
            'sales_channel' => 'OFFLINE',
            'order_status' => 'CANCELLED',
            'payment_status' => 'UNPAID',
            'subtotal' => 20000,
            'discount' => 0,
            'total' => 20000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/owner/dashboard?period=today')
            ->assertOk()
            ->assertJsonPath('sales.offline', 10000)
            ->assertJsonPath('transactions.total', 1)
            ->assertJsonPath('transactions.order_statuses.NEW', 1)
            ->assertJsonPath('transactions.order_statuses.CANCELLED', 1);
    }
}
