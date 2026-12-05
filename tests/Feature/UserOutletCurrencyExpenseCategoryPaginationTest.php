<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExpenseCategory;
use App\Models\Outlet;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserOutletCurrencyExpenseCategoryPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithPermissions(array $permissions, string $roleName = 'Pagination Audit Role'): User
    {
        $role = Role::create([
            'name' => $roleName . ' ' . Str::random(4),
            'slug' => Str::slug($roleName) . '-' . Str::lower(Str::random(6)),
            'permissions' => $permissions,
        ]);

        return User::create([
            'user_id' => 'USR-AUDIT-' . Str::upper(Str::random(4)),
            'name' => 'Pagination Auditor',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'phone' => '+95900000001',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'role' => $role->name,
            'branch' => 'Central Branch',
            'api_token' => Str::random(40),
            'status' => 'Active',
        ]);
    }

    public function test_users_paginate_50_per_page_with_cursor_filters_sorts_compact_and_legacy(): void
    {
        $viewer = $this->createUserWithPermissions([
            'users.view',
            'users.update',
            'outlets.view',
        ], 'Audit Admin');

        $cashierRole = Role::create([
            'name' => 'Cashier',
            'slug' => 'cashier-' . Str::lower(Str::random(4)),
            'permissions' => ['sales.view'],
        ]);

        $posOnlyUser = User::create([
            'user_id' => 'USR-0001',
            'name' => 'Cashier 001',
            'email' => 'cashier001@example.com',
            'phone' => '+95911100001',
            'password' => bcrypt('password'),
            'role_id' => $cashierRole->id,
            'role' => 'Cashier',
            'branch' => 'Branch A',
            'api_token' => Str::random(40),
            'status' => 'Active',
        ]);

        // Seed 118 more staff members so total users in DB = 120
        for ($i = 2; $i <= 119; $i++) {
            $isCashier = $i % 2 === 0;
            User::create([
                'user_id' => sprintf('USR-%04d', $i),
                'name' => sprintf('Staff Member %03d', $i),
                'email' => sprintf('staff%03d@example.com', $i),
                'phone' => sprintf('+959222%05d', $i),
                'password' => bcrypt('password'),
                'role_id' => $isCashier ? $cashierRole->id : $viewer->role_id,
                'role' => $isCashier ? 'Cashier' : 'Store Manager',
                'branch' => $i % 3 === 0 ? 'Branch B' : 'Branch A',
                'status' => $i % 6 === 0 ? 'Inactive' : 'Active',
            ]);
        }

        // 1. Default id DESC cursor pagination: 50 -> 50 -> 20 = 120 unique IDs
        $p1 = $this->withToken($viewer->api_token)
            ->getJson('/api/users?page=1&per_page=50&sort_by=id&sort_order=desc');
        $p1->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p1->json('data'));
        $this->assertArrayNotHasKey('password', $p1->json('data.0'));
        $this->assertArrayNotHasKey('api_token', $p1->json('data.0'));
        $cursor1 = $p1->json('pagination.next_cursor');
        $this->assertNotEmpty($cursor1);

        $p2 = $this->withToken($viewer->api_token)
            ->getJson('/api/users?page=2&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($cursor1));
        $p2->assertStatus(200)
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p2->json('data'));
        $cursor2 = $p2->json('pagination.next_cursor');
        $this->assertNotEmpty($cursor2);

        $p3 = $this->withToken($viewer->api_token)
            ->getJson('/api/users?page=3&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($cursor2));
        $p3->assertStatus(200)
            ->assertJsonPath('pagination.current_page', 3)
            ->assertJsonPath('pagination.has_more', false);
        $this->assertCount(20, $p3->json('data'));

        $allIds = array_merge(
            array_column($p1->json('data'), 'id'),
            array_column($p2->json('data'), 'id'),
            array_column($p3->json('data'), 'id')
        );
        $this->assertCount(120, array_unique($allIds));

        // 2. Sort by name ASC & operations DESC
        $nameP1 = $this->withToken($viewer->api_token)
            ->getJson('/api/users?page=1&per_page=50&sort_by=name&sort_order=asc');
        $nameP1->assertStatus(200)
            ->assertJsonPath('data.0.name', 'Cashier 001')
            ->assertJsonPath('pagination.has_more', true);
        $nameP2 = $this->withToken($viewer->api_token)
            ->getJson('/api/users?page=2&per_page=50&sort_by=name&sort_order=asc&known_total=120&cursor=' . urlencode($nameP1->json('pagination.next_cursor')));
        $nameP2->assertStatus(200)->assertJsonPath('pagination.has_more', true);

        $opsSort = $this->withToken($viewer->api_token)
            ->getJson('/api/users?page=1&per_page=50&sort_by=operations&sort_order=desc');
        $opsSort->assertStatus(200)->assertJsonPath('total', 120);
        $this->assertCount(50, $opsSort->json('data'));

        // 3. Filters: role, branch, status, search + summary
        $branchB = $this->withToken($viewer->api_token)
            ->getJson('/api/users?page=1&per_page=50&branch=' . urlencode('Branch B'));
        $branchB->assertStatus(200);
        $this->assertGreaterThan(0, $branchB->json('total'));

        $inactiveOnly = $this->withToken($viewer->api_token)
            ->getJson('/api/users?page=1&per_page=50&status=Inactive');
        $inactiveOnly->assertStatus(200);
        $this->assertGreaterThan(0, $inactiveOnly->json('total'));
        foreach ($inactiveOnly->json('data') as $row) {
            $this->assertSame('Inactive', $row['status']);
        }

        $searchRes = $this->withToken($viewer->api_token)
            ->getJson('/api/users?page=1&per_page=50&search=' . urlencode('Staff Member 077'));
        $searchRes->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Staff Member 077');

        // 4. Compact mode (full for users.view, redacted directory for pos.view) + legacy full list
        $compactAdmin = $this->withToken($viewer->api_token)->getJson('/api/users?compact=1');
        $compactAdmin->assertStatus(200);
        $this->assertCount(120, $compactAdmin->json('data'));

        $compactPos = $this->withToken($posOnlyUser->api_token)->getJson('/api/users?compact=1');
        $compactPos->assertStatus(200);
        $this->assertCount(1, $compactPos->json('data'));
        $this->assertSame($posOnlyUser->id, $compactPos->json('data.0.id'));
        $this->assertArrayNotHasKey('email', $compactPos->json('data.0'));

        $legacy = $this->withToken($viewer->api_token)->getJson('/api/users');
        $legacy->assertStatus(200)->assertJsonPath('summary.total_users', 120);
        $this->assertCount(120, $legacy->json('data'));
    }

    public function test_outlets_paginate_50_per_page_with_cursor_filters_sorts_compact_and_legacy(): void
    {
        $viewer = $this->createUserWithPermissions([
            'outlets.view',
            'outlets.update',
        ]);

        for ($i = 1; $i <= 120; $i++) {
            Outlet::create([
                'name' => sprintf('Outlet %03d', $i),
                'phone' => sprintf('+959333%05d', $i),
                'email' => sprintf('outlet%03d@example.com', $i),
                'address' => sprintf('No. %d Street, Yangon', $i),
                'manager_name' => sprintf('Manager %03d', 121 - $i),
                'is_active' => $i % 5 !== 0,
            ]);
        }

        // 1. Default id DESC cursor pagination: 50 -> 50 -> 20 = 120 unique IDs
        $p1 = $this->withToken($viewer->api_token)
            ->getJson('/api/outlets?page=1&per_page=50&sort_by=id&sort_order=desc');
        $p1->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('summary.total_outlets', 120)
            ->assertJsonPath('summary.active_outlets', 96)
            ->assertJsonPath('summary.inactive_outlets', 24)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p1->json('data'));
        $cursor1 = $p1->json('pagination.next_cursor');
        $this->assertNotEmpty($cursor1);

        $p2 = $this->withToken($viewer->api_token)
            ->getJson('/api/outlets?page=2&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($cursor1));
        $p2->assertStatus(200)
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p2->json('data'));
        $cursor2 = $p2->json('pagination.next_cursor');

        $p3 = $this->withToken($viewer->api_token)
            ->getJson('/api/outlets?page=3&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($cursor2));
        $p3->assertStatus(200)
            ->assertJsonPath('pagination.current_page', 3)
            ->assertJsonPath('pagination.has_more', false);
        $this->assertCount(20, $p3->json('data'));

        $allIds = array_merge(
            array_column($p1->json('data'), 'id'),
            array_column($p2->json('data'), 'id'),
            array_column($p3->json('data'), 'id')
        );
        $this->assertCount(120, array_unique($allIds));

        // 2. Sort by name ASC & status DESC & manager ASC
        $n1 = $this->withToken($viewer->api_token)
            ->getJson('/api/outlets?page=1&per_page=50&sort_by=name&sort_order=asc');
        $n1->assertStatus(200)
            ->assertJsonPath('data.0.name', 'Outlet 001')
            ->assertJsonPath('pagination.has_more', true);
        $n2 = $this->withToken($viewer->api_token)
            ->getJson('/api/outlets?page=2&per_page=50&sort_by=name&sort_order=asc&known_total=120&cursor=' . urlencode($n1->json('pagination.next_cursor')));
        $n2->assertStatus(200)->assertJsonPath('data.0.name', 'Outlet 051');

        $mgr = $this->withToken($viewer->api_token)
            ->getJson('/api/outlets?page=1&per_page=50&sort_by=manager&sort_order=asc');
        $mgr->assertStatus(200)->assertJsonPath('data.0.manager_name', 'Manager 001');

        // 3. Filters: status & search
        $inactive = $this->withToken($viewer->api_token)
            ->getJson('/api/outlets?page=1&per_page=50&status=Inactive');
        $inactive->assertStatus(200)->assertJsonPath('total', 24);

        $search = $this->withToken($viewer->api_token)
            ->getJson('/api/outlets?page=1&per_page=50&search=' . urlencode('Outlet 088'));
        $search->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Outlet 088');

        // 4. Compact & Legacy endpoints
        $compact = $this->withToken($viewer->api_token)->getJson('/api/outlets?compact=1&status=Active');
        $compact->assertStatus(200);
        $this->assertCount(96, $compact->json('data'));

        $legacy = $this->withToken($viewer->api_token)->getJson('/api/outlets');
        $legacy->assertStatus(200);
        $this->assertCount(120, $legacy->json('data'));
    }

    public function test_currencies_paginate_50_per_page_with_cursor_filters_sorts_compact_and_legacy(): void
    {
        $viewer = $this->createUserWithPermissions([
            'currencies.view',
            'currencies.update',
        ]);

        for ($i = 1; $i <= 120; $i++) {
            Currency::create([
                'name' => sprintf('Currency %03d', $i),
                'code' => sprintf('C%04d', $i),
                'symbol' => 'S' . $i,
                'rate' => $i === 1 ? 1.0 : ($i * 1.5),
                'is_default' => $i === 1,
                'status' => $i % 4 === 0 ? 'Inactive' : 'Active',
            ]);
        }

        // 1. Default sort (is_default DESC) cursor pagination: 50 -> 50 -> 20 = 120 unique IDs
        $p1 = $this->withToken($viewer->api_token)
            ->getJson('/api/currencies?page=1&per_page=50&sort_by=is_default&sort_order=desc');
        $p1->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('summary.total_currencies', 120)
            ->assertJsonPath('summary.active_currencies', 90)
            ->assertJsonPath('summary.default_currency_code', 'C0001')
            ->assertJsonPath('data.0.code', 'C0001')
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p1->json('data'));
        $cursor1 = $p1->json('pagination.next_cursor');

        $p2 = $this->withToken($viewer->api_token)
            ->getJson('/api/currencies?page=2&per_page=50&sort_by=is_default&sort_order=desc&known_total=120&cursor=' . urlencode($cursor1));
        $p2->assertStatus(200)->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p2->json('data'));
        $cursor2 = $p2->json('pagination.next_cursor');

        $p3 = $this->withToken($viewer->api_token)
            ->getJson('/api/currencies?page=3&per_page=50&sort_by=is_default&sort_order=desc&known_total=120&cursor=' . urlencode($cursor2));
        $p3->assertStatus(200)->assertJsonPath('pagination.has_more', false);
        $this->assertCount(20, $p3->json('data'));

        $allIds = array_merge(
            array_column($p1->json('data'), 'id'),
            array_column($p2->json('data'), 'id'),
            array_column($p3->json('data'), 'id')
        );
        $this->assertCount(120, array_unique($allIds));

        // 2. Sort by code ASC across cursor pages
        $c1 = $this->withToken($viewer->api_token)
            ->getJson('/api/currencies?page=1&per_page=50&sort_by=code&sort_order=asc');
        $c1->assertStatus(200)->assertJsonPath('data.0.code', 'C0001');
        $c2 = $this->withToken($viewer->api_token)
            ->getJson('/api/currencies?page=2&per_page=50&sort_by=code&sort_order=asc&known_total=120&cursor=' . urlencode($c1->json('pagination.next_cursor')));
        $c2->assertStatus(200)->assertJsonPath('data.0.code', 'C0051');

        // 3. Filters: type=default, type=secondary, status=Inactive, search
        $defaultOnly = $this->withToken($viewer->api_token)
            ->getJson('/api/currencies?page=1&per_page=50&type=default');
        $defaultOnly->assertStatus(200)->assertJsonPath('total', 1);

        $secondaryOnly = $this->withToken($viewer->api_token)
            ->getJson('/api/currencies?page=1&per_page=50&type=secondary');
        $secondaryOnly->assertStatus(200)->assertJsonPath('total', 119);

        $inactiveOnly = $this->withToken($viewer->api_token)
            ->getJson('/api/currencies?page=1&per_page=50&status=Inactive');
        $inactiveOnly->assertStatus(200)->assertJsonPath('total', 30);

        $searchRes = $this->withToken($viewer->api_token)
            ->getJson('/api/currencies?page=1&per_page=50&search=' . urlencode('C0099'));
        $searchRes->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Currency 099');

        // 4. Compact & Legacy
        $compact = $this->withToken($viewer->api_token)->getJson('/api/currencies?compact=1&status=Active');
        $compact->assertStatus(200);
        $this->assertCount(90, $compact->json('data'));

        $legacy = $this->withToken($viewer->api_token)->getJson('/api/currencies');
        $legacy->assertStatus(200);
        $this->assertCount(120, $legacy->json('data'));
    }

    public function test_expense_categories_paginate_50_per_page_with_cursor_filters_sorts_compact_and_legacy(): void
    {
        $viewer = $this->createUserWithPermissions([
            'expense_categories.view',
            'expense_categories.update',
        ]);

        for ($i = 1; $i <= 120; $i++) {
            ExpenseCategory::create([
                'name' => sprintf('Expense Category %03d', $i),
                'code' => sprintf('EXP%03d', $i),
                'description' => sprintf('Operational expense group %03d', $i),
                'status' => $i % 6 === 0 ? 'Inactive' : 'Active',
            ]);
        }

        // 1. Sort by name ASC cursor pagination: 50 -> 50 -> 20 = 120 unique IDs
        $p1 = $this->withToken($viewer->api_token)
            ->getJson('/api/expense-categories?page=1&per_page=50&sort_by=name&sort_order=asc');
        $p1->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('summary.total_categories', 120)
            ->assertJsonPath('summary.active_categories', 100)
            ->assertJsonPath('data.0.name', 'Expense Category 001')
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p1->json('data'));
        $cursor1 = $p1->json('pagination.next_cursor');

        $p2 = $this->withToken($viewer->api_token)
            ->getJson('/api/expense-categories?page=2&per_page=50&sort_by=name&sort_order=asc&known_total=120&cursor=' . urlencode($cursor1));
        $p2->assertStatus(200)
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.has_more', true)
            ->assertJsonPath('data.0.name', 'Expense Category 051');
        $this->assertCount(50, $p2->json('data'));
        $cursor2 = $p2->json('pagination.next_cursor');

        $p3 = $this->withToken($viewer->api_token)
            ->getJson('/api/expense-categories?page=3&per_page=50&sort_by=name&sort_order=asc&known_total=120&cursor=' . urlencode($cursor2));
        $p3->assertStatus(200)
            ->assertJsonPath('pagination.current_page', 3)
            ->assertJsonPath('pagination.has_more', false);
        $this->assertCount(20, $p3->json('data'));

        $allIds = array_merge(
            array_column($p1->json('data'), 'id'),
            array_column($p2->json('data'), 'id'),
            array_column($p3->json('data'), 'id')
        );
        $this->assertCount(120, array_unique($allIds));

        // 2. Filters: status & search
        $inactive = $this->withToken($viewer->api_token)
            ->getJson('/api/expense-categories?page=1&per_page=50&status=Inactive');
        $inactive->assertStatus(200)->assertJsonPath('total', 20);

        $search = $this->withToken($viewer->api_token)
            ->getJson('/api/expense-categories?page=1&per_page=50&search=' . urlencode('EXP105'));
        $search->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Expense Category 105');

        // 3. Compact & Legacy endpoints
        $compact = $this->withToken($viewer->api_token)->getJson('/api/expense-categories?compact=1&status=Active');
        $compact->assertStatus(200);
        $this->assertCount(100, $compact->json('data'));

        $legacy = $this->withToken($viewer->api_token)->getJson('/api/expense-categories');
        $legacy->assertStatus(200);
        $this->assertCount(120, $legacy->json('data'));
    }

    public function test_compact_outlets_enforces_rbac_scoping_and_all_destinations_for_create_and_update_forms(): void
    {
        $branchA = Outlet::create([
            'name' => 'Yangon Central Branch',
            'phone' => '+95911111111',
            'is_active' => true,
        ]);
        $branchB = Outlet::create([
            'name' => 'Mandalay North Branch',
            'phone' => '+95922222222',
            'is_active' => true,
        ]);
        $inactiveBranch = Outlet::create([
            'name' => 'Closed Legacy Branch',
            'phone' => '+95933333333',
            'is_active' => false,
        ]);

        // 1. User with ONLY purchase_returns.create (previously denied 403 on /api/outlets!)
        //    and branch-scoped to Yangon Central Branch via outlet_user pivot
        $returnStaff = $this->createUserWithPermissions([
            'purchase_returns.create',
        ], 'Purchase Return Clerk');
        $returnStaff->update(['branch' => 'Yangon Central Branch']);
        $returnStaff->outlets()->sync([$branchA->id]);

        $scopedCompact = $this->withToken($returnStaff->api_token)
            ->getJson('/api/outlets?compact=1&status=active');
        $scopedCompact->assertStatus(200);
        $this->assertSame([$branchA->id], array_column($scopedCompact->json('data'), 'id'));

        // 2. Transfer destination picker (all_destinations=1) returns ALL active outlets
        //    even for a branch-scoped user, while still excluding inactive outlets when status=active
        $transferStaff = $this->createUserWithPermissions([
            'transfers.update',
        ], 'Transfer Coordinator');
        $transferStaff->update(['branch' => 'Yangon Central Branch']);
        $transferStaff->outlets()->sync([$branchA->id]);

        $fromRes = $this->withToken($transferStaff->api_token)
            ->getJson('/api/outlets?compact=1&status=active');
        $fromRes->assertStatus(200);
        $this->assertSame([$branchA->id], array_column($fromRes->json('data'), 'id'));

        $toRes = $this->withToken($transferStaff->api_token)
            ->getJson('/api/outlets?compact=1&status=active&all_destinations=1');
        $toRes->assertStatus(200);
        $toIds = array_column($toRes->json('data'), 'id');
        $this->assertContains($branchA->id, $toIds);
        $this->assertContains($branchB->id, $toIds);
        $this->assertNotContains($inactiveBranch->id, $toIds);

        // 3. Edit-mode permissions (e.g. sale_returns.update) have read access to compact outlets:
        //    status=active excludes inactive, while omitted status preserves historical inactive branch
        $saleReturnEditor = $this->createUserWithPermissions([
            'sale_returns.update',
        ], 'Sale Return Editor');
        $saleReturnEditor->outlets()->sync([$branchA->id, $branchB->id, $inactiveBranch->id]);

        $allActive = $this->withToken($saleReturnEditor->api_token)
            ->getJson('/api/outlets?compact=1&status=active');
        $allActive->assertStatus(200);
        $this->assertCount(2, $allActive->json('data'));

        $allIncludingInactive = $this->withToken($saleReturnEditor->api_token)
            ->getJson('/api/outlets?compact=1');
        $allIncludingInactive->assertStatus(200);
        $this->assertCount(3, $allIncludingInactive->json('data'));

        // 4. Unassigned non-admin user without outlets.view fails closed on compact=1
        $unassignedClerk = $this->createUserWithPermissions([
            'expenses.create',
        ], 'Unassigned Expense Clerk');
        $unassignedRes = $this->withToken($unassignedClerk->api_token)
            ->getJson('/api/outlets?compact=1&status=active');
        $unassignedRes->assertStatus(200);
        $this->assertSame([], $unassignedRes->json('data'));
    }
}
