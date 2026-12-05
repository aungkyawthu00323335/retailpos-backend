<?php

namespace Tests\Feature;

use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CategoryPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function createAuthorizedUser(): User
    {
        $role = Role::create([
            'name' => 'Catalog Admin',
            'slug' => 'catalog-admin-' . Str::lower(Str::random(4)),
            'permissions' => ['product_categories.view', 'sub_categories.view'],
        ]);

        return User::create([
            'name' => 'Catalog Tester',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'role' => 'Catalog Admin',
            'api_token' => Str::random(40),
            'is_active' => true,
        ]);
    }

    public function test_product_categories_and_sub_categories_paginate_50_per_page_with_cursor(): void
    {
        $user = $this->createAuthorizedUser();

        $parentIds = [];
        for ($i = 1; $i <= 120; $i++) {
            $cat = ProductCategory::create([
                'name' => sprintf('Category %03d', $i),
                'description' => "Cat desc $i",
                'status' => $i % 4 === 0 ? 'Inactive' : 'Active',
            ]);
            $parentIds[] = $cat;

            SubCategory::create([
                'parent_category_id' => $cat->id,
                'parent_category_name' => $cat->name,
                'name' => sprintf('SubCategory %03d', $i),
                'description' => "Sub desc $i",
                'status' => $i % 5 === 0 ? 'Inactive' : 'Active',
            ]);
        }

        // 1. Product Categories: Page 1..3 of 50 with cursor
        $c1 = $this->withToken($user->api_token)
            ->getJson('/api/product-categories?page=1&per_page=50&sort_by=id&sort_order=desc');
        $c1->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $c1->json('data'));
        $catCursor1 = $c1->json('pagination.next_cursor');
        $this->assertNotEmpty($catCursor1);

        $c2 = $this->withToken($user->api_token)
            ->getJson('/api/product-categories?page=2&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($catCursor1));
        $c2->assertStatus(200)->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $c2->json('data'));

        $catCursor2 = $c2->json('pagination.next_cursor');
        $c3 = $this->withToken($user->api_token)
            ->getJson('/api/product-categories?page=3&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($catCursor2));
        $c3->assertStatus(200)->assertJsonPath('pagination.has_more', false);
        $this->assertCount(20, $c3->json('data'));

        $allCatIds = array_merge(
            array_column($c1->json('data'), 'id'),
            array_column($c2->json('data'), 'id'),
            array_column($c3->json('data'), 'id')
        );
        $this->assertCount(120, array_unique($allCatIds));

        // Compact mode & legacy non-paginated mode remain intact
        $compactRes = $this->withToken($user->api_token)->getJson('/api/product-categories?compact=1');
        $compactRes->assertStatus(200);
        $this->assertCount(120, $compactRes->json('data'));

        $legacyCats = $this->withToken($user->api_token)->getJson('/api/product-categories');
        $legacyCats->assertStatus(200);
        $this->assertCount(120, $legacyCats->json('data'));

        // 2. Sub Categories: Page 1..3 of 50 with cursor sorted by parent_category_name ('parent' alias)
        $s1 = $this->withToken($user->api_token)
            ->getJson('/api/sub-categories?page=1&per_page=50&sort_by=parent&sort_order=asc');
        $s1->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $s1->json('data'));
        $subCursor1 = $s1->json('pagination.next_cursor');
        $this->assertNotEmpty($subCursor1);

        $s2 = $this->withToken($user->api_token)
            ->getJson('/api/sub-categories?page=2&per_page=50&sort_by=parent&sort_order=asc&known_total=120&cursor=' . urlencode($subCursor1));
        $s2->assertStatus(200)->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $s2->json('data'));

        $subCursor2 = $s2->json('pagination.next_cursor');
        $s3 = $this->withToken($user->api_token)
            ->getJson('/api/sub-categories?page=3&per_page=50&sort_by=parent&sort_order=asc&known_total=120&cursor=' . urlencode($subCursor2));
        $s3->assertStatus(200)->assertJsonPath('pagination.has_more', false);
        $this->assertCount(20, $s3->json('data'));

        $allSubIds = array_merge(
            array_column($s1->json('data'), 'id'),
            array_column($s2->json('data'), 'id'),
            array_column($s3->json('data'), 'id')
        );
        $this->assertCount(120, array_unique($allSubIds));

        // Filters work cleanly with pagination
        $filtered = $this->withToken($user->api_token)
            ->getJson('/api/sub-categories?page=1&per_page=50&parent_category=' . urlencode('Category 077'));
        $filtered->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'SubCategory 077');
    }
}
