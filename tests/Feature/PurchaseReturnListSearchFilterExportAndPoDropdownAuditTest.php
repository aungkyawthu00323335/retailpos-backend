<?php

namespace Tests\Feature;

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Role;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchaseReturnListSearchFilterExportAndPoDropdownAuditTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $permissions, string $roleName = 'Audit Role'): User
    {
        $role = Role::create([
            'name' => $roleName . ' ' . Str::random(4),
            'slug' => Str::slug($roleName) . '-' . Str::lower(Str::random(6)),
            'permissions' => $permissions,
        ]);

        return User::create([
            'user_id' => 'USR-' . Str::upper(Str::random(6)),
            'name' => 'Audit Accountant',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'phone' => '+95900000000',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'role' => $role->name,
            'branch' => 'All Branches',
            'api_token' => Str::random(40),
            'status' => 'Active',
        ]);
    }

    public function test_purchase_return_list_tokenized_search_filters_no_digit_bleed_and_cost_rbac(): void
    {
        $admin = $this->makeUser([
            'purchase_returns.view',
            'purchase_returns.export',
            'products.view_cost',
            'outlets.view',
        ], 'Super Admin');

        $costBlind = $this->makeUser([
            'purchase_returns.view',
            'purchase_returns.export',
            'outlets.view',
        ], 'Warehouse Clerk');

        $yangon = Outlet::create(['name' => 'Yangon Central Branch', 'is_active' => true]);
        $mandalay = Outlet::create(['name' => 'Mandalay North Branch', 'is_active' => true]);
        $admin->outlets()->sync([$yangon->id, $mandalay->id]);
        $costBlind->outlets()->sync([$yangon->id, $mandalay->id]);

        $supApex = Supplier::create(['name' => 'Apex Global Wholesale', 'phone' => '09790000101', 'status' => 'Active']);
        $supOne = Supplier::create(['name' => 'Supplier 1 Trading', 'phone' => '09790000102', 'status' => 'Active']);

        PurchaseReturn::create([
            'reference_no' => 'PR_0025000',
            'purchase_reference_no' => 'PO_0010785',
            'supplier_id' => $supApex->id,
            'supplier_name' => $supApex->name,
            'warehouse_id' => $yangon->id,
            'outlet_id' => $yangon->id,
            'warehouse_name' => $yangon->name,
            'date' => '2026-12-01 10:00:00',
            'status' => 'Completed',
            'subtotal' => 23700,
            'grand_total' => 23700,
            'paid_amount' => 23700,
            'due_amount' => 0,
            'payment_status' => 'Paid',
            'payment_type' => 'Split Payment',
            'payments_payload' => json_encode([
                ['payment_type' => 'Cash', 'amount' => 10000],
                ['payment_type' => 'KBZPay', 'amount' => 13700],
            ]),
            'return_reason' => '',
            'notes' => 'Excess Shipment Return - broken outer seal',
            'created_by' => 'Admin (Super Admin)',
            'user_name' => 'Admin',
            'user_role' => 'Super Admin',
        ]);

        PurchaseReturn::create([
            'reference_no' => 'PR_0025001',
            'purchase_reference_no' => 'PO_0010790',
            'supplier_id' => $supApex->id,
            'supplier_name' => $supApex->name,
            'warehouse_id' => $mandalay->id,
            'outlet_id' => $mandalay->id,
            'warehouse_name' => $mandalay->name,
            'date' => '2026-12-02 11:00:00',
            'status' => 'Pending',
            'subtotal' => 15000,
            'grand_total' => 15000,
            'paid_amount' => 0,
            'due_amount' => 15000,
            'payment_status' => 'Unpaid',
            'payment_type' => 'Credit Note',
            'return_reason' => 'Damaged on Arrival',
            'notes' => 'Pending inspection',
            'created_by' => 'Min (Clerk)',
            'user_name' => 'Min',
            'user_role' => 'Clerk',
        ]);

        PurchaseReturn::create([
            'reference_no' => 'PR_0025099',
            'purchase_reference_no' => 'PO_0010799',
            'supplier_id' => $supOne->id,
            'supplier_name' => $supOne->name,
            'warehouse_id' => $yangon->id,
            'outlet_id' => $yangon->id,
            'warehouse_name' => $yangon->name,
            'date' => '2026-12-03 12:00:00',
            'status' => 'Completed',
            'subtotal' => 40000,
            'grand_total' => 40000,
            'paid_amount' => 10000,
            'due_amount' => 30000,
            'payment_status' => 'Partial',
            'payment_type' => 'WavePay',
            'return_reason' => '',
            'notes' => 'Wrong batch received',
            'created_by' => 'Aye Aye (Manager)',
            'user_name' => 'Aye Aye',
            'user_role' => 'Manager',
        ]);

        // 1. Short display-prefix return ref PR-25000 matches PR_0025000
        $resPrefix = $this->withToken($admin->api_token)
            ->getJson('/api/purchase-returns?search=PR-25000')
            ->assertOk();
        $this->assertSame(['PR_0025000'], array_column($resPrefix->json('data'), 'reference_no'));

        // 2. Short linked PO ref PO-10785 matches purchase_reference_no PO_0010785
        $resPoRef = $this->withToken($admin->api_token)
            ->getJson('/api/purchase-returns?search=PO-10785')
            ->assertOk();
        $this->assertSame(['PR_0025000'], array_column($resPoRef->json('data'), 'reference_no'));

        // 3. Multi-word tokenized search across warehouse + note works
        $resMulti = $this->withToken($admin->api_token)
            ->getJson('/api/purchase-returns?search=' . urlencode('Yangon Excess'))
            ->assertOk();
        $this->assertSame(['PR_0025000'], array_column($resMulti->json('data'), 'reference_no'));

        // 4. "Supplier 1" must NOT falsely match PR_0025001 via stray digit bleed
        $resNoBleed = $this->withToken($admin->api_token)
            ->getJson('/api/purchase-returns?search=' . urlencode('Supplier 1'))
            ->assertOk();
        $this->assertSame(['PR_0025099'], array_column($resNoBleed->json('data'), 'reference_no'));

        // 5. Creator filter "Min" must match Min (Clerk) and NEVER bleed into "Admin"
        $resCreator = $this->withToken($admin->api_token)
            ->getJson('/api/purchase-returns?created_by=Min')
            ->assertOk();
        $this->assertSame(['PR_0025001'], array_column($resCreator->json('data'), 'reference_no'));

        // 6. Payment Method filter matches split payment legs (KBZPay inside Split Payment)
        $resSplitLeg = $this->withToken($admin->api_token)
            ->getJson('/api/purchase-returns?payment_type=KBZPay')
            ->assertOk();
        $this->assertSame(['PR_0025000'], array_column($resSplitLeg->json('data'), 'reference_no'));

        // 7. Comma-formatted amount search works for authorized user, blocked for cost-blind user
        $resAmtAdmin = $this->withToken($admin->api_token)
            ->getJson('/api/purchase-returns?search=' . urlencode('23,700'))
            ->assertOk();
        $this->assertSame(['PR_0025000'], array_column($resAmtAdmin->json('data'), 'reference_no'));

        $resAmtBlind = $this->withToken($costBlind->api_token)
            ->getJson('/api/purchase-returns?search=' . urlencode('23,700'))
            ->assertOk();
        $this->assertSame([], array_column($resAmtBlind->json('data'), 'reference_no'));

        // 8. Export CSV honors filters, totals only posted returns (excludes Pending), and masks cost for blind users
        $exportAdmin = $this->withToken($admin->api_token)
            ->get('/api/purchase-returns/export?warehouse=' . urlencode('  yangon central branch  '))
            ->assertOk();
        $csvAdmin = $exportAdmin->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvAdmin);
        $this->assertStringContainsString('PR_0025000', $csvAdmin);
        $this->assertStringContainsString('PR_0025099', $csvAdmin);
        $this->assertStringNotContainsString('PR_0025001', $csvAdmin);
        $this->assertStringContainsString('TOTAL,"2 Returns"', $csvAdmin);
        // Posted Grand Total = 23700 + 40000 = 63700.00
        $this->assertStringContainsString('63700.00', $csvAdmin);

        $exportBlind = $this->withToken($costBlind->api_token)
            ->get('/api/purchase-returns/export?sort_by=grand_total&sort_order=desc')
            ->assertOk();
        $csvBlind = $exportBlind->streamedContent();
        $this->assertStringContainsString('Protected', $csvBlind);
        $this->assertStringNotContainsString('63700.00', $csvBlind);
    }

    public function test_po_dropdown_compact_ref_loads_50_per_page_and_searches_amount_ref_supplier(): void
    {
        $admin = $this->makeUser([
            'purchases.view',
            'purchase_returns.create',
            'products.view_cost',
            'outlets.view',
        ], 'Super Admin');
        $costBlind = $this->makeUser([
            'purchase_returns.create',
            'outlets.view',
        ], 'Return Clerk');

        $outlet = Outlet::create(['name' => 'defaultwarehouse', 'is_active' => true]);
        $admin->outlets()->sync([$outlet->id]);
        $costBlind->outlets()->sync([$outlet->id]);

        $supplier = Supplier::create(['name' => 'Apex Global Wholesale', 'phone' => '09790000101', 'status' => 'Active']);

        // Seed 55 eligible Received purchases + 2 ineligible Pending/Ordered + 1 ineligible Opening Stock
        for ($i = 1; $i <= 55; $i++) {
            Purchase::create([
                'reference_no' => sprintf('PO_%07d', 25000 + $i),
                'supplier_id' => $supplier->id,
                'supplier_name' => $supplier->name,
                'warehouse_id' => $outlet->id,
                'warehouse_name' => $outlet->name,
                'date' => sprintf('2026-11-%02d 10:00:00', (($i - 1) % 28) + 1),
                'status' => 'Received',
                'grand_total' => $i === 55 ? 778335.00 : (10000 + $i * 100),
                'paid_amount' => 0,
                'due_amount' => $i === 55 ? 778335.00 : (10000 + $i * 100),
                'payment_status' => 'Unpaid',
                'payment_type' => 'Cash',
            ]);
        }
        Purchase::create([
            'reference_no' => 'PO_PENDING_01',
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => '2026-12-01 10:00:00',
            'status' => 'Pending',
            'grand_total' => 999999,
            'payment_status' => 'Unpaid',
            'payment_type' => 'Cash',
        ]);
        Purchase::create([
            'reference_no' => 'PO_OPENING_01',
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => '2026-12-01 10:00:00',
            'status' => 'Received',
            'grand_total' => 888888,
            'payment_status' => 'Paid',
            'payment_type' => 'Opening Stock',
        ]);

        // Page 1: exact 50 items with has_more=true
        $p1 = $this->withToken($admin->api_token)
            ->getJson('/api/purchases?page=1&per_page=50&no_items=1&skip_summary=1&compact_ref=1&return_eligible=1')
            ->assertOk();
        $p1Refs = array_column($p1->json('data'), 'reference_no');
        $this->assertCount(50, $p1Refs);
        $this->assertTrue($p1->json('pagination.has_more'));
        $this->assertNotContains('PO_PENDING_01', $p1Refs);
        $this->assertNotContains('PO_OPENING_01', $p1Refs);

        // Page 2: exact 5 remaining items with has_more=false and zero overlap
        $p2 = $this->withToken($admin->api_token)
            ->getJson('/api/purchases?page=2&per_page=50&no_items=1&skip_summary=1&compact_ref=1&return_eligible=1')
            ->assertOk();
        $p2Refs = array_column($p2->json('data'), 'reference_no');
        $this->assertCount(5, $p2Refs);
        $this->assertFalse($p2->json('pagination.has_more'));
        $this->assertCount(55, array_unique(array_merge($p1Refs, $p2Refs)));

        // Search by comma-formatted amount 778,335 and raw 778335
        $amtRes = $this->withToken($admin->api_token)
            ->getJson('/api/purchases?page=1&per_page=50&no_items=1&skip_summary=1&compact_ref=1&return_eligible=1&search=' . urlencode('778,335'))
            ->assertOk();
        $this->assertSame(['PO_0025055'], array_column($amtRes->json('data'), 'reference_no'));

        // Cost-blind user cannot discover PO by searching amount
        $blindAmt = $this->withToken($costBlind->api_token)
            ->getJson('/api/purchases?page=1&per_page=50&no_items=1&skip_summary=1&compact_ref=1&return_eligible=1&search=778335')
            ->assertOk();
        $this->assertSame([], array_column($blindAmt->json('data'), 'reference_no'));

        // Search by display prefix PU-25055 still finds PO_0025055
        $prefRes = $this->withToken($admin->api_token)
            ->getJson('/api/purchases?page=1&per_page=50&no_items=1&skip_summary=1&compact_ref=1&return_eligible=1&search=PU-25055')
            ->assertOk();
        $this->assertSame(['PO_0025055'], array_column($prefRes->json('data'), 'reference_no'));
    }

    public function test_create_purchase_return_stores_reason_inside_notes_without_separate_return_reason(): void
    {
        $admin = $this->makeUser([
            'purchase_returns.create',
            'purchase_returns.view',
            'purchase_returns.pay',
            'products.view_cost',
            'outlets.view',
        ], 'Super Admin');

        $outlet = Outlet::create(['name' => 'defaultwarehouse', 'is_active' => true]);
        $admin->outlets()->sync([$outlet->id]);

        $supplier = Supplier::create(['name' => 'Apex Global Wholesale', 'phone' => '09790000101', 'status' => 'Active']);
        $product = Product::create([
            'name' => 'Test Bottle',
            'code' => 'BTL-001',
            'stock_quantity' => 20,
            'purchase_price' => 1000,
            'cost_price' => 1000,
            'retail_price' => 1500,
        ]);
        StockBalance::create([
            'warehouse_id' => $outlet->id,
            'product_id' => $product->id,
            'quantity' => 20,
        ]);

        $po = Purchase::create([
            'reference_no' => 'PO_NOTE_ONLY_01',
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => '2026-12-04 10:00:00',
            'status' => 'Received',
            'payment_status' => 'Paid',
            'subtotal' => 20000,
            'grand_total' => 20000,
            'paid_amount' => 20000,
            'due_amount' => 0,
        ]);
        $po->items()->create([
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'quantity' => 20,
            'base_quantity' => 20,
            'conversion_rate' => 1.0,
            'unit_cost' => 1000,
            'base_unit_cost' => 1000,
            'subtotal' => 20000,
        ]);

        $createRes = $this->withToken($admin->api_token)
            ->postJson('/api/purchase-returns', [
                'reference_no' => 'PR_NOTE_ONLY_01',
                'purchase_reference_no' => $po->reference_no,
                'supplier_id' => $supplier->id,
                'supplier_name' => $supplier->name,
                'warehouse_id' => $outlet->id,
                'warehouse_name' => $outlet->name,
                'date' => '2026-12-05 14:00:00',
                'status' => 'Completed',
                'payment_status' => 'Paid',
                'payment_type' => 'Cash',
                'subtotal' => 2000,
                'grand_total' => 2000,
                'paid_amount' => 2000,
                'due_amount' => 0,
                'notes' => 'Broken cap seals on 2 bottles (returned to driver)',
                'return_reason' => '',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'product_code' => $product->code,
                        'product_name' => $product->name,
                        'quantity' => 2,
                        'unit_cost' => 1000,
                        'subtotal' => 2000,
                    ],
                ],
            ])
            ->assertCreated();

        $created = $createRes->json('data');
        $this->assertStringContainsString('Broken cap seals', (string)($created['notes'] ?? ''));
        $this->assertEmpty($created['return_reason'] ?? '');

        // Searching by note text immediately finds this return
        $searchRes = $this->withToken($admin->api_token)
            ->getJson('/api/purchase-returns?search=' . urlencode('Broken cap'))
            ->assertOk();
        $this->assertSame(['PR_NOTE_ONLY_01'], array_column($searchRes->json('data'), 'reference_no'));
    }
}
