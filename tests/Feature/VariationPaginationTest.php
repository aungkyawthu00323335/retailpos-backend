<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\Variation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class VariationPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function createAuthorizedUser(): User
    {
        $role = Role::create([
            'name' => 'Variation Admin',
            'slug' => 'variation-admin-' . Str::lower(Str::random(4)),
            'permissions' => ['variations.view', 'variations.create', 'variations.update'],
        ]);

        return User::create([
            'name' => 'Variation Tester',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'role' => 'Variation Admin',
            'api_token' => Str::random(40),
            'is_active' => true,
        ]);
    }

    public function test_variations_endpoint_paginates_50_per_page_with_cursor_and_filters(): void
    {
        $user = $this->createAuthorizedUser();

        for ($i = 1; $i <= 120; $i++) {
            Variation::create([
                'name' => sprintf('Group %03d', $i),
                'variation_types' => ["ValA-$i", "ValB-$i"],
                'status' => $i % 5 === 0 ? 'Inactive' : 'Active',
            ]);
        }

        // Page 1 of 50 sorted ascending by name
        $p1 = $this->withToken($user->api_token)
            ->getJson('/api/variations?page=1&per_page=50&sort_by=name&sort_order=asc');
        $p1->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p1->json('data'));
        $cursor1 = $p1->json('pagination.next_cursor');
        $this->assertNotEmpty($cursor1);

        // Page 2 using keyset cursor + known_total
        $p2 = $this->withToken($user->api_token)
            ->getJson('/api/variations?page=2&per_page=50&sort_by=name&sort_order=asc&known_total=120&cursor=' . urlencode($cursor1));
        $p2->assertStatus(200)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p2->json('data'));

        // Page 3 using keyset cursor -> remaining 20
        $cursor2 = $p2->json('pagination.next_cursor');
        $this->assertNotEmpty($cursor2);
        $p3 = $this->withToken($user->api_token)
            ->getJson('/api/variations?page=3&per_page=50&sort_by=name&sort_order=asc&known_total=120&cursor=' . urlencode($cursor2));
        $p3->assertStatus(200)
            ->assertJsonPath('pagination.has_more', false);
        $this->assertCount(20, $p3->json('data'));

        // Zero duplicates or omissions across all 3 pages
        $allIds = array_merge(
            array_column($p1->json('data'), 'id'),
            array_column($p2->json('data'), 'id'),
            array_column($p3->json('data'), 'id')
        );
        $this->assertCount(120, array_unique($allIds));

        // Search matches both name and variation_types
        $searchRes = $this->withToken($user->api_token)
            ->getJson('/api/variations?page=1&per_page=50&search=' . urlencode('ValA-77'));
        $searchRes->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Group 077');

        // Status filter + legacy non-paginated response remain intact
        $statusRes = $this->withToken($user->api_token)
            ->getJson('/api/variations?page=1&per_page=50&status=Inactive');
        $statusRes->assertStatus(200)
            ->assertJsonPath('total', 24);

        $legacyRes = $this->withToken($user->api_token)->getJson('/api/variations');
        $legacyRes->assertStatus(200);
        $this->assertCount(120, $legacyRes->json('data'));
    }
}
