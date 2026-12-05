<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchaseListSearchFilterExportAndDropdownAuditTest extends TestCase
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

    public function test_purchase_list_tokenized_search_warehouse_prefix_and_no_digit_bleed(): void
    {
        $admin = $this->makeUser([
            'purchases.view',
            'purchases.export',
            'products.view_cost',
            'outlets.view',
        ], 'Super Admin');

        $yangon = Outlet::create(['name' => 'Yangon Central Branch', 'is_active' => true]);
        $mandalay = Outlet::create(['name' => 'Mandalay North Branch', 'is_active' => true]);
        $admin->outlets()->sync([$yangon->id, $mandalay->id]);

        $supApex = Supplier::create(['name' => 'Apex Global Wholesale', 'phone' => '09790000101', 'status' => 'Active']);
        $supAlpha = Supplier::create(['name' => 'Supplier 1 Trading', 'phone' => '09790000102', 'status' => 'Active']);

        $prod = Product::create([
            'name' => 'Jasmine Rice 50kg',
            'code' => 'RICE-050',
            'stock_quantity' => 0,
            'purchase_price' => 50000,
            'cost_price' => 50000,
            'retail_price' => 60000,
        ]);

        $p1 = Purchase::create([
            'reference_no' => 'PO_0025002',
            'supplier_id' => $supApex->id,
            'supplier_name' => $supApex->name,
            'warehouse_id' => $yangon->id,
            'warehouse_name' => $yangon->name,
            'date' => '2026-12-01 10:00:00',
            'status' => 'Received',
            'tax_rate' => 0,
            'tax_amount' => 1000,
            'discount' => 500,
            'shipping' => 200,
            'grand_total' => 50700,
            'paid_amount' => 30000,
            'due_amount' => 20700,
            'payment_status' => 'Partial',
            'payment_type' => 'KBZPay',
            'notes' => 'Priority shipment',
            'created_by' => 'Aye Aye (Manager)',
            'user_name' => 'Aye Aye',
            'user_role' => 'Manager',
        ]);
        PurchaseItem::create([
            'purchase_id' => $p1->id,
            'product_id' => $prod->id,
            'product_code' => $prod->code,
            'product_name' => $prod->name,
            'unit_cost' => 50000,
            'quantity' => 1,
            'subtotal' => 50000,
        ]);

        $p2 = Purchase::create([
            'reference_no' => 'PO_0025011',
            'supplier_id' => $supApex->id,
            'supplier_name' => $supApex->name,
            'warehouse_id' => $mandalay->id,
            'warehouse_name' => $mandalay->name,
            'date' => '2026-12-02 10:00:00',
            'status' => 'Pending',
            'grand_total' => 10000,
            'paid_amount' => 0,
            'due_amount' => 10000,
            'payment_status' => 'Unpaid',
            'payment_type' => 'Cash',
            'created_by' => 'Ko Min (Clerk)',
            'user_name' => 'Ko Min',
            'user_role' => 'Clerk',
        ]);

        $p3 = Purchase::create([
            'reference_no' => 'PO_0025099',
            'supplier_id' => $supAlpha->id,
            'supplier_name' => $supAlpha->name,
            'warehouse_id' => $mandalay->id,
            'warehouse_name' => $mandalay->name,
            'date' => '2026-12-03 10:00:00',
            'status' => 'Received',
            'grand_total' => 20000,
            'paid_amount' => 20000,
            'due_amount' => 0,
            'payment_status' => 'Paid',
            'payment_type' => 'WavePay',
            'created_by' => 'Aye Aye (Manager)',
            'user_name' => 'Aye Aye',
            'user_role' => 'Manager',
        ]);

        // 1. Warehouse name search finds Yangon Central Branch purchase
        $whSearch = $this->withToken($admin->api_token)
            ->getJson('/api/purchases?search=' . urlencode('Yangon Central'));
        $whSearch->assertStatus(200)->assertJsonPath('total', 1);
        $this->assertSame('PO_0025002', $whSearch->json('data.0.reference_no'));

        // 2. "Supplier 1" must ONLY match "Supplier 1 Trading" (PO_0025099), NOT PO_0025011 via stray digit "1"!
        $noDigitBleed = $this->withToken($admin->api_token)
            ->getJson('/api/purchases?search=' . urlencode('Supplier 1'));
        $noDigitBleed->assertStatus(200)->assertJsonPath('total', 1);
        $this->assertSame('PO_0025099', $noDigitBleed->json('data.0.reference_no'));

        // 3. Display prefix tolerance: "PU_0025002" and "PU-25002" match "PO_0025002"
        $prefSearch = $this->withToken($admin->api_token)
            ->getJson('/api/purchases?search=PU_0025002');
        $prefSearch->assertStatus(200)->assertJsonPath('total', 1);
        $this->assertSame('PO_0025002', $prefSearch->json('data.0.reference_no'));

        // 4. Multi-token cross-column search: "Apex KBZPay" -> exact match PO_0025002
        $multiTok = $this->withToken($admin->api_token)
            ->getJson('/api/purchases?search=' . urlencode('Apex KBZPay'));
        $multiTok->assertStatus(200)->assertJsonPath('total', 1);
        $this->assertSame('PO_0025002', $multiTok->json('data.0.reference_no'));

        // 5. Combined case-insensitive filters + Excel export with Payment Type & cost-masking
        $filteredExport = $this->withToken($admin->api_token)
            ->get('/api/purchases/export?warehouse=' . urlencode('yangon central branch') . '&payment_type=KBZPay&status=received');
        $filteredExport->assertStatus(200);
        $csv = $filteredExport->streamedContent();
        $this->assertStringContainsString('Payment Type', $csv);
        $this->assertStringContainsString('PO_0025002', $csv);
        $this->assertStringContainsString(',KBZPay', $csv);
        $this->assertStringNotContainsString('PO_0025011', $csv);
        $this->assertStringNotContainsString('PO_0025099', $csv);
        $this->assertStringContainsString('TOTAL,"1 Purchases"', $csv);

        // 6. Cost-blind user export masks all cost figures as "Protected"
        $costBlind = $this->makeUser(['purchases.view', 'purchases.export'], 'Cost Blind Clerk');
        $costBlind->outlets()->sync([$yangon->id]);
        $maskedCsv = $this->withToken($costBlind->api_token)
            ->get('/api/purchases/export')
            ->assertStatus(200)
            ->streamedContent();
        $this->assertStringContainsString('Protected', $maskedCsv);
        $this->assertStringNotContainsString('50700', $maskedCsv);
    }

    public function test_supplier_and_customer_compact_50_per_page_search_phone_contact_and_rbac(): void
    {
        $buyer = $this->makeUser(['purchases.create', 'purchase_returns.update'], 'Buyer');
        $seller = $this->makeUser(['quotations.create', 'sale_returns.update'], 'Sales Clerk');

        for ($i = 1; $i <= 75; $i++) {
            Supplier::create([
                'name' => sprintf('Supplier %03d Co.', $i),
                'contact_person' => sprintf('Contact %03d', $i),
                'phone' => sprintf('09-790-000-%03d', $i),
                'email' => sprintf('sup%03d@example.com', $i),
                'category' => 'Wholesale',
                'city' => $i === 65 ? 'Mawlamyine' : 'Yangon',
                'status' => 'Active',
            ]);
            Customer::create([
                'customer_id' => sprintf('CUST-%04d', $i),
                'name' => sprintf('Customer %03d Mart', $i),
                'phone' => sprintf('09-450-000-%03d', $i),
                'email' => sprintf('cust%03d@example.com', $i),
                'tier' => 'General',
                'status' => 'Active',
            ]);
        }
        Supplier::create(['name' => 'Inactive Legacy Supplier', 'phone' => '0999999999', 'status' => 'Inactive']);

        // Supplier 50/page pagination: page 1 = 50 (has_more=true), page 2 = 25 (has_more=false), 75 unique active
        $s1 = $this->withToken($buyer->api_token)
            ->getJson('/api/suppliers?compact=1&page=1&per_page=50&status=Active');
        $s1->assertStatus(200)->assertJsonPath('pagination.has_more', true);
        $this->assertCount(50, $s1->json('data'));

        $s2 = $this->withToken($buyer->api_token)
            ->getJson('/api/suppliers?compact=1&page=2&per_page=50&status=Active');
        $s2->assertStatus(200)->assertJsonPath('pagination.has_more', false);
        $this->assertCount(25, $s2->json('data'));

        $allSupIds = array_merge(array_column($s1->json('data'), 'id'), array_column($s2->json('data'), 'id'));
        $this->assertCount(75, array_unique($allSupIds));

        // Supplier search by formatted phone with spaces, contact person, and city beyond page 1 (#65)
        $sPhone = $this->withToken($buyer->api_token)
            ->getJson('/api/suppliers?compact=1&page=1&per_page=50&status=Active&search=' . urlencode('09 790 000 065'));
        $sPhone->assertStatus(200);
        $this->assertCount(1, $sPhone->json('data'));
        $this->assertSame('Supplier 065 Co.', $sPhone->json('data.0.name'));

        $sContact = $this->withToken($buyer->api_token)
            ->getJson('/api/suppliers?compact=1&page=1&per_page=50&status=Active&search=' . urlencode('Contact 065'));
        $sContact->assertStatus(200);
        $this->assertSame('Supplier 065 Co.', $sContact->json('data.0.name'));

        $sCity = $this->withToken($buyer->api_token)
            ->getJson('/api/suppliers?compact=1&page=1&per_page=50&status=Active&search=Mawlamyine');
        $sCity->assertStatus(200);
        $this->assertSame('Supplier 065 Co.', $sCity->json('data.0.name'));

        // Customer search by space-separated phone beyond page 1 (#68)
        $cPhone = $this->withToken($seller->api_token)
            ->getJson('/api/customers?compact=1&page=1&per_page=50&status=Active&search=' . urlencode('09 450 000 068'));
        $cPhone->assertStatus(200);
        $this->assertCount(1, $cPhone->json('data'));
        $this->assertSame('Customer 068 Mart', $cPhone->json('data.0.name'));
    }
}
