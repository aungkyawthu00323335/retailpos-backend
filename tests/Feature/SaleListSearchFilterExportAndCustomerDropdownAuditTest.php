<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SaleListSearchFilterExportAndCustomerDropdownAuditTest extends TestCase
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

    private function authHeaders(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->api_token];
    }

    public function test_sale_list_tokenized_search_wildcards_amount_phone_split_payment_and_filters(): void
    {
        $admin = $this->makeUser(['sales.view', 'sales.export', 'outlets.view'], 'Super Admin');
        $yangon = Outlet::create(['name' => 'Yangon Main Store', 'is_active' => true]);
        $mandalay = Outlet::create(['name' => 'Mandalay Branch', 'is_active' => true]);
        $admin->outlets()->sync([$yangon->id, $mandalay->id]);

        $custHla = Customer::create([
            'customer_id' => 'CUST-0101',
            'name' => 'Daw Hla Hla',
            'phone' => '+95 9 7911-2233',
            'email' => 'hla@retail.mm',
            'tier' => 'VIP Gold',
            'status' => 'Active',
        ]);
        $custPercent = Customer::create([
            'customer_id' => 'CUST-0102',
            'name' => '100% Pure Trading',
            'phone' => '09440009999',
            'email' => 'pure@retail.mm',
            'tier' => 'Wholesale',
            'status' => 'Active',
        ]);

        $prod = Product::create([
            'name' => 'Premium Arabica Coffee',
            'code' => 'COF-900',
            'stock_quantity' => 20,
            'purchase_price' => 10000,
            'cost_price' => 10000,
            'retail_price' => 15000,
            'selling_price' => 15000,
            'status' => 'Active',
        ]);

        $sale1 = Sale::create([
            'reference_no' => 'SA_2026_0001',
            'customer_id' => $custHla->id,
            'customer_name' => $custHla->name,
            'warehouse_id' => $yangon->id,
            'warehouse_name' => $yangon->name,
            'date' => '2026-10-15 10:30:00',
            'status' => 'Completed',
            'subtotal' => 125000,
            'grand_total' => 125000,
            'paid_amount' => 125000,
            'due_amount' => 500, // Stale legacy due on a Paid row must be treated as 0 in summary/export
            'payment_status' => 'Paid',
            'payment_type' => 'Split Payment',
            'notes' => 'Morning bulk pickup',
            'created_by' => 'Kyaw Swar (Cashier)',
            'user_name' => 'Kyaw Swar',
            'user_role' => 'Cashier',
        ]);
        SaleItem::create([
            'sale_id' => $sale1->id,
            'product_id' => $prod->id,
            'product_code' => $prod->code,
            'product_name' => $prod->name,
            'variant_name' => 'Dark Roast 500g',
            'unit_price' => 25000,
            'quantity' => 5,
            'tax' => 0,
            'discount' => 0,
            'subtotal' => 125000,
        ]);
        SalePayment::create([
            'sale_id' => $sale1->id,
            'reference_no' => 'PAY-SPLIT-01',
            'payment_date' => '2026-10-15 10:30:00',
            'payment_type' => 'Cash',
            'amount' => 75000,
        ]);
        SalePayment::create([
            'sale_id' => $sale1->id,
            'reference_no' => 'PAY-SPLIT-02',
            'payment_date' => '2026-10-15 10:30:00',
            'payment_type' => 'KBZPay',
            'amount' => 50000,
        ]);

        $sale2 = Sale::create([
            'reference_no' => 'SL-2026-0002',
            'customer_id' => $custPercent->id,
            'customer_name' => $custPercent->name,
            'warehouse_id' => $mandalay->id,
            'warehouse_name' => $mandalay->name,
            'date' => '2026-10-20 14:15:00',
            'status' => 'Completed',
            'subtotal' => 300000,
            'grand_total' => 300000,
            'paid_amount' => 0,
            'due_amount' => 300000,
            'payment_status' => 'Unpaid',
            'payment_type' => '',
            'notes' => 'Credit invoice net 14',
            'created_by' => 'Su Su',
            'user_name' => 'Su Su',
            'user_role' => 'Manager',
        ]);

        $sale3 = Sale::create([
            'reference_no' => 'SA_2026_0003',
            'customer_id' => $custHla->id,
            'customer_name' => $custHla->name,
            'warehouse_id' => $yangon->id,
            'warehouse_name' => $yangon->name,
            'date' => '2026-10-22 09:00:00',
            'status' => 'Voided',
            'subtotal' => 90000,
            'grand_total' => 90000,
            'paid_amount' => 0,
            'due_amount' => 90000,
            'payment_status' => 'Unpaid',
            'payment_type' => '',
            'void_reason' => 'Duplicate entry mistake',
            'created_by' => 'Kyaw Swar',
            'user_name' => 'Kyaw Swar',
            'user_role' => 'Cashier',
        ]);

        // 1. Literal '%' wildcard must be escaped and match ONLY '100% Pure Trading'
        $respWildcard = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sales?search=' . urlencode('100%'));
        $respWildcard->assertOk();
        $this->assertSame(['SL-2026-0002'], array_column($respWildcard->json('data'), 'reference_no'));

        // 2. Hyphen/underscore folded reference + multi-word token AND search (even with SA_ prefix!)
        $respMulti = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sales?search=' . urlencode('SA-2026-0001 Hla'));
        $respMulti->assertOk();
        $this->assertSame(['SA_2026_0001'], array_column($respMulti->json('data'), 'reference_no'));

        // 3. Comma-formatted numeric amount search
        $respAmount = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sales?search=' . urlencode('125,000'));
        $respAmount->assertOk();
        $this->assertSame(['SA_2026_0001'], array_column($respAmount->json('data'), 'reference_no'));

        // 4. Customer normalized phone digits search (local 09... matches stored '+95 9 ...')
        $respPhone = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sales?search=0979112233');
        $respPhone->assertOk();
        $this->assertCount(2, $respPhone->json('data'));

        // 5. Variant name & split payment leg search & void_reason search
        $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sales?search=' . urlencode('Dark Roast'))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sales?search=KBZPay')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sales?search=' . urlencode('Duplicate entry'))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // 6. Payment type filter matches split-payment leg case-insensitively
        $respPayType = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sales?payment_type=kbzpay');
        $respPayType->assertOk();
        $this->assertSame(['SA_2026_0001'], array_column($respPayType->json('data'), 'reference_no'));

        // 7. Staff filter normalizes '(Role)' suffix both ways ('Kyaw Swar' & 'Kyaw Swar (Cashier)')
        $respStaffPlain = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sales?created_by=' . urlencode('Kyaw Swar'));
        $respStaffPlain->assertOk();
        $this->assertCount(2, $respStaffPlain->json('data'));

        $respStaffWithRole = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sales?created_by=' . urlencode('Kyaw Swar (Cashier)'));
        $respStaffWithRole->assertOk();
        $this->assertCount(2, $respStaffWithRole->json('data'));

        // 8. Accounting summary parity: excludes Voided sale3 AND ignores stale due_amount=500 on Paid sale1
        $respSummary = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sales');
        $respSummary->assertOk();
        $summary = $respSummary->json('summary');
        $this->assertSame(3, $summary['total_records']);
        $this->assertSame(2, $summary['completed_records']);
        $this->assertSame(1, $summary['excluded_records']);
        $this->assertEquals(425000.0, (float) $summary['total_grand_total']);
        $this->assertEquals(125000.0, (float) $summary['total_paid']);
        $this->assertEquals(300000.0, (float) $summary['total_due']);
    }

    public function test_sale_export_csv_security_accounting_totals_payment_type_and_rbac(): void
    {
        $admin = $this->makeUser(['sales.view', 'sales.export', 'outlets.view'], 'Super Admin');
        $viewerOnly = $this->makeUser(['sales.view'], 'Viewer');
        $outlet = Outlet::create(['name' => 'Yangon HQ', 'is_active' => true]);
        $admin->outlets()->sync([$outlet->id]);
        $viewerOnly->outlets()->sync([$outlet->id]);

        // Viewer without sales.export must get 403
        $this->withHeaders($this->authHeaders($viewerOnly))
            ->get('/api/sales/export')
            ->assertStatus(403);

        // Completed Paid sale with CSV formula injection payload & empty date (verifies created_at select fix!)
        Sale::create([
            'reference_no' => 'SA-EXP-001',
            'customer_name' => '=CMD("calc")',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => '',
            'status' => 'Completed',
            'subtotal' => 50000,
            'grand_total' => 50000,
            'paid_amount' => 50000,
            'due_amount' => 1000, // Stale due on Paid row -> exported as 0
            'payment_status' => 'Paid',
            'payment_type' => 'KBZPay',
            'notes' => "\t+SUM(A1:A2)",
            'created_by' => 'Admin (Super Admin)',
            'user_role' => 'Super Admin',
        ]);

        // Completed Unpaid credit sale with empty payment_type -> must export 'Credit', NEVER 'Cash'!
        Sale::create([
            'reference_no' => 'SA-EXP-002',
            'customer_name' => 'Credit Buyer',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => '2026-10-18 11:00:00',
            'status' => 'Completed',
            'subtotal' => 80000,
            'grand_total' => 80000,
            'paid_amount' => 0,
            'due_amount' => 80000,
            'payment_status' => 'Unpaid',
            'payment_type' => '',
            'created_by' => 'Admin',
            'user_role' => 'Super Admin',
        ]);

        // Voided sale with empty payment_type -> must export 'N/A' and be EXCLUDED from accounting totals!
        Sale::create([
            'reference_no' => 'SA-EXP-003',
            'customer_name' => 'Void Buyer',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => '2026-10-18 12:00:00',
            'status' => 'Voided',
            'subtotal' => 999999,
            'grand_total' => 999999,
            'paid_amount' => 0,
            'due_amount' => 999999,
            'payment_status' => 'Unpaid',
            'payment_type' => '',
            'created_by' => 'Admin',
            'user_role' => 'Super Admin',
        ]);

        $resp = $this->withHeaders($this->authHeaders($admin))
            ->get('/api/sales/export?sort_by=reference&sort_order=asc');
        $resp->assertOk();

        ob_start();
        $resp->sendContent();
        $csv = ob_get_clean();

        $this->assertTrue(str_starts_with($csv, "\xEF\xBB\xBF"));
        // Formula injection neutralized
        $this->assertStringContainsString("'=CMD(\"\"calc\"\")", $csv);
        $this->assertStringContainsString("'\t+SUM(A1:A2)", $csv);

        $rows = [];
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, substr($csv, 3));
        rewind($handle);
        while (($line = fgetcsv($handle)) !== false) {
            if ($line !== [null] && count($line) > 0) {
                $rows[] = $line;
            }
        }
        fclose($handle);

        $dataByRef = [];
        $totalRow = null;
        foreach ($rows as $r) {
            if (($r[1] ?? '') === 'SA-EXP-001' || ($r[1] ?? '') === 'SA-EXP-002' || ($r[1] ?? '') === 'SA-EXP-003') {
                $dataByRef[$r[1]] = $r;
            }
            if (($r[0] ?? '') === 'TOTAL') {
                $totalRow = $r;
            }
        }

        $this->assertArrayHasKey('SA-EXP-001', $dataByRef);
        $this->assertSame('0', $dataByRef['SA-EXP-001'][7]); // Paid sale due = 0
        $this->assertNotSame('', $dataByRef['SA-EXP-001'][12]); // created_at fallback populated cleanly

        $this->assertSame('Credit', $dataByRef['SA-EXP-002'][9]); // NOT 'Cash'!
        $this->assertSame('N/A', $dataByRef['SA-EXP-003'][9]); // NOT 'Cash'!

        $this->assertNotNull($totalRow);
        $this->assertSame('3 Orders (2 Completed)', $totalRow[1]);
        $this->assertSame('130000', $totalRow[5]); // 50k + 80k (Voided 999,999 excluded!)
        $this->assertSame('50000', $totalRow[6]);
        $this->assertSame('80000', $totalRow[7]);
    }

    public function test_customer_compact_dropdown_pagination_50_per_page_search_duplicates_and_net_total_due(): void
    {
        $user = $this->makeUser(['sales.create', 'customers.view'], 'Cashier');

        for ($i = 1; $i <= 55; $i++) {
            Customer::create([
                'customer_id' => sprintf('CUST-%04d', $i),
                'name' => sprintf('Buyer %04d', $i),
                'phone' => sprintf('0979000%04d', $i),
                'email' => "buyer{$i}@retail.mm",
                'tier' => $i === 52 ? 'Wholesale' : 'Regular',
                'credit_limit' => 200000,
                'status' => 'Active',
            ]);
        }

        // Duplicate-name customers (must BOTH appear with distinct IDs)
        $dup1 = Customer::create([
            'customer_id' => 'CUST-9001',
            'name' => 'U Aung Kyaw',
            'phone' => '09551110001',
            'tier' => 'Regular',
            'credit_limit' => 100000,
            'status' => 'Active',
        ]);
        $dup2 = Customer::create([
            'customer_id' => 'CUST-9002',
            'name' => 'U Aung Kyaw',
            'phone' => '09551110002',
            'tier' => 'VIP Gold',
            'credit_limit' => 500000,
            'status' => 'Active',
        ]);
        // Inactive customer must be excluded when status=Active
        Customer::create([
            'customer_id' => 'CUST-9999',
            'name' => 'Archived Buyer',
            'phone' => '09999999999',
            'status' => 'Inactive',
        ]);

        // Seed real AR balance for $dup1: gross due 75,000 - return credit 15,000 = 60,000 net due
        // (plus Voided 50,000 and Paid stale due 9,000 must be ignored!)
        Sale::create([
            'reference_no' => 'SA-AR-01',
            'customer_id' => $dup1->id,
            'customer_name' => $dup1->name,
            'warehouse_name' => 'Main',
            'date' => '2026-10-10 10:00:00',
            'status' => 'Completed',
            'grand_total' => 100000,
            'paid_amount' => 25000,
            'due_amount' => 75000,
            'payment_status' => 'Partial',
            'payment_type' => 'Cash',
        ]);
        Sale::create([
            'reference_no' => 'SA-AR-VOID',
            'customer_id' => $dup1->id,
            'customer_name' => $dup1->name,
            'warehouse_name' => 'Main',
            'date' => '2026-10-11 10:00:00',
            'status' => 'Voided',
            'grand_total' => 50000,
            'paid_amount' => 0,
            'due_amount' => 50000,
            'payment_status' => 'Unpaid',
        ]);
        Sale::create([
            'reference_no' => 'SA-AR-PAID',
            'customer_id' => $dup1->id,
            'customer_name' => $dup1->name,
            'warehouse_name' => 'Main',
            'date' => '2026-10-12 10:00:00',
            'status' => 'Completed',
            'grand_total' => 20000,
            'paid_amount' => 20000,
            'due_amount' => 9000,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SaleReturn::create([
            'reference_no' => 'SR-AR-01',
            'customer_id' => $dup1->id,
            'customer_name' => $dup1->name,
            'warehouse_name' => 'Main',
            'date' => '2026-10-13 10:00:00',
            'status' => 'Completed',
            'grand_total' => 15000,
            'paid_amount' => 0,
            'due_amount' => 15000,
            'payment_status' => 'Unpaid',
            'payment_type' => 'Credit',
        ]);

        // Page 1 returns 50 rows with has_more=true
        $page1 = $this->withHeaders($this->authHeaders($user))
            ->getJson('/api/customers?compact=1&page=1&per_page=50&status=Active');
        $page1->assertOk();
        $this->assertCount(50, $page1->json('data'));
        $this->assertTrue($page1->json('pagination.has_more'));
        $this->assertSame(50, $page1->json('pagination.per_page'));

        // Page 2 returns remaining 7 active rows (55 + 2 duplicates - 50 = 7) with has_more=false
        $page2 = $this->withHeaders($this->authHeaders($user))
            ->getJson('/api/customers?compact=1&page=2&per_page=50&status=Active');
        $page2->assertOk();
        $this->assertCount(7, $page2->json('data'));
        $this->assertFalse($page2->json('pagination.has_more'));

        // Duplicate names BOTH returned + accurate net total_due attached
        $dupSearch = $this->withHeaders($this->authHeaders($user))
            ->getJson('/api/customers?compact=1&page=1&per_page=50&status=Active&search=' . urlencode('U Aung Kyaw'));
        $dupSearch->assertOk();
        $dupRows = collect($dupSearch->json('data'))->keyBy('id');
        $this->assertCount(2, $dupRows);
        $this->assertEquals(60000.0, (float) $dupRows[$dup1->id]['total_due']);
        $this->assertEquals(0.0, (float) $dupRows[$dup2->id]['total_due']);

        // Pasted dropdown label with bullet '•' finds exact record
        $bulletSearch = $this->withHeaders($this->authHeaders($user))
            ->getJson('/api/customers?compact=1&page=1&per_page=50&status=Active&search=' . urlencode('U Aung Kyaw • 09551110002'));
        $bulletSearch->assertOk();
        $this->assertSame([$dup2->id], array_column($bulletSearch->json('data'), 'id'));

        // Search by '#<id>' finds exact record
        $idSearch = $this->withHeaders($this->authHeaders($user))
            ->getJson('/api/customers?compact=1&page=1&per_page=50&status=Active&search=' . urlencode('#' . $dup1->id));
        $idSearch->assertOk();
        $this->assertContains($dup1->id, array_column($idSearch->json('data'), 'id'));
    }
}
