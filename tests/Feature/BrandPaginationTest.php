<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BrandPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function createAuthorizedUser(): User
    {
        $role = Role::create([
            'name' => 'Brand Admin',
            'slug' => 'brand-admin-' . Str::lower(Str::random(4)),
            'permissions' => ['brands.view', 'brands.update'],
        ]);

        return User::create([
            'name' => 'Brand Tester',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'role' => 'Brand Admin',
            'api_token' => Str::random(40),
            'is_active' => true,
        ]);
    }

    public function test_brands_paginate_50_per_page_with_cursor_and_preserve_legacy_modes(): void
    {
        $user = $this->createAuthorizedUser();

        for ($i = 1; $i <= 120; $i++) {
            Brand::create([
                'name' => sprintf('Brand %03d', $i),
                'code' => sprintf('BRD-%03d', $i),
                'description' => "Brand description $i",
                'status' => $i % 4 === 0 ? 'Inactive' : 'Active',
            ]);
        }

        // Page 1 of 50 with keyset cursor
        $b1 = $this->withToken($user->api_token)
            ->getJson('/api/brands?page=1&per_page=50&sort_by=id&sort_order=desc');
        $b1->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $b1->json('data'));
        $cursor1 = $b1->json('pagination.next_cursor');
        $this->assertNotEmpty($cursor1);

        // Page 2 using next_cursor + known_total
        $b2 = $this->withToken($user->api_token)
            ->getJson('/api/brands?page=2&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($cursor1));
        $b2->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $b2->json('data'));

        // Page 3 using next_cursor
        $cursor2 = $b2->json('pagination.next_cursor');
        $this->assertNotEmpty($cursor2);
        $b3 = $this->withToken($user->api_token)
            ->getJson('/api/brands?page=3&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($cursor2));
        $b3->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('pagination.has_more', false);
        $this->assertCount(20, $b3->json('data'));

        $allIds = array_merge(
            array_column($b1->json('data'), 'id'),
            array_column($b2->json('data'), 'id'),
            array_column($b3->json('data'), 'id')
        );
        $this->assertCount(120, array_unique($allIds));

        // Sort by name with cursor
        $n1 = $this->withToken($user->api_token)
            ->getJson('/api/brands?page=1&per_page=50&sort_by=name&sort_order=asc');
        $n1->assertStatus(200)
            ->assertJsonPath('data.0.name', 'Brand 001')
            ->assertJsonPath('pagination.has_more', true);
        $nameCursor = $n1->json('pagination.next_cursor');
        $this->assertNotEmpty($nameCursor);
        $n2 = $this->withToken($user->api_token)
            ->getJson('/api/brands?page=2&per_page=50&sort_by=name&sort_order=asc&known_total=120&cursor=' . urlencode($nameCursor));
        $n2->assertStatus(200)
            ->assertJsonPath('data.0.name', 'Brand 051');

        // Search across code / description / name + status filter
        $searchRes = $this->withToken($user->api_token)
            ->getJson('/api/brands?page=1&per_page=50&search=BRD-016&status=Inactive');
        $searchRes->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.code', 'BRD-016');

        // Compact mode & legacy non-paginated response remain intact
        $compactRes = $this->withToken($user->api_token)->getJson('/api/brands?compact=1');
        $compactRes->assertStatus(200);
        $this->assertCount(120, $compactRes->json('data'));

        $legacyRes = $this->withToken($user->api_token)->getJson('/api/brands');
        $legacyRes->assertStatus(200);
        $this->assertCount(120, $legacyRes->json('data'));
    }
}
