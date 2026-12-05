<?php

namespace Tests\Feature;

use App\Models\ProductUnit;
use App\Models\PurchaseUnit;
use App\Models\Role;
use App\Models\SaleUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnitPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function createAuthorizedUser(): User
    {
        $role = Role::create([
            'name' => 'Unit Admin',
            'slug' => 'unit-admin-' . Str::lower(Str::random(4)),
            'permissions' => ['units.view', 'units.update'],
        ]);

        return User::create([
            'name' => 'Unit Tester',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'role' => 'Unit Admin',
            'api_token' => Str::random(40),
            'is_active' => true,
        ]);
    }

    public function test_product_sale_and_purchase_units_paginate_50_per_page_with_cursor(): void
    {
        $user = $this->createAuthorizedUser();

        $baseUnits = [];
        for ($i = 1; $i <= 120; $i++) {
            $base = ProductUnit::create([
                'name' => sprintf('Base Unit %03d', $i),
                'description' => "Base desc $i",
                'status' => $i % 4 === 0 ? 'Inactive' : 'Active',
            ]);
            $baseUnits[] = $base;

            SaleUnit::create([
                'name' => sprintf('Sale Unit %03d', $i),
                'base_unit_id' => $base->id,
                'base_unit_name' => $base->name,
                'description' => "Sale desc $i",
                'status' => $i % 5 === 0 ? 'Inactive' : 'Active',
            ]);

            PurchaseUnit::create([
                'name' => sprintf('Purchase Unit %03d', $i),
                'base_unit_id' => $base->id,
                'base_unit_name' => $base->name,
                'description' => "Purchase desc $i",
                'status' => $i % 6 === 0 ? 'Inactive' : 'Active',
            ]);
        }

        foreach (['product-units', 'sale-units', 'purchase-units'] as $endpoint) {
            $p1 = $this->withToken($user->api_token)
                ->getJson("/api/{$endpoint}?page=1&per_page=50&sort_by=id&sort_order=desc");
            $p1->assertStatus(200)
                ->assertJsonPath('total', 120)
                ->assertJsonPath('pagination.per_page', 50)
                ->assertJsonPath('pagination.last_page', 3)
                ->assertJsonPath('pagination.has_more', true);
            $this->assertCount(50, $p1->json('data'));
            $cursor1 = $p1->json('pagination.next_cursor');
            $this->assertNotEmpty($cursor1);

            $p2 = $this->withToken($user->api_token)
                ->getJson("/api/{$endpoint}?page=2&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=" . urlencode($cursor1));
            $p2->assertStatus(200)->assertJsonPath('pagination.has_more', true);
            $this->assertCount(50, $p2->json('data'));

            $cursor2 = $p2->json('pagination.next_cursor');
            $this->assertNotEmpty($cursor2);
            $p3 = $this->withToken($user->api_token)
                ->getJson("/api/{$endpoint}?page=3&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=" . urlencode($cursor2));
            $p3->assertStatus(200)->assertJsonPath('pagination.has_more', false);
            $this->assertCount(20, $p3->json('data'));

            $allIds = array_merge(
                array_column($p1->json('data'), 'id'),
                array_column($p2->json('data'), 'id'),
                array_column($p3->json('data'), 'id')
            );
            $this->assertCount(120, array_unique($allIds));

            // Sort by name with cursor
            $n1 = $this->withToken($user->api_token)
                ->getJson("/api/{$endpoint}?page=1&per_page=50&sort_by=name&sort_order=asc");
            $n1->assertStatus(200)->assertJsonPath('pagination.has_more', true);
            $nameCursor = $n1->json('pagination.next_cursor');
            $n2 = $this->withToken($user->api_token)
                ->getJson("/api/{$endpoint}?page=2&per_page=50&sort_by=name&sort_order=asc&known_total=120&cursor=" . urlencode($nameCursor));
            $n2->assertStatus(200);
            $this->assertCount(0, array_intersect(
                array_column($n1->json('data'), 'id'),
                array_column($n2->json('data'), 'id')
            ));

            // Compact & legacy full list compatibility remain intact
            $compactRes = $this->withToken($user->api_token)->getJson("/api/{$endpoint}?compact=1");
            $compactRes->assertStatus(200);
            $this->assertCount(120, $compactRes->json('data'));

            $legacyRes = $this->withToken($user->api_token)->getJson("/api/{$endpoint}");
            $legacyRes->assertStatus(200);
            $this->assertCount(120, $legacyRes->json('data'));
        }

        // Verify linked-unit search against base unit name & baseUnit sorting
        $saleSearch = $this->withToken($user->api_token)
            ->getJson('/api/sale-units?page=1&per_page=50&search=' . urlencode('Base Unit 015') . '&status=Inactive');
        $saleSearch->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Sale Unit 015');

        $purBaseSort = $this->withToken($user->api_token)
            ->getJson('/api/purchase-units?page=1&per_page=50&sort_by=baseUnit&sort_order=asc');
        $purBaseSort->assertStatus(200)
            ->assertJsonPath('data.0.base_unit_name', 'Base Unit 001');
    }
}
