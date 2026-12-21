<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaginationBoundsTest extends TestCase
{
    use RefreshDatabase;

    private function authenticateOwner(): User
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Pagination Bounds Owner',
            'email' => 'pagination-bounds-owner@example.test',
            'password' => 'Strong-Pagination-Password-2026!',
            'role_id' => $role->id,
        ]);

        Sanctum::actingAs($owner);

        return $owner;
    }

    public function test_all_paginated_api_lists_reject_extreme_page_offsets(): void
    {
        $this->authenticateOwner();

        $endpoints = [
            '/api/owner/audit-logs',
            '/api/product-categories',
            '/api/expenses',
            '/api/inventory',
            '/api/inventory/movements',
            '/api/products?sales_channel=OFFLINE',
            '/api/owner/products',
            '/api/transactions',
            '/api/owner/users',
        ];

        foreach ($endpoints as $endpoint) {
            $this->getJson($endpoint . (str_contains($endpoint, '?') ? '&' : '?') . 'page=10001')
                ->assertUnprocessable()
                ->assertJsonValidationErrors('page');
        }
    }

    public function test_expenses_accept_a_bounded_page_size_without_changing_default(): void
    {
        $this->authenticateOwner();

        $this->getJson('/api/expenses?per_page=100')
            ->assertOk()
            ->assertJsonPath('data.per_page', 100);

        $this->getJson('/api/expenses')
            ->assertOk()
            ->assertJsonPath('data.per_page', 15);

        $this->getJson('/api/expenses?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');
    }
}
