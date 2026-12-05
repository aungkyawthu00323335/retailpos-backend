<?php

namespace Tests\Feature;

use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpensePayment;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class Phase4CustomerSupplierExpenseProductExcelTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $wh1;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wh1 = Outlet::create([
            'name' => 'Phase4 Main Outlet',
            'code' => 'P4-MAIN',
            'status' => 'Active',
        ]);

        $adminRole = Role::create([
            'name' => 'Super Admin',
            'slug' => 'super_admin',
            'status' => 'Active',
            'permissions' => ['*'],
        ]);

        $this->admin = User::create([
            'name' => 'Phase4 Admin',
            'email' => 'phase4.admin@test.local',
            'password' => bcrypt('password123'),
            'role_id' => $adminRole->id,
            'role' => 'Super Admin',
            'status' => 'Active',
            'api_token' => Str::random(60),
        ]);
    }

    private function createScopedUser(string $roleName, array $permissions): User
    {
        $role = Role::create([
            'name' => $roleName,
            'slug' => Str::slug($roleName) . '-' . Str::random(4),
            'status' => 'Active',
            'permissions' => $permissions,
        ]);

        $user = User::create([
            'name' => $roleName . ' User',
            'email' => Str::slug($roleName) . '.' . Str::random(5) . '@test.local',
            'password' => bcrypt('password123'),
            'role_id' => $role->id,
            'role' => $roleName,
            'status' => 'Active',
            'api_token' => Str::random(60),
        ]);
        $user->outlets()->sync([$this->wh1->id]);
        return $user;
    }

    private function makeTempXlsx(array $rows, string $filename): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray($rows, null, 'A1');

        $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('p4_', true) . '_' . $filename;
        (new Xlsx($spreadsheet))->save($tmpPath);

        return new UploadedFile(
            $tmpPath,
            $filename,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }

    private function makeTempUtf8Csv(array $rows, string $filename): UploadedFile
    {
        $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('p4_', true) . '_' . $filename;
        $fp = fopen($tmpPath, 'wb');
        fwrite($fp, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($fp, $row, ',', '"', '');
        }
        fclose($fp);

        return new UploadedFile(
            $tmpPath,
            $filename,
            'text/csv',
            null,
            true
        );
    }

    public function test_customer_bulk_import_uses_discount_percentage_generates_customer_id_and_update_blocks_spend_tampering(): void
    {
        $res = $this->withToken($this->admin->api_token)
            ->postJson('/api/customers/bulk-import', [
                'duplicate_strategy' => 'update',
                'customers' => [
                    [
                        'name' => 'Daw Mya Mya',
                        'phone' => '09111222333',
                        'tier' => 'Diamond VIP 2026',
                        'credit_limit' => 500000,
                        'status' => 'Active',
                    ],
                ],
            ])
            ->assertStatus(200);

        $this->assertSame(1, $res->json('summary.imported'));

        $group = CustomerGroup::where('name', 'Diamond VIP 2026')->first();
        $this->assertNotNull($group);
        $this->assertEquals(0.0, (float)$group->discount_percentage);

        $cust = Customer::where('name', 'Daw Mya Mya')->first();
        $this->assertNotNull($cust);
        $this->assertMatchesRegularExpression('/^CUST-\d{5}$/', (string)$cust->customer_id);
        $this->assertEquals(500000.0, (float)$cust->credit_limit);

        // Set real ledger values then attempt to overwrite via PUT /api/customers/{id}
        $cust->update(['total_spent' => 125000.0, 'total_visits' => 7]);
        $this->withToken($this->admin->api_token)
            ->putJson("/api/customers/{$cust->id}", [
                'name' => 'Daw Mya Mya Updated',
                'total_spent' => 99999999.0,
                'total_visits' => 999,
            ])
            ->assertStatus(200);

        $cust->refresh();
        $this->assertSame('Daw Mya Mya Updated', $cust->name);
        $this->assertEquals(125000.0, (float)$cust->total_spent);
        $this->assertSame(7, (int)$cust->total_visits);
    }

    public function test_customer_group_rename_cascades_to_customers_tier(): void
    {
        $group = CustomerGroup::create([
            'name' => 'Old Gold Tier',
            'discount_percentage' => 5,
            'status' => 'Active',
        ]);
        $cust = Customer::create([
            'customer_id' => 'CUST-00010',
            'name' => 'U Ba',
            'phone' => '09222333444',
            'tier' => 'Old Gold Tier',
            'status' => 'Active',
        ]);

        $this->withToken($this->admin->api_token)
            ->putJson("/api/customer-groups/{$group->id}", [
                'name' => 'Platinum Elite Tier',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.members_count', 1);

        $cust->refresh();
        $this->assertSame('Platinum Elite Tier', $cust->tier);
    }

    public function test_supplier_category_masks_ap_total_due_for_cost_blind_users(): void
    {
        $cat = SupplierCategory::create([
            'name' => 'Beverage Wholesalers',
            'status' => 'Active',
        ]);
        Supplier::create([
            'name' => 'Yangon Drinks Co.',
            'phone' => '09333444555',
            'category' => 'Beverage Wholesalers',
            'balance_due' => 450000.0,
            'status' => 'Active',
        ]);

        $costBlind = $this->createScopedUser('Catalog Staff', [
            'supplier_categories.view',
            'supplier_categories.update',
            'suppliers.view',
        ]);

        $indexRes = $this->withToken($costBlind->api_token)
            ->getJson('/api/supplier-categories')
            ->assertStatus(200);

        $this->assertNull($indexRes->json('summary.total_ap_due'));
        $this->assertTrue($indexRes->json('summary.cost_masked'));
        $this->assertNull($indexRes->json('data.0.total_due'));
        $this->assertTrue($indexRes->json('data.0.cost_masked'));

        $showRes = $this->withToken($costBlind->api_token)
            ->getJson("/api/supplier-categories/{$cat->id}")
            ->assertStatus(200);
        $this->assertNull($showRes->json('data.total_due'));

        // Admin with cost view sees full AP total
        $adminRes = $this->withToken($this->admin->api_token)
            ->getJson('/api/supplier-categories')
            ->assertStatus(200);
        $this->assertEquals(450000.0, (float)$adminRes->json('summary.total_ap_due'));
        $this->assertEquals(450000.0, (float)$adminRes->json('data.0.total_due'));
    }

    public function test_customer_and_supplier_parse_spreadsheet_endpoints_parse_real_xlsx(): void
    {
        $custFile = $this->makeTempXlsx([
            ['Customer Name', 'Phone', 'Email', 'Customer Group', 'Status'],
            ['Ko Zin', '09444555666', 'kozin@example.com', 'Gold VIP', 'Active'],
        ], 'customers.xlsx');

        $custRes = $this->withToken($this->admin->api_token)
            ->post('/api/customers/parse-spreadsheet', ['file' => $custFile])
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('row_count', 1);
        $this->assertStringContainsString('Ko Zin', (string)$custRes->json('csv_text'));

        $supFile = $this->makeTempXlsx([
            ['Supplier Name', 'Phone', 'Category', 'Payment Terms'],
            ['Mandalay Foods', '09555666777', 'Food & Beverage', 'Net 15 Days'],
        ], 'suppliers.xlsx');

        $supRes = $this->withToken($this->admin->api_token)
            ->post('/api/suppliers/parse-spreadsheet', ['file' => $supFile])
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('row_count', 1);
        $this->assertStringContainsString('Mandalay Foods', (string)$supRes->json('csv_text'));
    }

    public function test_customer_and_supplier_csv_exports_neutralize_formula_injection(): void
    {
        Customer::create([
            'customer_id' => 'CUST-00099',
            'name' => '=CMD|\' /C calc\'!A0',
            'phone' => '09123456789',
            'tier' => 'Silver Regular',
            'notes' => '+1+1',
            'status' => 'Active',
        ]);
        Supplier::create([
            'name' => '@SUM(A1:A10)',
            'phone' => '09987654321',
            'category' => 'General',
            'status' => 'Active',
        ]);

        $custExport = $this->withToken($this->admin->api_token)
            ->get('/api/customers/export');
        $custExport->assertStatus(200);
        $custCsv = $custExport->streamedContent();
        $this->assertStringContainsString("'=CMD", $custCsv);
        $this->assertStringContainsString("'+1+1", $custCsv);

        $supExport = $this->withToken($this->admin->api_token)
            ->get('/api/suppliers/export');
        $supExport->assertStatus(200);
        $supCsv = $supExport->streamedContent();
        $this->assertStringContainsString("'@SUM", $supCsv);
    }

    public function test_expense_timezone_normalization_closed_shift_edit_and_update_payment_rbac(): void
    {
        Setting::set('timezone', 'Asia/Yangon');

        $cat = ExpenseCategory::create([
            'name' => 'Utilities',
            'status' => 'Active',
        ]);

        // 1. Store expense with UTC ISO timestamp -> must convert to Asia/Yangon (+06:30) without T/Z (Strictly Fully Paid)
        $storeRes = $this->withToken($this->admin->api_token)
            ->postJson('/api/expenses', [
                'date' => '2026-06-15T18:00:00Z',
                'warehouse_id' => $this->wh1->id,
                'warehouse_name' => $this->wh1->name,
                'expense_category_id' => $cat->id,
                'expense_category_name' => $cat->name,
                'title' => 'Electricity Bill',
                'amount' => 50000,
                'payment_method' => 'Bank Transfer',
            ])
            ->assertStatus(201);

        $storedDate = (string)$storeRes->json('data.date');
        $this->assertSame('2026-06-16 00:30:00', $storedDate);
        $this->assertStringNotContainsString('T', $storedDate);
        $this->assertStringNotContainsString('Z', $storedDate);

        // 2. Closed-shift Cash Expense metadata edit succeeds when preserving id + cash_register_id
        $closedReg = CashRegister::create([
            'reference_no' => 'REG-P4-CLOSED-01',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'user_id' => $this->admin->id,
            'user_name' => $this->admin->name,
            'opening_cash' => 100000,
            'expected_cash' => 80000,
            'closing_cash' => 80000,
            'status' => 'Closed',
            'opened_at' => '2026-06-14 08:00:00',
            'closed_at' => '2026-06-14 20:00:00',
        ]);

        $closedExpense = Expense::create([
            'reference_no' => 'EX-CLOSED-01',
            'date' => '2026-06-14 14:00:00',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'expense_category_id' => $cat->id,
            'expense_category_name' => $cat->name,
            'cash_register_id' => $closedReg->id,
            'title' => 'Original Title',
            'amount' => 20000,
            'paid_amount' => 20000,
            'due_amount' => 0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'status' => 'Completed',
            'details' => 'Old note',
        ]);
        $leg = ExpensePayment::create([
            'expense_id' => $closedExpense->id,
            'cash_register_id' => $closedReg->id,
            'reference_no' => 'PAY-EX-CLOSED-01-1',
            'payment_date' => '2026-06-14 14:00:00',
            'payment_time' => '02:00 PM',
            'payment_type' => 'Cash',
            'amount' => 20000,
            'received_amount' => 20000,
            'change_amount' => 0,
        ]);

        // Edit-only user (no expenses.pay / expenses.delete) CAN edit title/details on closed-shift expense with unchanged payment legs
        $editorOnly = $this->createScopedUser('Expense Editor Only', [
            'expenses.view',
            'expenses.update',
        ]);

        $this->withToken($editorOnly->api_token)
            ->putJson("/api/expenses/{$closedExpense->id}", [
                'title' => 'Corrected Title',
                'details' => 'Updated closed-shift note',
                'amount' => 20000,
                'payments' => [
                    [
                        'id' => $leg->id,
                        'cash_register_id' => $closedReg->id,
                        'payment_type' => 'Cash',
                        'amount' => 20000,
                        'payment_date' => '2026-06-14 14:00:00',
                        'payment_time' => '02:00 PM',
                    ],
                ],
            ])
            ->assertStatus(200);

        $closedExpense->refresh();
        $this->assertSame('Corrected Title', $closedExpense->title);

        // 3. Edit-only user CANNOT modify payment method/legs without expenses.pay -> 403
        $paidExpenseId = $storeRes->json('data.id');
        $this->withToken($editorOnly->api_token)
            ->putJson("/api/expenses/{$paidExpenseId}", [
                'amount' => 50000,
                'payments' => [
                    ['payment_type' => 'KBZPay', 'amount' => 50000],
                ],
            ])
            ->assertStatus(403);

        // 4. User with expenses.update + expenses.pay CAN change payment method, CANNOT wipe existing payment without expenses.delete -> 403
        $payerNoDelete = $this->createScopedUser('Expense Payer Only', [
            'expenses.view',
            'expenses.update',
            'expenses.pay',
        ]);
        $payerRes = $this->withToken($payerNoDelete->api_token)
            ->putJson("/api/expenses/{$paidExpenseId}", [
                'amount' => 50000,
                'payments' => [
                    ['payment_type' => 'KBZPay', 'amount' => 50000],
                ],
            ]);
        $this->assertSame(200, $payerRes->status(), 'Payer update failed: ' . $payerRes->getContent());

        $this->withToken($payerNoDelete->api_token)
            ->putJson("/api/expenses/{$paidExpenseId}", [
                'amount' => 50000,
                'payments' => [],
            ])
            ->assertStatus(403);
    }

    public function test_product_variant_exports_price_change_cost_rbac_tier_preservation_and_excel_comma_parsing(): void
    {
        $varProduct = Product::create([
            'name' => 'Polo T-Shirt',
            'code' => 'POLO-001',
            'sku' => 'POLO-001',
            'has_variants' => true,
            'cost_price' => 5000,
            'retail_price' => 10000,
            'retail_prices' => [10000, 9500],
            'wholesale_price' => 8000,
            'wholesale_prices' => [8000, 7500],
            'stock_quantity' => 35,
            'status' => 'Active',
        ]);
        $variant = ProductVariant::create([
            'product_id' => $varProduct->id,
            'name' => 'Size - Large',
            'sku' => 'POLO-001-L',
            'barcode' => 'POLO-001-L',
            'cost_price' => 5000,
            'selling_price' => 10000,
            'retail_prices' => [10000, 9500],
            'wholesale_price' => 8000,
            'wholesale_prices' => [8000, 7500],
            'is_active' => true,
        ]);
        StockBalance::create([
            'product_id' => $varProduct->id,
            'product_variant_id' => $variant->id,
            'warehouse_id' => $this->wh1->id,
            'quantity' => 35,
        ]);

        // 1. Product CSV export must output real variant stock (35), NOT 0
        $csvExport = $this->withToken($this->admin->api_token)->get('/api/products/export');
        $csvExport->assertStatus(200);
        $csvBody = $csvExport->streamedContent();
        $this->assertStringContainsString('POLO-001-L', $csvBody);
        $this->assertStringContainsString(',35,Active', $csvBody);

        // 2. Product excel-export strictly outputs UTF-8 BOM CSV with real variant stock (35), NOT 0
        $excelCsvExport = $this->withToken($this->admin->api_token)->get('/api/products/excel-export');
        $excelCsvExport->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $excelCsvExport->headers->get('Content-Type'));
        $excelCsvBody = $excelCsvExport->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $excelCsvBody);
        $this->assertStringContainsString('POLO-001-L', $excelCsvBody);
        $this->assertStringContainsString(',35,Active', $excelCsvBody);

        // 3. Cost-blind user downloading CSV price-change template MUST NOT see cost_price (5000)
        $costBlind = $this->createScopedUser('Pricing Clerk', [
            'products.view',
            'products.update',
            'products.import',
            'products.export',
        ]);
        $tplRes = $this->withToken($costBlind->api_token)
            ->get('/api/products/excel-template?type=price_change&format=csv&prefill=1');
        $tplRes->assertStatus(200);
        $tplCsv = $tplRes->streamedContent();
        $this->assertStringContainsString('POLO-001-L', $tplCsv);
        $this->assertStringNotContainsString(',5000,5000,', $tplCsv);

        // 4. Cost-blind user attempting cost mutation in importPriceChanges MUST be blocked (422)
        $costAttemptFile = $this->makeTempUtf8Csv([
            ['Product Code', 'New Cost Price', 'New Retail Price'],
            ['POLO-001-L', '1234', '11000'],
        ], 'price_cost_attempt.csv');
        $this->withToken($costBlind->api_token)
            ->post('/api/products/price-change-import', ['file' => $costAttemptFile])
            ->assertStatus(422);
        $variant->refresh();
        $this->assertEquals(5000.0, (float)$variant->cost_price);

        // 5. Authorized retail price update preserves secondary multi-tier prices ([12000, 9500])
        $retailUpdateFile = $this->makeTempUtf8Csv([
            ['Product Code', 'New Retail Price'],
            ['POLO-001-L', '12000'],
        ], 'price_retail_update.csv');
        $this->withToken($costBlind->api_token)
            ->post('/api/products/price-change-import', ['file' => $retailUpdateFile])
            ->assertStatus(200);
        $variant->refresh();
        $this->assertEquals(12000.0, (float)$variant->selling_price);
        $this->assertEquals([12000.0, 9500.0], array_map('floatval', $variant->retail_prices));

        // 6. New-product UTF-8 CSV import: "8500,8000" MUST NOT corrupt into 85008000, and negative stock MUST fail 422
        $negStockFile = $this->makeTempUtf8Csv([
            ['Product Type', 'Product Code', 'Product Name', 'Category', 'Brand', 'Base Unit', 'Product Cost', 'Retail Price', 'Stock Qty'],
            ['Single', 'NEG-001', 'Bad Stock Item', 'General', 'Generic', 'Piece', '1000', '2000', '-5'],
        ], 'neg_stock.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', ['file' => $negStockFile, 'warehouse_id' => $this->wh1->id])
            ->assertStatus(422);

        $multiTierFile = $this->makeTempUtf8Csv([
            ['Product Type', 'Product Code', 'Product Name', 'Category', 'Brand', 'Base Unit', 'Product Cost', 'Retail Price', 'Wholesale Price', 'Stock Qty'],
            ['Single', 'TIER-001', 'Multi Tier Item', 'General', 'Generic', 'Piece', '4500', '8500,8000', '7500, 7000', '10'],
        ], 'multi_tier.csv');
        $this->withToken($this->admin->api_token)
            ->post('/api/products/excel-import', ['file' => $multiTierFile, 'warehouse_id' => $this->wh1->id])
            ->assertStatus(200);

        $created = Product::where('code', 'TIER-001')->first();
        $this->assertNotNull($created);
        $this->assertEquals(8500.0, (float)$created->retail_price);
        $this->assertEquals(7500.0, (float)$created->wholesale_price);
    }
}
