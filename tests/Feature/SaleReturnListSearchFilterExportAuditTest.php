<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Role;
use App\Models\SaleReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SaleReturnListSearchFilterExportAuditTest extends TestCase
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

    public function test_sale_return_tokenized_search_wildcards_amount_phone_no_json_bleed_and_filters(): void
    {
        $admin = $this->makeUser(['sale_returns.view', 'sale_returns.export', 'outlets.view'], 'Super Admin');
        $yangon = Outlet::create(['name' => 'Yangon Main Store', 'is_active' => true]);
        $mandalay = Outlet::create(['name' => 'Mandalay North Branch', 'is_active' => true]);
        $admin->outlets()->sync([$yangon->id, $mandalay->id]);

        $custHla = Customer::create([
            'customer_id' => 'CUST-2101',
            'name' => 'Daw Hla Hla',
            'phone' => '+95 9 7911-2233',
            'email' => 'hla@retail.mm',
            'tier' => 'VIP Gold',
            'status' => 'Active',
        ]);
        $custPercent = Customer::create([
            'customer_id' => 'CUST-2102',
            'name' => '100% Pure Trading',
            'phone' => '09440008888',
            'email' => 'pure@retail.mm',
            'tier' => 'Wholesale',
            'status' => 'Active',
        ]);

        $prod = Product::create([
            'name' => 'Single Origin Arabica',
            'code' => 'COF-777',
            'barcode' => '885999777',
            'stock_quantity' => 15,
            'purchase_price' => 10000,
            'cost_price' => 10000,
            'retail_price' => 15000,
            'selling_price' => 15000,
            'status' => 'Active',
        ]);

        // 1. Completed Paid return with split refund in payments_payload + stale legacy due_amount=500
        SaleReturn::create([
            'reference_no' => 'SR_2026_0001',
            'sale_reference_no' => 'SA_2026_0500',
            'customer_id' => $custHla->id,
            'customer_name' => $custHla->name,
            'warehouse_id' => $yangon->id,
            'warehouse_name' => $yangon->name,
            'date' => '2026-10-15 10:30:00',
            'status' => 'Completed',
            'subtotal' => 45000,
            'grand_total' => 45000,
            'paid_amount' => 45000,
            'due_amount' => 500, // Stale due on Paid row -> summary/export must treat as 0
            'applied_credit_amount' => 0,
            'payment_status' => 'Paid',
            'payment_type' => 'Split Payment',
            'refund_tender' => 'Split Payment',
            'return_reason' => 'Damaged Seal',
            'notes' => 'Customer brought receipt',
            'items_payload' => json_encode([
                [
                    'product_id' => $prod->id,
                    'product_code' => $prod->code,
                    'product_name' => $prod->name,
                    'variant_name' => 'Medium Roast 250g',
                    'quantity' => 3,
                    'conversion_rate' => 1,
                    'unit_price' => 15000,
                    'tax' => 0,
                    'discount' => 0,
                    'subtotal' => 45000,
                ],
            ]),
            'payments_payload' => json_encode([
                ['payment_type' => 'Cash', 'amount' => 25000, 'reference_no' => 'RF-001'],
                ['payment_type' => 'KBZPay', 'amount' => 20000, 'reference_no' => 'RF-002'],
            ]),
            'created_by' => 'Kyaw Swar (Cashier)',
            'user_name' => 'Kyaw Swar',
            'user_role' => 'Cashier',
        ]);

        // 2. Completed Unpaid return with refund_tender='WavePay' (tests refund_tender matching + applied_credit)
        SaleReturn::create([
            'reference_no' => 'RET-2026-0002',
            'sale_reference_no' => 'SL-2026-0600',
            'customer_id' => $custPercent->id,
            'customer_name' => $custPercent->name,
            'warehouse_id' => $mandalay->id,
            'warehouse_name' => $mandalay->name,
            'date' => '2026-10-18 14:00:00',
            'status' => 'Completed',
            'subtotal' => 120000,
            'grand_total' => 120000,
            'paid_amount' => 0,
            'due_amount' => 90000,
            'applied_credit_amount' => 30000,
            'payment_status' => 'Partial',
            'payment_type' => '',
            'refund_tender' => 'WavePay',
            'return_reason' => 'Wrong Item Delivered',
            'notes' => 'Partial credit applied to invoice',
            'items_payload' => json_encode([
                [
                    'product_id' => 987654,
                    'product_code' => 'TEA-01',
                    'product_name' => 'Green Tea Leaf',
                    'quantity' => 1,
                    'conversion_rate' => 1,
                    'unit_price' => 120000,
                    'tax' => 0,
                    'discount' => 0,
                    'subtotal' => 120000,
                ],
            ]),
            'created_by' => 'Su Su',
            'user_name' => 'Su Su',
            'user_role' => 'Manager',
        ]);

        // 3. Voided return (must be excluded from accounting totals)
        SaleReturn::create([
            'reference_no' => 'SR_2026_0003',
            'sale_reference_no' => 'SA_2026_0700',
            'customer_id' => $custHla->id,
            'customer_name' => $custHla->name,
            'warehouse_id' => $yangon->id,
            'warehouse_name' => $yangon->name,
            'date' => '2026-10-20 09:15:00',
            'status' => 'Voided',
            'subtotal' => 88000,
            'grand_total' => 88000,
            'paid_amount' => 0,
            'due_amount' => 88000,
            'payment_status' => 'Voided',
            'payment_type' => 'Voided',
            'refund_tender' => '',
            'void_reason' => 'Wrong invoice selected',
            'created_by' => 'Kyaw Swar',
            'user_name' => 'Kyaw Swar',
            'user_role' => 'Cashier',
        ]);

        // 1. Literal '%' wildcard must be escaped
        $respWildcard = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?search=' . urlencode('100%'));
        $respWildcard->assertOk();
        $this->assertSame(['RET-2026-0002'], array_column($respWildcard->json('data'), 'reference_no'));

        // 2. Multi-word token AND search with SR_ hyphen/underscore folding
        $respMulti = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?search=' . urlencode('SR-2026-0001 Hla'));
        $respMulti->assertOk();
        $this->assertSame(['SR_2026_0001'], array_column($respMulti->json('data'), 'reference_no'));

        // 3. Linked sale_reference_no hyphen/underscore folding (SA-2026-0500 matches SA_2026_0500)
        $respSaleRef = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?search=SA-2026-0500');
        $respSaleRef->assertOk();
        $this->assertSame(['SR_2026_0001'], array_column($respSaleRef->json('data'), 'reference_no'));

        // 4. Comma-formatted numeric amount search (SQLite & MySQL safe via ROUND(?, 2))
        $respAmount = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?search=' . urlencode('45,000'));
        $respAmount->assertOk();
        $this->assertSame(['SR_2026_0001'], array_column($respAmount->json('data'), 'reference_no'));

        // 5. Local Myanmar phone 09... matches stored '+95 9 ...'
        $respPhone = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?search=0979112233');
        $respPhone->assertOk();
        $this->assertCount(2, $respPhone->json('data'));

        // 6. Zero JSON key bleed: searching 'tax' or 'subtotal' must NOT match raw items_payload keys!
        $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?search=subtotal')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // 7. Zero pure-digit JSON bleed: searching '987654' must NOT match raw items_payload "product_id":987654
        $respNoDigitBleed = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?search=987654');
        $respNoDigitBleed->assertOk()
            ->assertJsonCount(0, 'data');

        // 7b. Real product barcode search via normalized sale_return_items -> products DOES match!
        $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?search=885999777')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // 8. Product name / barcode & split payment leg & void_reason search
        $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?search=' . urlencode('Single Origin'))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?search=KBZPay')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?search=' . urlencode('Wrong invoice selected'))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // 9. payment_type filter matches BOTH split payments_payload leg AND refund_tender column case-insensitively
        $this->assertSame(
            ['SR_2026_0001'],
            array_column(
                $this->withHeaders($this->authHeaders($admin))
                    ->getJson('/api/sale-returns?payment_type=kbzpay')
                    ->assertOk()
                    ->json('data'),
                'reference_no'
            )
        );
        $this->assertSame(
            ['RET-2026-0002'],
            array_column(
                $this->withHeaders($this->authHeaders($admin))
                    ->getJson('/api/sale-returns?payment_type=wavepay')
                    ->assertOk()
                    ->json('data'),
                'reference_no'
            )
        );

        // 10. Staff filter normalizes '(Role)' suffix both ways
        $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?created_by=' . urlencode('Kyaw Swar'))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns?created_by=' . urlencode('Kyaw Swar (Cashier)'))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // 11. Accounting summary excludes Voided return AND ignores stale due=500 on Paid return
        $summary = $this->withHeaders($this->authHeaders($admin))
            ->getJson('/api/sale-returns')
            ->assertOk()
            ->json('summary');
        $this->assertSame(3, $summary['total_records']);
        $this->assertSame(2, $summary['completed_records']);
        $this->assertSame(1, $summary['excluded_records']);
        $this->assertEquals(165000.0, (float) $summary['total_grand_total']);
        $this->assertEquals(45000.0, (float) $summary['total_paid']);
        $this->assertEquals(90000.0, (float) $summary['total_due']);
        $this->assertEquals(30000.0, (float) $summary['total_applied_credit']);
    }

    public function test_sale_return_export_csv_security_accounting_tenders_rbac_and_outlet_scope(): void
    {
        $admin = $this->makeUser(['sale_returns.view', 'sale_returns.export', 'outlets.view'], 'Super Admin');
        $viewerOnly = $this->makeUser(['sale_returns.view'], 'Viewer');
        $branchStaff = $this->makeUser(['sale_returns.view', 'sale_returns.export'], 'Branch Staff');

        $outletA = Outlet::create(['name' => 'Yangon HQ', 'is_active' => true]);
        $outletB = Outlet::create(['name' => 'Mandalay Outlet', 'is_active' => true]);
        $admin->outlets()->sync([$outletA->id, $outletB->id]);
        $viewerOnly->outlets()->sync([$outletA->id]);
        $branchStaff->outlets()->sync([$outletA->id]);

        // Viewer without sale_returns.export -> 403
        $this->withHeaders($this->authHeaders($viewerOnly))
            ->get('/api/sale-returns/export')
            ->assertStatus(403);

        // 1. Completed Paid with formula injection & stale due_amount=900
        SaleReturn::create([
            'reference_no' => 'SR-EXP-001',
            'sale_reference_no' => 'SA-001',
            'customer_name' => '=CMD("calc")',
            'warehouse_id' => $outletA->id,
            'warehouse_name' => $outletA->name,
            'date' => '2026-10-15 10:00:00',
            'status' => 'Completed',
            'subtotal' => 40000,
            'grand_total' => 40000,
            'paid_amount' => 40000,
            'due_amount' => 900,
            'applied_credit_amount' => 0,
            'payment_status' => 'Paid',
            'payment_type' => 'KBZPay',
            'refund_tender' => 'KBZPay',
            'notes' => "\t+SUM(A1:A2)",
            'created_by' => 'Kyaw Swar (Cashier)',
        ]);

        // 2. Completed AR Credit Offset (paid=0, applied_credit=25000, empty tender -> 'Store Credit', NOT 'Cash'!)
        SaleReturn::create([
            'reference_no' => 'SR-EXP-002',
            'sale_reference_no' => 'SA-002',
            'customer_name' => 'Credit Offset Buyer',
            'warehouse_id' => $outletA->id,
            'warehouse_name' => $outletA->name,
            'date' => '2026-10-16 10:00:00',
            'status' => 'Completed',
            'subtotal' => 25000,
            'grand_total' => 25000,
            'paid_amount' => 0,
            'due_amount' => 0,
            'applied_credit_amount' => 25000,
            'payment_status' => 'Paid',
            'payment_type' => '',
            'refund_tender' => '',
            'created_by' => 'Admin',
        ]);

        // 3. Completed Unpaid with empty tender -> 'Credit', NOT 'Cash'!
        SaleReturn::create([
            'reference_no' => 'SR-EXP-003',
            'sale_reference_no' => 'SA-003',
            'customer_name' => 'Unpaid Return Buyer',
            'warehouse_id' => $outletA->id,
            'warehouse_name' => $outletA->name,
            'date' => '2026-10-17 10:00:00',
            'status' => 'Completed',
            'subtotal' => 60000,
            'grand_total' => 60000,
            'paid_amount' => 0,
            'due_amount' => 60000,
            'applied_credit_amount' => 0,
            'payment_status' => '',
            'payment_type' => '',
            'refund_tender' => '',
            'created_by' => 'Admin',
        ]);

        // 4. Voided return -> 'N/A', due=0.00, EXCLUDED from TOTAL row!
        SaleReturn::create([
            'reference_no' => 'SR-EXP-004',
            'sale_reference_no' => 'SA-004',
            'customer_name' => 'Void Buyer',
            'warehouse_id' => $outletA->id,
            'warehouse_name' => $outletA->name,
            'date' => '2026-10-18 10:00:00',
            'status' => 'Voided',
            'subtotal' => 500000,
            'grand_total' => 500000,
            'paid_amount' => 0,
            'due_amount' => 500000,
            'payment_status' => 'Voided',
            'payment_type' => 'Voided',
            'refund_tender' => '',
            'created_by' => 'Admin',
        ]);

        // 5. Other branch return (branchStaff must NEVER see or export this!)
        SaleReturn::create([
            'reference_no' => 'SR-EXP-OTHER-BRANCH',
            'sale_reference_no' => 'SA-999',
            'customer_name' => 'Mandalay Client',
            'warehouse_id' => $outletB->id,
            'warehouse_name' => $outletB->name,
            'date' => '2026-10-19 10:00:00',
            'status' => 'Completed',
            'subtotal' => 70000,
            'grand_total' => 70000,
            'paid_amount' => 70000,
            'due_amount' => 0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'refund_tender' => 'Cash',
            'created_by' => 'Admin',
        ]);

        $resp = $this->withHeaders($this->authHeaders($branchStaff))
            ->get('/api/sale-returns/export?sort_by=reference&sort_order=asc');
        $resp->assertOk();

        ob_start();
        $resp->sendContent();
        $csv = ob_get_clean();

        $this->assertTrue(str_starts_with($csv, "\xEF\xBB\xBF"));
        $this->assertStringNotContainsString('SR-EXP-OTHER-BRANCH', $csv);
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

        $byRef = [];
        $totalRow = null;
        foreach ($rows as $r) {
            if (str_starts_with((string)($r[1] ?? ''), 'SR-EXP-')) {
                $byRef[$r[1]] = $r;
            }
            if (($r[0] ?? '') === 'TOTAL') {
                $totalRow = $r;
            }
        }

        $this->assertCount(4, $byRef);
        // Paid stale due -> 0.00, staff '(Cashier)' stripped to name + role columns
        $this->assertSame('0.00', $byRef['SR-EXP-001'][9]);
        $this->assertSame('Kyaw Swar', $byRef['SR-EXP-001'][12]);
        $this->assertSame('Cashier', $byRef['SR-EXP-001'][13]);
        // Tender accounting guards (never falsely 'Cash')
        $this->assertSame('Store Credit', $byRef['SR-EXP-002'][10]);
        $this->assertSame('Credit', $byRef['SR-EXP-003'][10]);
        $this->assertSame('Unpaid', $byRef['SR-EXP-003'][11]); // derived when empty, NOT 'Completed'!
        $this->assertSame('N/A', $byRef['SR-EXP-004'][10]);
        $this->assertSame('0.00', $byRef['SR-EXP-004'][9]);

        // Totals strictly cover Completed returns in Outlet A (40k + 25k + 60k = 125k; Voided 500k excluded!)
        $this->assertNotNull($totalRow);
        $this->assertSame('4 Returns (3 Completed)', $totalRow[1]);
        $this->assertSame('125000.00', $totalRow[7]);
        $this->assertSame('40000.00', $totalRow[8]);
        $this->assertSame('60000.00', $totalRow[9]);
        $this->assertSame('25000.00', $totalRow[22]);
    }
}
