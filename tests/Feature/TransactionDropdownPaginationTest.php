<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TransactionDropdownPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithPermissions(array $permissions): User
    {
        $role = Role::create([
            'name' => 'Dropdown Tester Role ' . Str::random(4),
            'slug' => 'dropdown-role-' . Str::lower(Str::random(6)),
            'permissions' => $permissions,
        ]);

        return User::create([
            'name' => 'Dropdown Tester',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'role' => $role->name,
            'api_token' => Str::random(40),
            'is_active' => true,
        ]);
    }

    public function test_customers_compact_paginates_50_per_page_with_multi_token_search_and_legacy_compat(): void
    {
        $user = $this->createUserWithPermissions(['customers.view']);

        for ($i = 1; $i <= 65; $i++) {
            Customer::create([
                'customer_id' => sprintf('CUST-%04d', $i),
                'name' => sprintf('Aye Chan %03d', $i),
                'phone' => sprintf('0979000%04d', $i),
                'tier' => $i === 62 ? 'VIP Platinum' : 'Regular',
                'status' => $i <= 60 ? 'Active' : 'Inactive',
            ]);
        }

        // Page 1 (50 active rows, has_more = true)
        $p1 = $this->withToken($user->api_token)
            ->getJson('/api/customers?compact=1&page=1&per_page=50&status=Active');
        $p1->assertStatus(200)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p1->json('data'));

        // Page 2 (remaining 10 active rows, has_more = false)
        $p2 = $this->withToken($user->api_token)
            ->getJson('/api/customers?compact=1&page=2&per_page=50&status=Active');
        $p2->assertStatus(200)
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.has_more', false);
        $this->assertCount(10, $p2->json('data'));

        $allActiveIds = array_merge(
            array_column($p1->json('data'), 'id'),
            array_column($p2->json('data'), 'id')
        );
        $this->assertCount(60, array_unique($allActiveIds));

        // Multi-token search beyond page 1 (name + phone fragment)
        $search = $this->withToken($user->api_token)
            ->getJson('/api/customers?compact=1&page=1&per_page=50&status=Active&search=' . urlencode('Aye 0059'));
        $search->assertStatus(200)
            ->assertJsonPath('pagination.has_more', false);
        $this->assertCount(1, $search->json('data'));
        $this->assertSame('Aye Chan 059', $search->json('data.0.name'));

        // Legacy unpaginated compact=1 remains intact (all 65 customers)
        $legacy = $this->withToken($user->api_token)->getJson('/api/customers?compact=1');
        $legacy->assertStatus(200);
        $this->assertCount(65, $legacy->json('data'));
    }

    public function test_suppliers_compact_paginates_50_per_page_with_multi_token_search(): void
    {
        $user = $this->createUserWithPermissions(['suppliers.view']);

        for ($i = 1; $i <= 62; $i++) {
            Supplier::create([
                'name' => sprintf('Golden Supply %03d', $i),
                'phone' => sprintf('0945000%04d', $i),
                'category' => $i === 58 ? 'Beverages Wholesale' : 'General',
                'status' => $i <= 58 ? 'Active' : 'Inactive',
            ]);
        }

        $p1 = $this->withToken($user->api_token)
            ->getJson('/api/suppliers?compact=1&page=1&per_page=50&status=Active');
        $p1->assertStatus(200)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p1->json('data'));

        $p2 = $this->withToken($user->api_token)
            ->getJson('/api/suppliers?compact=1&page=2&per_page=50&status=Active');
        $p2->assertStatus(200)
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.has_more', false);
        $this->assertCount(8, $p2->json('data'));

        // Multi-token search across name + category for supplier #58 (beyond page 1)
        $search = $this->withToken($user->api_token)
            ->getJson('/api/suppliers?compact=1&page=1&per_page=50&status=Active&search=' . urlencode('Golden Beverages'));
        $search->assertStatus(200);
        $this->assertCount(1, $search->json('data'));
        $this->assertSame('Golden Supply 058', $search->json('data.0.name'));
    }

    public function test_purchases_compact_ref_and_return_eligible_paginate_50_per_page_with_multi_token_search(): void
    {
        $user = $this->createUserWithPermissions(['purchases.view', 'purchase_returns.create']);

        $warehouse = Outlet::create([
            'name' => 'Yangon Main Depot',
            'is_warehouse' => true,
        ]);
        $user->outlets()->attach($warehouse->id);

        // Seed 58 Received (eligible) + 6 ineligible (Pending/Ordered/Cancelled) POs
        for ($i = 1; $i <= 64; $i++) {
            $status = match (true) {
                $i === 61 || $i === 62 => 'Pending',
                $i === 63 => 'Ordered',
                $i === 64 => 'Cancelled',
                default => 'Received',
            };

            Purchase::create([
                'reference_no' => sprintf('PO_2026_%04d', $i),
                'supplier_name' => $i === 57 ? 'Shwe Myint Mo Trading' : sprintf('Vendor %03d', $i),
                'warehouse_id' => $warehouse->id,
                'warehouse_name' => $warehouse->name,
                'date' => sprintf('2026-11-%02d', (($i - 1) % 28) + 1),
                'status' => $status,
                'subtotal' => 10000,
                'grand_total' => 10000,
                'paid_amount' => 10000,
                'due_amount' => 0,
                'payment_status' => 'Paid',
            ]);
        }

        // Page 1 returns 50 eligible POs only (excludes Pending/Ordered/Cancelled)
        $p1 = $this->withToken($user->api_token)
            ->getJson('/api/purchases?page=1&per_page=50&no_items=1&skip_summary=1&compact_ref=1&return_eligible=1');
        $p1->assertStatus(200)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p1->json('data'));
        foreach ($p1->json('data') as $row) {
            $this->assertSame('Received', $row['status']);
        }

        // Page 2 returns remaining 10 eligible POs (60 total eligible: 1..60)
        $p2 = $this->withToken($user->api_token)
            ->getJson('/api/purchases?page=2&per_page=50&no_items=1&skip_summary=1&compact_ref=1&return_eligible=1');
        $p2->assertStatus(200)
            ->assertJsonPath('pagination.has_more', false);
        $this->assertCount(10, $p2->json('data'));

        // Hyphen/underscore normalization + multi-token search finds PO_2026_0057
        $search = $this->withToken($user->api_token)
            ->getJson('/api/purchases?page=1&per_page=50&no_items=1&skip_summary=1&compact_ref=1&return_eligible=1&search=' . urlencode('PO-2026-0057 Shwe'));
        $search->assertStatus(200);
        $this->assertCount(1, $search->json('data'));
        $this->assertSame('PO_2026_0057', $search->json('data.0.reference_no'));

        // Searching an ineligible PO returns 0 rows when return_eligible=1
        $ineligible = $this->withToken($user->api_token)
            ->getJson('/api/purchases?page=1&per_page=50&no_items=1&skip_summary=1&compact_ref=1&return_eligible=1&search=PO_2026_0064');
        $ineligible->assertStatus(200);
        $this->assertCount(0, $ineligible->json('data'));
    }

    public function test_sales_compact_ref_paginates_50_per_page_with_multi_token_and_hash_id_search(): void
    {
        $user = $this->createUserWithPermissions(['sales.view', 'sale_returns.create']);

        $warehouse = Outlet::create([
            'name' => 'Mandalay Outlet',
            'is_warehouse' => false,
        ]);
        $user->outlets()->attach($warehouse->id);

        $targetSaleId = null;
        for ($i = 1; $i <= 58; $i++) {
            $sale = Sale::create([
                'reference_no' => sprintf('SL_2026_%04d', $i),
                'customer_name' => $i === 55 ? 'Daw Mya Mya' : sprintf('Buyer %03d', $i),
                'warehouse_id' => $warehouse->id,
                'warehouse_name' => $warehouse->name,
                'date' => sprintf('2026-11-%02d 10:00:00', (($i - 1) % 28) + 1),
                'status' => $i <= 56 ? 'Completed' : 'Voided',
                'subtotal' => 25000,
                'grand_total' => 25000,
                'paid_amount' => 25000,
                'due_amount' => 0,
                'payment_status' => 'Paid',
                'payment_type' => 'Cash',
            ]);
            if ($i === 55) {
                $targetSaleId = $sale->id;
            }
        }

        // Page 1 returns 50 completed sales, has_more = true
        $p1 = $this->withToken($user->api_token)
            ->getJson('/api/sales?page=1&per_page=50&status=Completed&no_items=1&skip_summary=1&compact_ref=1');
        $p1->assertStatus(200)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $p1->json('data'));

        // Page 2 returns remaining 6 completed sales, has_more = false
        $p2 = $this->withToken($user->api_token)
            ->getJson('/api/sales?page=2&per_page=50&status=Completed&no_items=1&skip_summary=1&compact_ref=1');
        $p2->assertStatus(200)
            ->assertJsonPath('pagination.has_more', false);
        $this->assertCount(6, $p2->json('data'));

        // Multi-token + hyphen-normalized reference + customer name search
        $search = $this->withToken($user->api_token)
            ->getJson('/api/sales?page=1&per_page=50&status=Completed&no_items=1&skip_summary=1&compact_ref=1&search=' . urlencode('SL-2026-0055 Mya'));
        $search->assertStatus(200);
        $this->assertCount(1, $search->json('data'));
        $this->assertSame('SL_2026_0055', $search->json('data.0.reference_no'));

        // Leading #ID search
        $byId = $this->withToken($user->api_token)
            ->getJson('/api/sales?page=1&per_page=50&status=Completed&no_items=1&skip_summary=1&compact_ref=1&search=' . urlencode('#' . $targetSaleId));
        $byId->assertStatus(200);
        $this->assertSame($targetSaleId, $byId->json('data.0.id'));
    }
}
