<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerSupplierPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithPermissions(array $permissions): User
    {
        $role = Role::create([
            'name' => 'CRM Procurement Role ' . Str::random(4),
            'slug' => 'crm-role-' . Str::lower(Str::random(6)),
            'permissions' => $permissions,
        ]);

        return User::create([
            'name' => 'Pagination Tester',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'role' => $role->name,
            'api_token' => Str::random(40),
            'is_active' => true,
        ]);
    }

    public function test_customers_paginate_50_per_page_with_cursor_filters_and_sorts(): void
    {
        $user = $this->createUserWithPermissions([
            'customers.view',
            'customers.update',
            'customer_groups.view',
        ]);

        for ($i = 1; $i <= 120; $i++) {
            Customer::create([
                'customer_id' => sprintf('CUST-%05d', $i),
                'name' => sprintf('Customer %03d', $i),
                'phone' => sprintf('+959000%05d', $i),
                'email' => sprintf('cust%03d@example.com', $i),
                'tier' => $i % 2 === 0 ? 'VIP Platinum' : 'Gold VIP',
                'total_spent' => $i * 12.5,
                'total_visits' => $i,
                'status' => $i % 5 === 0 ? 'Inactive' : 'Active',
            ]);
        }

        // Default ID desc cursor pagination: 50 -> 50 -> 20 = 120 unique rows
        $p1 = $this->withToken($user->api_token)
            ->getJson('/api/customers?page=1&per_page=50&sort_by=id&sort_order=desc');
        $p1->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p1->json('data'));
        $cursor1 = $p1->json('pagination.next_cursor');
        $this->assertNotEmpty($cursor1);

        $p2 = $this->withToken($user->api_token)
            ->getJson('/api/customers?page=2&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($cursor1));
        $p2->assertStatus(200)
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p2->json('data'));
        $cursor2 = $p2->json('pagination.next_cursor');
        $this->assertNotEmpty($cursor2);

        $p3 = $this->withToken($user->api_token)
            ->getJson('/api/customers?page=3&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($cursor2));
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

        // Cursor pagination sorted by name ASC
        $n1 = $this->withToken($user->api_token)
            ->getJson('/api/customers?page=1&per_page=50&sort_by=name&sort_order=asc');
        $n1->assertStatus(200)
            ->assertJsonPath('data.0.name', 'Customer 001')
            ->assertJsonPath('pagination.has_more', true);
        $n2 = $this->withToken($user->api_token)
            ->getJson('/api/customers?page=2&per_page=50&sort_by=name&sort_order=asc&known_total=120&cursor=' . urlencode($n1->json('pagination.next_cursor')));
        $n2->assertStatus(200)
            ->assertJsonPath('data.0.name', 'Customer 051');
        $this->assertCount(0, array_intersect(
            array_column($n1->json('data'), 'id'),
            array_column($n2->json('data'), 'id')
        ));

        // Filters & compact mode
        $filtered = $this->withToken($user->api_token)
            ->getJson('/api/customers?page=1&per_page=50&search=' . urlencode('Customer 015') . '&tier=' . urlencode('Gold VIP') . '&status=Inactive');
        $filtered->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.customer_id', 'CUST-00015');

        $compact = $this->withToken($user->api_token)->getJson('/api/customers?compact=1');
        $compact->assertStatus(200);
        $this->assertCount(120, $compact->json('data'));
    }

    public function test_customer_groups_paginate_50_per_page_with_cursor_discount_sort_and_legacy_compat(): void
    {
        $user = $this->createUserWithPermissions([
            'customer_groups.view',
            'customer_groups.update',
            'customers.view',
        ]);

        for ($i = 1; $i <= 120; $i++) {
            CustomerGroup::create([
                'name' => sprintf('Group Tier %03d', $i),
                'discount_percentage' => $i % 2 === 0 ? round(($i % 25) + 0.5, 2) : 0.00,
                'color' => '#2563EB',
                'description' => "Group description {$i}",
                'status' => $i % 4 === 0 ? 'Inactive' : 'Active',
            ]);
        }

        // Link 2 customers to Group Tier 120 to verify members_count two-phase lookup
        for ($j = 1; $j <= 2; $j++) {
            Customer::create([
                'customer_id' => sprintf('MEM-%04d', $j),
                'name' => "Member {$j}",
                'phone' => "+959999000{$j}",
                'tier' => 'Group Tier 120',
                'status' => 'Active',
            ]);
        }

        $p1 = $this->withToken($user->api_token)
            ->getJson('/api/customer-groups?page=1&per_page=50&sort_by=id&sort_order=desc');
        $p1->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more', true)
            ->assertJsonPath('data.0.members_count', 2);
        $this->assertCount(50, $p1->json('data'));

        $p2 = $this->withToken($user->api_token)
            ->getJson('/api/customer-groups?page=2&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($p1->json('pagination.next_cursor')));
        $p2->assertStatus(200)->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p2->json('data'));

        $p3 = $this->withToken($user->api_token)
            ->getJson('/api/customer-groups?page=3&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($p2->json('pagination.next_cursor')));
        $p3->assertStatus(200)->assertJsonPath('pagination.has_more', false);
        $this->assertCount(20, $p3->json('data'));

        $allIds = array_merge(
            array_column($p1->json('data'), 'id'),
            array_column($p2->json('data'), 'id'),
            array_column($p3->json('data'), 'id')
        );
        $this->assertCount(120, array_unique($allIds));

        // Numeric float cursor sort on discount_percentage
        $d1 = $this->withToken($user->api_token)
            ->getJson('/api/customer-groups?page=1&per_page=50&sort_by=discount&sort_order=desc');
        $d1->assertStatus(200)->assertJsonPath('pagination.has_more', true);
        $d2 = $this->withToken($user->api_token)
            ->getJson('/api/customer-groups?page=2&per_page=50&sort_by=discount&sort_order=desc&known_total=120&cursor=' . urlencode($d1->json('pagination.next_cursor')));
        $d2->assertStatus(200);
        $this->assertCount(0, array_intersect(
            array_column($d1->json('data'), 'id'),
            array_column($d2->json('data'), 'id')
        ));

        // Discount filter + members sort + compact + legacy unpaginated compatibility
        $hasDiscount = $this->withToken($user->api_token)
            ->getJson('/api/customer-groups?page=1&per_page=50&discount=has_discount');
        $hasDiscount->assertStatus(200)->assertJsonPath('total', 60);

        $membersSort = $this->withToken($user->api_token)
            ->getJson('/api/customer-groups?page=1&per_page=50&sort_by=members&sort_order=desc');
        $membersSort->assertStatus(200)->assertJsonPath('data.0.name', 'Group Tier 120');

        $compact = $this->withToken($user->api_token)->getJson('/api/customer-groups?compact=1');
        $compact->assertStatus(200);
        $this->assertCount(120, $compact->json('data'));

        $legacy = $this->withToken($user->api_token)->getJson('/api/customer-groups');
        $legacy->assertStatus(200);
        $this->assertCount(120, $legacy->json('data'));
    }

    public function test_suppliers_and_supplier_categories_paginate_50_per_page_and_respect_cost_masking(): void
    {
        $costViewer = $this->createUserWithPermissions([
            'suppliers.view',
            'supplier_categories.view',
            'products.view_cost',
        ]);
        $restrictedViewer = $this->createUserWithPermissions([
            'suppliers.view',
            'supplier_categories.view',
        ]);

        for ($i = 1; $i <= 120; $i++) {
            SupplierCategory::create([
                'name' => sprintf('Sup Category %03d', $i),
                'color' => '#2563EB',
                'description' => "Supplier group {$i}",
                'status' => $i % 5 === 0 ? 'Inactive' : 'Active',
            ]);

            Supplier::create([
                'name' => sprintf('Supplier %03d', $i),
                'contact_person' => "Contact {$i}",
                'phone' => sprintf('+959777%05d', $i),
                'email' => sprintf('sup%03d@example.com', $i),
                'category' => sprintf('Sup Category %03d', $i),
                'balance_due' => $i % 2 === 0 ? $i * 5.0 : 0.0,
                'opening_balance' => 0.0,
                'payment_terms' => $i % 3 === 0 ? 'Cash On Delivery' : 'Net 30 Days',
                'status' => $i % 4 === 0 ? 'Inactive' : 'Active',
            ]);
        }

        // Suppliers 3-page keyset pagination (50 -> 50 -> 20)
        $sp1 = $this->withToken($costViewer->api_token)
            ->getJson('/api/suppliers?page=1&per_page=50&sort_by=id&sort_order=desc');
        $sp1->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('cost_masked', false)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $sp1->json('data'));

        $sp2 = $this->withToken($costViewer->api_token)
            ->getJson('/api/suppliers?page=2&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($sp1->json('pagination.next_cursor')));
        $sp2->assertStatus(200)->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $sp2->json('data'));

        $sp3 = $this->withToken($costViewer->api_token)
            ->getJson('/api/suppliers?page=3&per_page=50&sort_by=id&sort_order=desc&known_total=120&cursor=' . urlencode($sp2->json('pagination.next_cursor')));
        $sp3->assertStatus(200)->assertJsonPath('pagination.has_more', false);
        $this->assertCount(20, $sp3->json('data'));

        $allSupplierIds = array_merge(
            array_column($sp1->json('data'), 'id'),
            array_column($sp2->json('data'), 'id'),
            array_column($sp3->json('data'), 'id')
        );
        $this->assertCount(120, array_unique($allSupplierIds));

        // Supplier due filter & cost masking enforcement
        $dueOnly = $this->withToken($costViewer->api_token)
            ->getJson('/api/suppliers?page=1&per_page=50&due=with_due&sort_by=due&sort_order=desc');
        $dueOnly->assertStatus(200)
            ->assertJsonPath('total', 60)
            ->assertJsonPath('data.0.name', 'Supplier 120');

        $maskedSuppliers = $this->withToken($restrictedViewer->api_token)
            ->getJson('/api/suppliers?page=1&per_page=50&due=with_due&sort_by=due&sort_order=desc');
        $maskedSuppliers->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('cost_masked', true)
            ->assertJsonPath('summary.total_balance_due', 0);
        $this->assertNull($maskedSuppliers->json('data.0.balance_due'));

        // Supplier Categories 3-page keyset pagination (50 -> 50 -> 20)
        $cp1 = $this->withToken($costViewer->api_token)
            ->getJson('/api/supplier-categories?page=1&per_page=50&sort_by=name&sort_order=asc');
        $cp1->assertStatus(200)
            ->assertJsonPath('total', 120)
            ->assertJsonPath('cost_masked', false)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.has_more', true)
            ->assertJsonPath('data.0.name', 'Sup Category 001')
            ->assertJsonPath('data.0.suppliers_count', 1);
        $this->assertCount(50, $cp1->json('data'));

        $cp2 = $this->withToken($costViewer->api_token)
            ->getJson('/api/supplier-categories?page=2&per_page=50&sort_by=name&sort_order=asc&known_total=120&cursor=' . urlencode($cp1->json('pagination.next_cursor')));
        $cp2->assertStatus(200)
            ->assertJsonPath('pagination.has_more', true)
            ->assertJsonPath('data.0.name', 'Sup Category 051');

        $cp3 = $this->withToken($costViewer->api_token)
            ->getJson('/api/supplier-categories?page=3&per_page=50&sort_by=name&sort_order=asc&known_total=120&cursor=' . urlencode($cp2->json('pagination.next_cursor')));
        $cp3->assertStatus(200)->assertJsonPath('pagination.has_more', false);
        $this->assertCount(20, $cp3->json('data'));

        $allCatIds = array_merge(
            array_column($cp1->json('data'), 'id'),
            array_column($cp2->json('data'), 'id'),
            array_column($cp3->json('data'), 'id')
        );
        $this->assertCount(120, array_unique($allCatIds));

        // Supplier category ap_due sort & due filter + cost masking + compact + legacy
        $catDue = $this->withToken($costViewer->api_token)
            ->getJson('/api/supplier-categories?page=1&per_page=50&due=has_due&sort_by=ap_due&sort_order=desc');
        $catDue->assertStatus(200)
            ->assertJsonPath('total', 60)
            ->assertJsonPath('data.0.name', 'Sup Category 120');

        $maskedCats = $this->withToken($restrictedViewer->api_token)
            ->getJson('/api/supplier-categories?page=1&per_page=50');
        $maskedCats->assertStatus(200)->assertJsonPath('cost_masked', true);
        $this->assertNull($maskedCats->json('data.0.total_due'));

        $compactCats = $this->withToken($costViewer->api_token)->getJson('/api/supplier-categories?compact=1');
        $compactCats->assertStatus(200);
        $this->assertCount(120, $compactCats->json('data'));

        $legacyCats = $this->withToken($costViewer->api_token)->getJson('/api/supplier-categories');
        $legacyCats->assertStatus(200);
        $this->assertCount(120, $legacyCats->json('data'));
    }

    public function test_compact_customer_dropdown_50_per_page_search_accounting_fields_and_quotation_update_rbac(): void
    {
        $quotationEditor = $this->createUserWithPermissions(['quotations.update']);

        for ($i = 1; $i <= 65; $i++) {
            Customer::create([
                'customer_id' => sprintf('CUST-%04d', $i),
                'name' => sprintf('Alpha Buyer %03d', $i),
                'phone' => sprintf('0945000%04d', $i),
                'email' => sprintf('buyer%03d@retail.mm', $i),
                'tier' => $i % 2 === 0 ? 'VIP Gold' : 'General',
                'credit_limit' => $i * 10000.0,
                'status' => 'Active',
            ]);
        }
        Customer::create([
            'customer_id' => 'CUST-WALKIN',
            'name' => 'Walk-in Customer',
            'phone' => '0900000000',
            'email' => 'walkin@retail.mm',
            'tier' => 'General',
            'credit_limit' => 0.0,
            'status' => 'Active',
        ]);

        // 1. quotations.update permission can load compact 50-per-page customers (page 1 -> 50, page 2 -> 16)
        $p1 = $this->withToken($quotationEditor->api_token)
            ->getJson('/api/customers?compact=1&page=1&per_page=50&status=Active');
        $p1->assertStatus(200)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p1->json('data'));
        $this->assertArrayHasKey('email', $p1->json('data.0'));
        $this->assertArrayHasKey('credit_limit', $p1->json('data.0'));

        $p2 = $this->withToken($quotationEditor->api_token)
            ->getJson('/api/customers?compact=1&page=2&per_page=50&status=Active');
        $p2->assertStatus(200)->assertJsonPath('pagination.has_more', false);
        $this->assertCount(16, $p2->json('data'));

        // 2. Punctuation-tolerant search: hyphenated phone, email, folded name/code
        $hyphenPhone = $this->withToken($quotationEditor->api_token)
            ->getJson('/api/customers?compact=1&page=1&per_page=50&status=Active&search=' . urlencode('09-4500-00065'));
        $hyphenPhone->assertStatus(200);
        $this->assertCount(1, $hyphenPhone->json('data'));
        $this->assertSame('Alpha Buyer 065', $hyphenPhone->json('data.0.name'));

        $emailRes = $this->withToken($quotationEditor->api_token)
            ->getJson('/api/customers?compact=1&page=1&per_page=50&status=Active&search=' . urlencode('buyer062@retail.mm'));
        $emailRes->assertStatus(200);
        $this->assertCount(1, $emailRes->json('data'));
        $this->assertSame('Alpha Buyer 062', $emailRes->json('data.0.name'));

        $foldedWalkin = $this->withToken($quotationEditor->api_token)
            ->getJson('/api/customers?compact=1&page=1&per_page=50&status=Active&search=' . urlencode('walkin'));
        $foldedWalkin->assertStatus(200);
        $this->assertSame('Walk-in Customer', $foldedWalkin->json('data.0.name'));
    }
}
