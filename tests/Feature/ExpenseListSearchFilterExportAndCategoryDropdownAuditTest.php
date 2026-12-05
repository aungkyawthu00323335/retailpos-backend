<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpensePayment;
use App\Models\Outlet;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExpenseListSearchFilterExportAndCategoryDropdownAuditTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $permissions, string $roleName = 'Audit Role'): User
    {
        $role = Role::create([
            'name' => $roleName === 'Super Admin' ? 'Super Admin' : ($roleName . ' ' . Str::random(4)),
            'slug' => $roleName === 'Super Admin'
                ? 'super-admin-' . Str::lower(Str::random(4))
                : (Str::slug($roleName) . '-' . Str::lower(Str::random(6))),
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

    private function seedExpenses(Outlet $taunggyi, Outlet $mandalay, Outlet $yangon): array
    {
        $e1 = Expense::create([
            'reference_no' => 'EXP_0025000',
            'warehouse_id' => $taunggyi->id,
            'warehouse_name' => $taunggyi->name,
            'expense_category_name' => 'Miscellaneous Operating',
            'title' => 'Miscellaneous Operating - Taunggyi',
            'amount' => 54500.0,
            'paid_amount' => 0.0,
            'due_amount' => 54500.0,
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
            'date' => '2026-11-30 15:41:20',
            'details' => 'Monthly misc branch expenses',
            'created_by' => 'Admin (Super Admin)',
            'user_name' => 'Admin',
            'user_role' => 'Super Admin',
        ]);

        $e2 = Expense::create([
            'reference_no' => 'EXP_0024999',
            'warehouse_id' => $mandalay->id,
            'warehouse_name' => $mandalay->name,
            'expense_category_name' => 'Store Repairs',
            'title' => 'Store Repairs - Mandalay Roof',
            'amount' => 52500.0,
            'paid_amount' => 20000.0,
            'due_amount' => 32500.0,
            'payment_status' => 'Partial',
            'payment_method' => 'Split Payment',
            'date' => '2026-11-29 14:00:00',
            'details' => '=HYPERLINK("http://evil.test","Pay") Roof waterproof patch',
            'created_by' => 'Aye Aye',
            'user_name' => 'Aye Aye',
            'user_role' => 'Manager',
        ]);
        ExpensePayment::create([
            'expense_id' => $e2->id,
            'reference_no' => 'PAY-EXP_0024999-1',
            'payment_date' => '2026-11-29 14:00:00',
            'payment_type' => 'Cash',
            'amount' => 10000.0,
        ]);
        ExpensePayment::create([
            'expense_id' => $e2->id,
            'reference_no' => 'PAY-EXP_0024999-2',
            'payment_date' => '2026-11-29 14:05:00',
            'payment_type' => 'KBZPay',
            'amount' => 10000.0,
        ]);

        $e3 = Expense::create([
            'reference_no' => 'EXP_00125000',
            'warehouse_id' => $yangon->id,
            'warehouse_name' => $yangon->name,
            'expense_category_name' => 'Office Stationery',
            'title' => 'Printer Ink Cartridges',
            'amount' => 18000.0,
            'paid_amount' => 18000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_method' => 'WavePay',
            'date' => '2026-11-25 09:00:00',
            'details' => 'Gate 88 printer ink',
            'created_by' => 'Kyaw_Win',
            'user_name' => 'Kyaw_Win',
            'user_role' => 'Supervisor',
        ]);
        ExpensePayment::create([
            'expense_id' => $e3->id,
            'reference_no' => 'PAY-EXP_00125000-1',
            'payment_date' => '2026-11-25 09:00:00',
            'payment_type' => 'WavePay',
            'amount' => 18000.0,
        ]);

        Expense::create([
            'reference_no' => 'EXP_0024990',
            'warehouse_id' => $yangon->id,
            'warehouse_name' => $yangon->name,
            'expense_category_name' => 'Store Rent',
            'title' => 'Monthly Store Rent',
            'amount' => 100000.0,
            'paid_amount' => 100000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
            'date' => '2026-11-20 08:00:00',
            'details' => 'Wildcard guard row',
            'created_by' => 'KyawXWin',
            'user_name' => 'KyawXWin',
            'user_role' => 'Staff',
        ]);

        return [$e1, $e2, $e3];
    }

    public function test_expense_list_tokenized_search_filters_summary_accounting_and_no_digit_bleed(): void
    {
        $admin = $this->makeUser(['expenses.view', 'expenses.export', 'outlets.view'], 'Super Admin');
        $taunggyi = Outlet::create(['name' => 'Taunggyi Hills Outlet', 'is_active' => true]);
        $mandalay = Outlet::create(['name' => 'Mandalay North Branch', 'is_active' => true]);
        $yangon = Outlet::create(['name' => 'Yangon Central Branch', 'is_active' => true]);
        $admin->outlets()->sync([$taunggyi->id, $mandalay->id, $yangon->id]);

        [$e1, $e2, $e3] = $this->seedExpenses($taunggyi, $mandalay, $yangon);
        $headers = ['Authorization' => 'Bearer ' . $admin->api_token];

        // 1. Reference prefix normalization without false matches on EXP_00125000
        foreach (['EXP-25000', 'EXP_25000', 'EXP_0025000'] as $q) {
            $resp = $this->withHeaders($headers)->getJson('/api/expenses?no_items=1&search=' . urlencode($q));
            $resp->assertOk();
            $refs = collect($resp->json('data'))->pluck('reference_no')->all();
            $this->assertSame(['EXP_0025000'], $refs, "Query {$q} must match only EXP_0025000");
        }

        // 2. Multi-token search (Warehouse + Category)
        $resp = $this->withHeaders($headers)->getJson('/api/expenses?no_items=1&search=' . urlencode('Taunggyi Miscellaneous'));
        $resp->assertOk();
        $this->assertSame(['EXP_0025000'], collect($resp->json('data'))->pluck('reference_no')->all());

        // 3. Explicit #ID search (must not bleed into November '11' dates)
        $resp = $this->withHeaders($headers)->getJson('/api/expenses?no_items=1&search=' . urlencode('#' . $e1->id));
        $resp->assertOk();
        $this->assertSame(['EXP_0025000'], collect($resp->json('data'))->pluck('reference_no')->all());

        // 4. Comma-formatted amount search
        $resp = $this->withHeaders($headers)->getJson('/api/expenses?no_items=1&search=' . urlencode('54,500'));
        $resp->assertOk();
        $this->assertSame(['EXP_0025000'], collect($resp->json('data'))->pluck('reference_no')->all());

        // 5. DD-MM-YYYY date search
        $resp = $this->withHeaders($headers)->getJson('/api/expenses?no_items=1&search=30-11-2026');
        $resp->assertOk();
        $this->assertSame(['EXP_0025000'], collect($resp->json('data'))->pluck('reference_no')->all());

        // 6. Split payment leg search ("KBZPay") finds Split Payment expense
        $resp = $this->withHeaders($headers)->getJson('/api/expenses?no_items=1&search=KBZPay');
        $resp->assertOk();
        $this->assertSame(['EXP_0024999'], collect($resp->json('data'))->pluck('reference_no')->all());

        // 7. No digit bleed on non-reference phrase ("Gate 88")
        $resp = $this->withHeaders($headers)->getJson('/api/expenses?no_items=1&search=' . urlencode('Gate 88'));
        $resp->assertOk();
        $this->assertSame(['EXP_00125000'], collect($resp->json('data'))->pluck('reference_no')->all());

        // 8. Trimmed case-insensitive Warehouse, Category, Payment Method (incl. split leg), and wildcard-safe Created By
        $filterResp = $this->withHeaders($headers)->getJson(
            '/api/expenses?no_items=1&warehouse=' . urlencode('  mandalay north branch ') .
            '&category_name=' . urlencode('STORE REPAIRS') .
            '&payment_method=kbzpay'
        );
        $filterResp->assertOk();
        $this->assertSame(['EXP_0024999'], collect($filterResp->json('data'))->pluck('reference_no')->all());

        $adminCreator = $this->withHeaders($headers)->getJson('/api/expenses?no_items=1&created_by=admin');
        $adminCreator->assertOk();
        $this->assertSame(['EXP_0025000'], collect($adminCreator->json('data'))->pluck('reference_no')->all());

        $wildcardCreator = $this->withHeaders($headers)->getJson('/api/expenses?no_items=1&created_by=Kyaw_Win');
        $wildcardCreator->assertOk();
        $this->assertSame(['EXP_00125000'], collect($wildcardCreator->json('data'))->pluck('reference_no')->all());

        // 9. Senior Accounting Summary Reconciliation (truthful paid/due, never hardcoded due=0!)
        $allResp = $this->withHeaders($headers)->getJson('/api/expenses?no_items=1');
        $allResp->assertOk();
        $this->assertEquals(225000.0, (float) $allResp->json('summary.total_amount'));
        $this->assertEquals(138000.0, (float) $allResp->json('summary.total_paid'));
        $this->assertEquals(87000.0, (float) $allResp->json('summary.total_due'));

        $unpaidResp = $this->withHeaders($headers)->getJson('/api/expenses?no_items=1&payment_status=Unpaid');
        $unpaidResp->assertOk();
        $this->assertEquals(54500.0, (float) $unpaidResp->json('summary.total_amount'));
        $this->assertEquals(0.0, (float) $unpaidResp->json('summary.total_paid'));
        $this->assertEquals(54500.0, (float) $unpaidResp->json('summary.total_due'));

        $partialResp = $this->withHeaders($headers)->getJson('/api/expenses?no_items=1&payment_status=Partial');
        $partialResp->assertOk();
        $this->assertEquals(52500.0, (float) $partialResp->json('summary.total_amount'));
        $this->assertEquals(20000.0, (float) $partialResp->json('summary.total_paid'));
        $this->assertEquals(32500.0, (float) $partialResp->json('summary.total_due'));
    }

    public function test_expense_rbac_zero_outlet_isolation_and_single_outlet_scoping(): void
    {
        $taunggyi = Outlet::create(['name' => 'Taunggyi Hills Outlet', 'is_active' => true]);
        $mandalay = Outlet::create(['name' => 'Mandalay North Branch', 'is_active' => true]);
        $yangon = Outlet::create(['name' => 'Yangon Central Branch', 'is_active' => true]);
        $this->seedExpenses($taunggyi, $mandalay, $yangon);

        // User with ZERO outlets MUST see 0 expenses in BOTH list & export
        $zeroUser = $this->makeUser(['expenses.view', 'expenses.export'], 'Branch Clerk');
        $zeroHeaders = ['Authorization' => 'Bearer ' . $zeroUser->api_token];

        $listResp = $this->withHeaders($zeroHeaders)->getJson('/api/expenses?no_items=1');
        $listResp->assertOk();
        $this->assertSame(0, $listResp->json('pagination.total'));
        $this->assertSame([], $listResp->json('data'));

        $exportResp = $this->withHeaders($zeroHeaders)->get('/api/expenses/export');
        $exportResp->assertOk();
        $csv = $exportResp->streamedContent();
        $this->assertStringContainsString('TOTAL,"0 Expenses"', $csv);
        $this->assertStringNotContainsString('EXP_0025000', $csv);

        // Single-outlet user (Mandalay only) sees ONLY Mandalay expense
        $mdyUser = $this->makeUser(['expenses.view', 'expenses.export'], 'Mandalay Manager');
        $mdyUser->outlets()->sync([$mandalay->id]);
        $mdyResp = $this->withHeaders(['Authorization' => 'Bearer ' . $mdyUser->api_token])
            ->getJson('/api/expenses?no_items=1');
        $mdyResp->assertOk();
        $this->assertSame(['EXP_0024999'], collect($mdyResp->json('data'))->pluck('reference_no')->all());
    }

    public function test_expense_export_honors_filters_escapes_formulas_and_reconciles_totals(): void
    {
        $admin = $this->makeUser(['expenses.view', 'expenses.export', 'outlets.view'], 'Super Admin');
        $taunggyi = Outlet::create(['name' => 'Taunggyi Hills Outlet', 'is_active' => true]);
        $mandalay = Outlet::create(['name' => 'Mandalay North Branch', 'is_active' => true]);
        $yangon = Outlet::create(['name' => 'Yangon Central Branch', 'is_active' => true]);
        $admin->outlets()->sync([$taunggyi->id, $mandalay->id, $yangon->id]);
        $this->seedExpenses($taunggyi, $mandalay, $yangon);

        $resp = $this->withHeaders(['Authorization' => 'Bearer ' . $admin->api_token])
            ->get('/api/expenses/export?payment_method=KBZPay&category_name=' . urlencode('Store Repairs'));
        $resp->assertOk();

        $rawCsv = $resp->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $rawCsv);

        $lines = array_values(array_filter(
            preg_split('/\r\n|\r|\n/', substr($rawCsv, 3)),
            static fn($line) => $line !== ''
        ));
        $rows = array_map('str_getcsv', $lines);

        $this->assertContains(['Category Filter', 'Store Repairs'], $rows);
        $this->assertContains(['Payment Method Filter', 'KBZPay'], $rows);

        $headerIdx = null;
        foreach ($rows as $idx => $r) {
            if (($r[0] ?? null) === 'SN' && ($r[1] ?? null) === 'Reference No') {
                $headerIdx = $idx;
                break;
            }
        }
        $this->assertNotNull($headerIdx);
        $row1 = $rows[$headerIdx + 1];
        $totalRow = $rows[$headerIdx + 2];

        $this->assertSame('EXP_0024999', $row1[1]);
        $this->assertStringStartsWith("'=HYPERLINK(", $row1[11]);
        $this->assertSame('TOTAL', $totalRow[0]);
        $this->assertSame('1 Expenses', $totalRow[1]);
        $this->assertSame('52500.00', $totalRow[5]);
    }

    public function test_expense_category_dropdown_compact_pagination_50_per_page_tokenized_search_and_exclude_system(): void
    {
        $admin = $this->makeUser(['expense_categories.view', 'expenses.create'], 'Super Admin');
        $headers = ['Authorization' => 'Bearer ' . $admin->api_token];

        ExpenseCategory::create([
            'name' => 'Transfer Shipping',
            'code' => 'SYS-TRF',
            'status' => 'Active',
        ]);
        ExpenseCategory::create([
            'name' => 'Archived Legacy Category',
            'code' => 'EXCAT-OLD',
            'status' => 'Inactive',
        ]);
        for ($i = 1; $i <= 55; $i++) {
            $num = str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            ExpenseCategory::create([
                'name' => $i === 55 ? 'Zeta Warehouse Security' : "Category Item {$num}",
                'code' => "EXCAT-{$num}",
                'description' => $i === 55 ? 'Night guard patrolling' : "Operating expense {$num}",
                'status' => 'Active',
            ]);
        }

        // Page 1: compact=1 + per_page=50 + status=Active + exclude_system=1
        $p1 = $this->withHeaders($headers)->getJson(
            '/api/expense-categories?compact=1&page=1&per_page=50&status=Active&sort_by=name&sort_order=asc&exclude_system=1'
        );
        $p1->assertOk();
        $this->assertCount(50, $p1->json('data'));
        $this->assertSame(55, $p1->json('total'));
        $this->assertTrue($p1->json('pagination.has_more'));
        $this->assertSame(50, $p1->json('pagination.per_page'));
        $p1Names = collect($p1->json('data'))->pluck('name')->all();
        $this->assertNotContains('Transfer Shipping', $p1Names);
        $this->assertNotContains('Archived Legacy Category', $p1Names);

        // Page 2: remaining 5 active categories
        $p2 = $this->withHeaders($headers)->getJson(
            '/api/expense-categories?compact=1&page=2&per_page=50&status=Active&sort_by=name&sort_order=asc&exclude_system=1'
        );
        $p2->assertOk();
        $this->assertCount(5, $p2->json('data'));
        $this->assertFalse($p2->json('pagination.has_more'));
        $this->assertContains('Zeta Warehouse Security', collect($p2->json('data'))->pluck('name')->all());

        // Tokenized search across name + code + description
        $search = $this->withHeaders($headers)->getJson(
            '/api/expense-categories?compact=1&page=1&per_page=50&status=Active&sort_by=name&sort_order=asc&exclude_system=1&search=' . urlencode('EXCAT-055 guard')
        );
        $search->assertOk();
        $this->assertSame(1, $search->json('total'));
        $this->assertSame('Zeta Warehouse Security', $search->json('data.0.name'));
    }
}
