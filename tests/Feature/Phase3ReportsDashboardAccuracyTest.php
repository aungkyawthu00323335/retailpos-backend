<?php

namespace Tests\Feature;

use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PurchaseAccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase3ReportsDashboardAccuracyTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $wh1;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wh1 = Outlet::create([
            'name' => 'Phase3 Main Outlet',
            'code' => 'P3-MAIN',
            'status' => 'Active',
        ]);

        $adminRole = Role::create([
            'name' => 'Super Admin',
            'slug' => 'super-admin',
            'status' => 'Active',
            'permissions' => ['*'],
        ]);

        $this->admin = User::create([
            'name' => 'Phase3 Admin',
            'email' => 'phase3.admin@test.local',
            'password' => bcrypt('password123'),
            'role_id' => $adminRole->id,
            'role' => 'Super Admin',
            'status' => 'Active',
            'api_token' => Str::random(60),
        ]);
    }

    public function test_dashboard_top_5_uses_base_qty_deducts_returns_omits_zero_sale_backfill_and_ranks_by_revenue(): void
    {
        $prodQtyKing = Product::create([
            'name' => 'Sachet Pack',
            'code' => 'P3-QTY-01',
            'cost_price' => 10.0,
            'retail_price' => 20.0,
            'stock_quantity' => 500,
        ]);
        $prodRevKing = Product::create([
            'name' => 'Luxury Machine',
            'code' => 'P3-REV-01',
            'cost_price' => 500.0,
            'retail_price' => 1000.0,
            'stock_quantity' => 50,
        ]);
        $prodReturned = Product::create([
            'name' => 'Fully Returned Item',
            'code' => 'P3-RET-01',
            'cost_price' => 40.0,
            'retail_price' => 100.0,
            'stock_quantity' => 100,
        ]);

        // 1. Zero-sale date must return EMPTY top_products & top_products_by_revenue (no fake 5 stock items!)
        $emptyRes = $this->withToken($this->admin->api_token)
            ->getJson('/api/reports/dashboard-summary?date_filter=custom&start_date=2026-01-01&end_date=2026-01-01&force_refresh=true')
            ->assertStatus(200);
        $this->assertSame([], $emptyRes->json('data.top_products'));
        $this->assertSame([], $emptyRes->json('data.top_products_by_revenue'));

        // 2. Create multi-unit sale on 2026-03-10 with order discount (10%)
        // Sachet Pack: 2 Boxes x conv_rate 12 = 24 base units, subtotal 480 (after 10% order discount = 432)
        // Luxury Machine: 2 base units, subtotal 2000 (after 10% order discount = 1800)
        // Fully Returned Item: 3 base units, subtotal 300 -> fully returned on same day
        $sale = Sale::create([
            'reference_no' => 'SL-P3-TOP5-1',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-03-10 10:00:00',
            'status' => 'Completed',
            'subtotal' => 2780.0,
            'discount' => 278.0,
            'grand_total' => 2502.0,
            'paid_amount' => 2502.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);

        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $prodQtyKing->id,
            'product_name' => $prodQtyKing->name,
            'product_code' => $prodQtyKing->code,
            'unit_name' => 'Box',
            'conversion_rate' => 12.0,
            'quantity' => 2.0,
            'base_quantity' => 24.0,
            'unit_price' => 240.0,
            'subtotal' => 480.0,
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $prodRevKing->id,
            'product_name' => $prodRevKing->name,
            'product_code' => $prodRevKing->code,
            'unit_name' => 'Piece',
            'conversion_rate' => 1.0,
            'quantity' => 2.0,
            'base_quantity' => 2.0,
            'unit_price' => 1000.0,
            'subtotal' => 2000.0,
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $prodReturned->id,
            'product_name' => $prodReturned->name,
            'product_code' => $prodReturned->code,
            'unit_name' => 'Piece',
            'conversion_rate' => 1.0,
            'quantity' => 3.0,
            'base_quantity' => 3.0,
            'unit_price' => 100.0,
            'subtotal' => 300.0,
        ]);

        // Full return of prodReturned (3 pcs) + partial return of 4 pcs of prodQtyKing
        SaleReturn::create([
            'reference_no' => 'SR-P3-TOP5-1',
            'sale_reference_no' => $sale->reference_no,
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-03-10 12:00:00',
            'status' => 'Completed',
            'subtotal' => 380.0,
            'discount' => 38.0,
            'grand_total' => 342.0,
            'paid_amount' => 342.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'items_payload' => json_encode([
                [
                    'product_id' => $prodReturned->id,
                    'product_name' => $prodReturned->name,
                    'product_code' => $prodReturned->code,
                    'quantity' => 3,
                    'conversion_rate' => 1,
                    'base_quantity' => 3,
                    'unit_price' => 100.0,
                    'subtotal' => 300.0,
                ],
                [
                    'product_id' => $prodQtyKing->id,
                    'product_name' => $prodQtyKing->name,
                    'product_code' => $prodQtyKing->code,
                    'quantity' => 4,
                    'conversion_rate' => 1,
                    'base_quantity' => 4,
                    'unit_price' => 20.0,
                    'subtotal' => 80.0,
                ],
            ]),
        ]);

        $res = $this->withToken($this->admin->api_token)
            ->getJson('/api/reports/dashboard-summary?date_filter=custom&start_date=2026-03-10&end_date=2026-03-10&force_refresh=true')
            ->assertStatus(200);

        $byQty = $res->json('data.top_products');
        $byRev = $res->json('data.top_products_by_revenue');

        // Fully returned item excluded -> exactly 2 active net products
        $this->assertCount(2, $byQty);
        $this->assertCount(2, $byRev);

        // Qty ranking: Sachet Pack first with 24 - 4 = 20 base units, net revenue = 432 - 72 = 360
        $this->assertEquals($prodQtyKing->id, (int)$byQty[0]['id']);
        $this->assertEqualsWithDelta(20.0, (float)$byQty[0]['total_quantity'], 0.01);
        $this->assertEqualsWithDelta(360.0, (float)$byQty[0]['total_revenue'], 0.01);

        // Revenue ranking: Luxury Machine first with 1800 net revenue, 2 base units
        $this->assertEquals($prodRevKing->id, (int)$byRev[0]['id']);
        $this->assertEqualsWithDelta(1800.0, (float)$byRev[0]['total_revenue'], 0.01);
        $this->assertEqualsWithDelta(2.0, (float)$byRev[0]['total_quantity'], 0.01);
    }

    public function test_cancelled_expenses_excluded_from_pnl_z_report_and_register_report(): void
    {
        $day = '2026-03-12';
        $reg = CashRegister::create([
            'reference_no' => 'REG-P3-EXP-1',
            'user_id' => $this->admin->id,
            'user_name' => $this->admin->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 1000.0,
            'status' => 'open',
            'opened_at' => $day . ' 08:00:00',
        ]);

        Expense::create([
            'reference_no' => 'EXP-P3-ACT',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'expense_category_name' => 'Utilities',
            'title' => 'Active Electricity',
            'amount' => 100.0,
            'paid_amount' => 100.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
            'cash_register_id' => $reg->id,
            'date' => $day . ' 09:00:00',
        ]);

        Expense::create([
            'reference_no' => 'EXP-P3-CAN1',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'expense_category_name' => 'Utilities',
            'title' => 'Cancelled Bill UK',
            'amount' => 500.0,
            'paid_amount' => 500.0,
            'due_amount' => 0.0,
            'payment_status' => 'Cancelled',
            'payment_method' => 'Cash',
            'cash_register_id' => $reg->id,
            'date' => $day . ' 10:00:00',
        ]);

        Expense::create([
            'reference_no' => 'EXP-P3-CAN2',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'expense_category_name' => 'Utilities',
            'title' => 'Canceled Bill US',
            'amount' => 300.0,
            'paid_amount' => 300.0,
            'due_amount' => 0.0,
            'payment_status' => 'Canceled',
            'payment_method' => 'Cash',
            'cash_register_id' => $reg->id,
            'date' => $day . ' 11:00:00',
        ]);

        $pnl = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/profit-loss?warehouse={$this->wh1->id}&start_date={$day}&end_date={$day}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(100.0, (float)$pnl->json('data.expenses'), 0.01);

        $zRep = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/z-report?warehouse={$this->wh1->id}&date={$day}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(100.0, (float)$zRep->json('data.0.total_expenses'), 0.01);
        $this->assertEqualsWithDelta(100.0, (float)$zRep->json('data.0.cash_payouts'), 0.01);
        $this->assertEqualsWithDelta(900.0, (float)$zRep->json('data.0.expected_cash'), 0.01);

        $regRep = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/register?warehouse={$this->wh1->id}&start_date={$day}&end_date={$day}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(100.0, (float)$regRep->json('data.0.cash_expenses'), 0.01);
        $this->assertEqualsWithDelta(900.0, (float)$regRep->json('data.0.expected_cash'), 0.01);
    }

    public function test_extract_document_cash_by_register_excludes_cashless_non_cash_and_includes_cod(): void
    {
        $accounting = app(PurchaseAccountingService::class);
        $doc = (object)[
            'status' => 'Received',
            'cash_register_id' => 10,
            'payment_type' => 'Split Payment',
            'paid_amount' => 450.0,
            'payments_payload' => json_encode([
                ['payment_type' => 'Cashless', 'amount' => 200.0, 'cash_register_id' => 10],
                ['payment_type' => 'Non-Cash', 'amount' => 150.0, 'cash_register_id' => 10],
                ['payment_type' => 'COD', 'amount' => 100.0, 'cash_register_id' => 10],
            ]),
        ];

        $byReg = $accounting->extractDocumentCashByRegister($doc, ['Received', 'Completed']);
        $this->assertEqualsWithDelta(100.0, (float)($byReg[10] ?? 0.0), 0.01);
    }

    public function test_register_report_isolates_unlinked_expenses_and_returns_by_user_id_across_concurrent_cashiers(): void
    {
        $day = '2026-03-14';
        $cashierRole = Role::create([
            'name' => 'Cashier P3',
            'slug' => 'cashier-p3',
            'status' => 'Active',
            'permissions' => ['*'],
        ]);
        $cashierA = User::create([
            'name' => 'Cashier Alpha',
            'email' => 'alpha@test.local',
            'password' => bcrypt('password123'),
            'role_id' => $cashierRole->id,
            'role' => 'Cashier P3',
            'status' => 'Active',
        ]);
        $cashierB = User::create([
            'name' => 'Cashier Beta',
            'email' => 'beta@test.local',
            'password' => bcrypt('password123'),
            'role_id' => $cashierRole->id,
            'role' => 'Cashier P3',
            'status' => 'Active',
        ]);

        CashRegister::create([
            'reference_no' => 'REG-P3-A',
            'user_id' => $cashierA->id,
            'user_name' => $cashierA->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 500.0,
            'status' => 'open',
            'opened_at' => $day . ' 08:00:00',
        ]);
        CashRegister::create([
            'reference_no' => 'REG-P3-B',
            'user_id' => $cashierB->id,
            'user_name' => $cashierB->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 500.0,
            'status' => 'open',
            'opened_at' => $day . ' 08:00:00',
        ]);

        // Unlinked expense created by Cashier Beta must NOT leak into Cashier Alpha's register
        DB::table('expenses')->insert([
            'reference_no' => 'EXP-UNL-B',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'expense_category_name' => 'Supplies',
            'title' => 'Beta Supplies',
            'amount' => 75.0,
            'paid_amount' => 75.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
            'user_id' => $cashierB->id,
            'date' => $day . ' 10:00:00',
            'created_at' => $day . ' 10:00:00',
            'updated_at' => $day . ' 10:00:00',
        ]);

        // Unlinked sale return created by Cashier Beta must NOT leak into Cashier Alpha's register
        DB::table('sale_returns')->insert([
            'reference_no' => 'SR-UNL-B',
            'sale_reference_no' => 'SL-ORIG',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => $day . ' 10:30:00',
            'status' => 'Completed',
            'grand_total' => 40.0,
            'paid_amount' => 40.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'refund_tender' => 'Cash',
            'user_id' => $cashierB->id,
            'created_at' => $day . ' 10:30:00',
            'updated_at' => $day . ' 10:30:00',
        ]);

        $res = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/register?warehouse={$this->wh1->id}&start_date={$day}&end_date={$day}")
            ->assertStatus(200);

        $rows = collect($res->json('data'))->keyBy('cashier_name');
        $this->assertEqualsWithDelta(0.0, (float)$rows['Cashier Alpha']['cash_expenses'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float)$rows['Cashier Alpha']['cash_refunds'], 0.01);
        $this->assertEqualsWithDelta(500.0, (float)$rows['Cashier Alpha']['expected_cash'], 0.01);

        $this->assertEqualsWithDelta(75.0, (float)$rows['Cashier Beta']['cash_expenses'], 0.01);
        $this->assertEqualsWithDelta(40.0, (float)$rows['Cashier Beta']['cash_refunds'], 0.01);
        $this->assertEqualsWithDelta(385.0, (float)$rows['Cashier Beta']['expected_cash'], 0.01);
    }

    public function test_z_report_closed_shift_no_register_day_cogs_null_payment_date_and_prior_day_settlements(): void
    {
        $prod = Product::create([
            'name' => 'Boxed Drink',
            'code' => 'P3-ZR-01',
            'cost_price' => 10.0,
            'retail_price' => 25.0,
            'stock_quantity' => 100,
        ]);

        // Day 1 (2026-03-15): Pure back-office day (NO register shift) with 10,000 back-office cash expense
        // Must NOT report -10,000 negative POS closing drawer cash!
        Expense::create([
            'reference_no' => 'EXP-BO-DAY1',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'expense_category_name' => 'Rent',
            'title' => 'Warehouse Rent',
            'amount' => 10000.0,
            'paid_amount' => 10000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
            'date' => '2026-03-15 09:00:00',
        ]);

        $zDay1 = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/z-report?warehouse={$this->wh1->id}&date=2026-03-15")
            ->assertStatus(200)
            ->json('data.0');
        $this->assertFalse((bool)$zDay1['has_register_session']);
        $this->assertEqualsWithDelta(0.0, (float)$zDay1['expected_cash'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float)$zDay1['closing_cash'], 0.01);
        $this->assertEqualsWithDelta(-10000.0, (float)$zDay1['back_office_cash_net'], 0.01);
        $this->assertEqualsWithDelta(10000.0, (float)$zDay1['total_expenses'], 0.01);

        // Day 2 (2026-03-16): Closed shift (Opening 500 + Linked Cash Sale 300 = 800) + Unlinked back-office expense 2000
        // Also SaleItem has total_cogs=0, quantity=2 Boxes, conversion_rate=12 -> COGS fallback must be 2*12*10 = 240!
        // Also SalePayment has payment_date=NULL -> must still be included!
        $regClosed = CashRegister::create([
            'reference_no' => 'REG-P3-CL-1',
            'user_id' => $this->admin->id,
            'user_name' => $this->admin->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 500.0,
            'expected_cash' => 800.0,
            'closing_cash' => 800.0,
            'cash_difference' => 0.0,
            'status' => 'closed',
            'opened_at' => '2026-03-16 08:00:00',
            'closed_at' => '2026-03-16 20:00:00',
        ]);

        $sale = Sale::create([
            'reference_no' => 'SL-P3-ZR-1',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $regClosed->id,
            'date' => '2026-03-16 10:00:00',
            'status' => 'Completed',
            'subtotal' => 300.0,
            'grand_total' => 300.0,
            'paid_amount' => 300.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $prod->id,
            'product_name' => $prod->name,
            'product_code' => $prod->code,
            'unit_name' => 'Box',
            'conversion_rate' => 12.0,
            'quantity' => 2.0,
            'base_quantity' => 0.0, // force conversion_rate fallback
            'unit_price' => 150.0,
            'subtotal' => 300.0,
            'total_cogs' => 0.0,
        ]);
        DB::table('sale_payments')->insert([
            'sale_id' => $sale->id,
            'cash_register_id' => $regClosed->id,
            'reference_no' => 'PAY-NULL-DT',
            'payment_date' => '',
            'payment_type' => 'Cash',
            'amount' => 300.0,
            'received_amount' => 300.0,
            'change_amount' => 0.0,
            'created_at' => '2026-03-16 10:00:00',
            'updated_at' => '2026-03-16 10:00:00',
        ]);

        // Unlinked back-office expense on Day 2 (NOT paid from closed register drawer)
        Expense::create([
            'reference_no' => 'EXP-BO-DAY2',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'expense_category_name' => 'Admin',
            'title' => 'HQ Legal Fee',
            'amount' => 2000.0,
            'paid_amount' => 2000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
            'date' => '2026-03-16 14:00:00',
        ]);

        $zDay2 = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/z-report?warehouse={$this->wh1->id}&date=2026-03-16")
            ->assertStatus(200)
            ->json('data.0');

        // COGS fallback must multiply quantity(2) * conversion_rate(12) * cost_price(10) = 240
        $this->assertEqualsWithDelta(240.0, (float)$zDay2['cogs'], 0.01);
        // Drawer equation balances 100%: Opening(500) + CashSales(300) - CashPayouts(0) = Expected(800) == Closing(800)
        $this->assertTrue((bool)$zDay2['has_register_session']);
        $this->assertEqualsWithDelta(300.0, (float)$zDay2['cash_sales'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float)$zDay2['cash_payouts'], 0.01);
        $this->assertEqualsWithDelta(2000.0, (float)$zDay2['unlinked_cash_payouts'], 0.01);
        $this->assertEqualsWithDelta(2000.0, (float)$zDay2['total_expenses'], 0.01);
        $this->assertEqualsWithDelta(800.0, (float)$zDay2['expected_cash'], 0.01);
        $this->assertEqualsWithDelta(800.0, (float)$zDay2['closing_cash'], 0.01);

        // Day 3 (2026-03-17): Prior-day SaleReturn (date 2026-03-15) & Prior-day Purchase (date 2026-03-15) paid in Cash on 2026-03-17
        SaleReturn::create([
            'reference_no' => 'SR-PRIOR-P3',
            'sale_reference_no' => $sale->reference_no,
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-03-15 16:00:00',
            'status' => 'Completed',
            'grand_total' => 80.0,
            'paid_amount' => 80.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'refund_tender' => 'Cash',
            'payments_payload' => json_encode([
                ['payment_type' => 'Cash', 'amount' => 80.0, 'payment_date' => '2026-03-17 11:00:00'],
            ]),
        ]);

        $sup = Supplier::create(['name' => 'Prior PO Supplier', 'phone' => '091234567', 'status' => 'Active']);
        Purchase::create([
            'reference_no' => 'PO-PRIOR-P3',
            'supplier_id' => $sup->id,
            'supplier_name' => $sup->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-03-15 15:00:00',
            'status' => 'Received',
            'subtotal' => 250.0,
            'grand_total' => 250.0,
            'paid_amount' => 250.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'payments_payload' => json_encode([
                ['payment_type' => 'Cash', 'amount' => 250.0, 'payment_date' => '2026-03-17 12:00:00'],
            ]),
        ]);

        $zDay3 = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/z-report?warehouse={$this->wh1->id}&date=2026-03-17")
            ->assertStatus(200)
            ->json('data.0');
        $this->assertNotNull($zDay3);
        $this->assertEqualsWithDelta(80.0, (float)$zDay3['cash_refunds'], 0.01);
        $this->assertEqualsWithDelta(250.0, (float)$zDay3['cash_purchases_paid'], 0.01);
    }

    public function test_cashier_audit_includes_overnight_open_shift_merges_role_suffix_and_attributes_return_legs(): void
    {
        // Overnight open shift opened on 2026-03-19 22:00:00, still open on 2026-03-20
        $reg = CashRegister::create([
            'reference_no' => 'REG-OVERNIGHT-1',
            'user_id' => $this->admin->id,
            'user_name' => 'Mg Mg',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 1000.0,
            'status' => 'open',
            'opened_at' => '2026-03-19 22:00:00',
        ]);

        // Sale created with "(Cashier)" suffix in user_name/created_by -> must merge into "Mg Mg" (NOT split into 2 rows!)
        $sale = Sale::create([
            'reference_no' => 'SL-CA-ROLE-1',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $reg->id,
            'user_name' => 'Mg Mg (Cashier)',
            'created_by' => 'Mg Mg (Cashier)',
            'user_role' => 'Cashier',
            'date' => '2026-03-20 09:00:00',
            'status' => 'Completed',
            'subtotal' => 400.0,
            'grand_total' => 400.0,
            'paid_amount' => 400.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SalePayment::create([
            'sale_id' => $sale->id,
            'cash_register_id' => $reg->id,
            'reference_no' => 'PAY-CA-1',
            'payment_date' => '2026-03-20 09:00:00',
            'payment_type' => 'Cash',
            'amount' => 400.0,
            'received_amount' => 400.0,
            'change_amount' => 0.0,
            'user_name' => 'Mg Mg (Cashier)',
        ]);

        // Prior-day return (2026-03-18) with cash refund leg disbursed by "Su Su" on 2026-03-20
        SaleReturn::create([
            'reference_no' => 'SR-CA-LEG-1',
            'sale_reference_no' => $sale->reference_no,
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'user_name' => 'Mg Mg',
            'created_by' => 'Mg Mg',
            'date' => '2026-03-18 11:00:00',
            'status' => 'Completed',
            'grand_total' => 150.0,
            'paid_amount' => 150.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'refund_tender' => 'Cash',
            'payments_payload' => json_encode([
                [
                    'payment_type' => 'Cash',
                    'amount' => 150.0,
                    'payment_date' => '2026-03-20 14:00:00',
                    'user_name' => 'Su Su (Cashier)',
                ],
            ]),
        ]);

        $res = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/cashier-audit?warehouse={$this->wh1->id}&start_date=2026-03-20&end_date=2026-03-20")
            ->assertStatus(200);

        $rows = collect($res->json('data'))->keyBy('cashier_name');
        // Mg Mg must be ONE merged row (no duplicate "Mg Mg (Cashier)")
        $this->assertTrue($rows->has('Mg Mg'));
        $this->assertFalse($rows->has('Mg Mg (Cashier)'));
        // Overnight open shift included: Opening(1000) + CashSale(400) = Expected(1400)
        $this->assertEquals(1, (int)$rows['Mg Mg']['total_bills']);
        $this->assertEqualsWithDelta(1400.0, (float)$rows['Mg Mg']['expected_cash'], 0.01);
        $this->assertStringContainsString('(Open)', (string)$rows['Mg Mg']['register_name']);

        // Return leg on 2026-03-20 attributed to leg cashier Su Su (NOT Mg Mg!)
        $this->assertTrue($rows->has('Su Su'));
        $this->assertEqualsWithDelta(-150.0, (float)$rows['Su Su']['cash_collected'], 0.01);
    }

    public function test_ap_aging_includes_unlinked_legacy_paid_gap_when_payments_payload_is_partial(): void
    {
        $sup = Supplier::create(['name' => 'Legacy Gap Supplier', 'phone' => '099887766', 'status' => 'Active']);
        Purchase::create([
            'reference_no' => 'PO-AP-GAP-1',
            'supplier_id' => $sup->id,
            'supplier_name' => $sup->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-03-01 10:00:00',
            'status' => 'Received',
            'subtotal' => 1500.0,
            'grand_total' => 1500.0,
            'paid_amount' => 1000.0, // 400 unlinked legacy + 600 in payload
            'due_amount' => 500.0,
            'payment_status' => 'Partial',
            'payment_type' => 'Cash',
            'payments_payload' => json_encode([
                ['payment_type' => 'Cash', 'amount' => 600.0, 'payment_date' => '2026-03-05 10:00:00'],
            ]),
        ]);

        $res = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/ap-aging?warehouse={$this->wh1->id}&as_of_date=2026-03-10")
            ->assertStatus(200);

        // Must recognize 400 legacy + 600 payload = 1000 paid -> due = 500 (NOT 900!)
        $this->assertEqualsWithDelta(500.0, (float)$res->json('summary.total_payable'), 0.01);
        $this->assertEqualsWithDelta(1000.0, (float)$res->json('data.0.invoices.0.paid_amount'), 0.01);
    }

    public function test_cash_flow_activity_filter_excludes_financing_float_in_and_safe_drop_from_operating_filters(): void
    {
        $day = '2026-03-22';
        $reg = CashRegister::create([
            'reference_no' => 'REG-CF-ACT-1',
            'user_id' => $this->admin->id,
            'user_name' => $this->admin->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 100.0,
            'status' => 'open',
            'opened_at' => $day . ' 08:00:00',
        ]);

        // Operating Inflow: Cash Sale 500
        $sale = Sale::create([
            'reference_no' => 'SL-CF-ACT-1',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $reg->id,
            'date' => $day . ' 09:00:00',
            'status' => 'Completed',
            'subtotal' => 500.0,
            'grand_total' => 500.0,
            'paid_amount' => 500.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SalePayment::create([
            'sale_id' => $sale->id,
            'cash_register_id' => $reg->id,
            'reference_no' => 'PAY-CF-ACT-1',
            'payment_date' => $day . ' 09:00:00',
            'payment_type' => 'Cash',
            'amount' => 500.0,
            'received_amount' => 500.0,
            'change_amount' => 0.0,
        ]);

        // Operating Outflow: Cash Expense 120
        Expense::create([
            'reference_no' => 'EXP-CF-ACT-1',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'expense_category_name' => 'Supplies',
            'title' => 'Cleaning',
            'amount' => 120.0,
            'paid_amount' => 120.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
            'cash_register_id' => $reg->id,
            'date' => $day . ' 10:00:00',
        ]);

        // Financing: Float In 300 & Safe Drop 200
        DB::table('cash_register_transactions')->insert([
            [
                'cash_register_id' => $reg->id,
                'type' => 'float_in',
                'amount' => 300.0,
                'reason' => 'Owner capital float',
                'authorized_by' => $this->admin->name,
                'created_at' => $day . ' 11:00:00',
                'updated_at' => $day . ' 11:00:00',
            ],
            [
                'cash_register_id' => $reg->id,
                'type' => 'safe_drop',
                'amount' => 200.0,
                'reason' => 'Safe deposit drop',
                'authorized_by' => $this->admin->name,
                'created_at' => $day . ' 12:00:00',
                'updated_at' => $day . ' 12:00:00',
            ],
        ]);

        // All-activity Cash Flow must ALSO exclude legacy float_in (300) and safe_drop (200) -> pure treasury inflows (500) & outflows (120)
        $allCf = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/cash-flow?warehouse={$this->wh1->id}&start_date={$day}&end_date={$day}&activity=All")
            ->assertStatus(200);
        $this->assertEquals(2, (int)$allCf->json('pagination.total'));
        $this->assertEqualsWithDelta(500.0, (float)$allCf->json('summary.total_inflow'), 0.01);
        $this->assertEqualsWithDelta(120.0, (float)$allCf->json('summary.total_outflow'), 0.01);
        $this->assertEqualsWithDelta(380.0, (float)$allCf->json('summary.net_cash_flow'), 0.01);

        // Operating Inflow must return ONLY Sale (500), excluding Float In (300)
        $opIn = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/cash-flow?warehouse={$this->wh1->id}&start_date={$day}&end_date={$day}&activity=Operating+Inflow")
            ->assertStatus(200);
        $this->assertEquals(1, (int)$opIn->json('pagination.total'));
        $this->assertEqualsWithDelta(500.0, (float)$opIn->json('summary.total_inflow'), 0.01);

        // Operating Outflow must return ONLY Expense (120), excluding Safe Drop (200)
        $opOut = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/cash-flow?warehouse={$this->wh1->id}&start_date={$day}&end_date={$day}&activity=Operating+Outflow")
            ->assertStatus(200);
        $this->assertEquals(1, (int)$opOut->json('pagination.total'));
        $this->assertEqualsWithDelta(120.0, (float)$opOut->json('summary.total_outflow'), 0.01);
    }

    public function test_returns_by_product_uses_base_quantity_and_commercial_tax_pagination_isolates_known_total(): void
    {
        $sup = Supplier::create(['name' => 'Box Vendor', 'phone' => '094445556', 'status' => 'Active']);
        $cust = Customer::create(['name' => 'Box Buyer', 'phone' => '097778889', 'status' => 'Active']);

        SaleReturn::create([
            'reference_no' => 'SR-UOM-P3-1',
            'sale_reference_no' => 'SL-UOM-1',
            'customer_id' => $cust->id,
            'customer_name' => $cust->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-03-24 10:00:00',
            'status' => 'Completed',
            'grand_total' => 1400.0,
            'paid_amount' => 1400.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'items_payload' => json_encode([
                ['product_code' => 'SKU-UOM', 'product_name' => 'Water Bottle', 'quantity' => 1, 'conversion_rate' => 12, 'base_quantity' => 12, 'unit_price' => 1200, 'subtotal' => 1200],
                ['product_code' => 'SKU-UOM', 'product_name' => 'Water Bottle', 'quantity' => 2, 'conversion_rate' => 1, 'base_quantity' => 2, 'unit_price' => 100, 'subtotal' => 200],
            ]),
        ]);

        PurchaseReturn::create([
            'reference_no' => 'PR-UOM-P3-1',
            'purchase_reference_no' => 'PO-UOM-1',
            'supplier_id' => $sup->id,
            'supplier_name' => $sup->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-03-24 11:00:00',
            'status' => 'Completed',
            'grand_total' => 700.0,
            'paid_amount' => 700.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'items_payload' => json_encode([
                ['product_code' => 'SKU-UOM', 'product_name' => 'Water Bottle', 'quantity' => 1, 'conversion_rate' => 12, 'unit_cost' => 600, 'subtotal' => 600],
                ['product_code' => 'SKU-UOM', 'product_name' => 'Water Bottle', 'quantity' => 2, 'conversion_rate' => 1, 'unit_cost' => 50, 'subtotal' => 100],
            ]),
        ]);

        $srRep = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/sale-returns?warehouse={$this->wh1->id}&start_date=2026-03-24&end_date=2026-03-24")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(14.0, (float)$srRep->json('by_product.0.quantity'), 0.01);
        $this->assertEqualsWithDelta(14.0, (float)$srRep->json('by_product.0.base_quantity'), 0.01);

        $prRep = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/purchase-returns?warehouse={$this->wh1->id}&start_date=2026-03-24&end_date=2026-03-24")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(14.0, (float)$prRep->json('by_product.0.quantity'), 0.01);
        $this->assertEqualsWithDelta(14.0, (float)$prRep->json('by_product.0.base_quantity'), 0.01);

        // Commercial tax pagination: known_total on type=sales must NOT bleed into purchases_pagination.total
        $taxPage2 = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/commercial-tax?warehouse={$this->wh1->id}&start_date=2026-03-24&end_date=2026-03-24&type=sales&page=2&skip_summary=1&known_total=50")
            ->assertStatus(200);
        $this->assertEquals(50, (int)$taxPage2->json('sales_pagination.total'));
        $this->assertEquals(0, (int)$taxPage2->json('purchases_pagination.total'));
    }

    public function test_top_selling_mixed_costed_uncosted_cogs_and_cross_period_reconciliation_match_product_margins(): void
    {
        $prodA = Product::create([
            'name' => 'Mixed Cost Item',
            'code' => 'P3-MIX-01',
            'cost_price' => 50.0,
            'retail_price' => 100.0,
            'stock_quantity' => 50,
        ]);
        $prodReturnOnly = Product::create([
            'name' => 'Prior Month Return Only',
            'code' => 'P3-RO-01',
            'cost_price' => 30.0,
            'retail_price' => 80.0,
            'stock_quantity' => 20,
        ]);

        // Sale 1 (2026-03-25): 2 units WITH explicit total_cogs = 120 (60 each)
        $s1 = Sale::create([
            'reference_no' => 'SL-MIX-1',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-03-25 09:00:00',
            'status' => 'Completed',
            'subtotal' => 200.0,
            'grand_total' => 200.0,
            'paid_amount' => 200.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SaleItem::create([
            'sale_id' => $s1->id,
            'product_id' => $prodA->id,
            'product_name' => $prodA->name,
            'product_code' => $prodA->code,
            'quantity' => 2.0,
            'base_quantity' => 2.0,
            'unit_price' => 100.0,
            'subtotal' => 200.0,
            'total_cogs' => 120.0,
        ]);

        // Sale 2 (2026-03-25): 8 units WITHOUT total_cogs/base_unit_cost -> must fallback to 8 * 50 = 400 (total COGS = 520!)
        $s2 = Sale::create([
            'reference_no' => 'SL-MIX-2',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-03-25 10:00:00',
            'status' => 'Completed',
            'subtotal' => 800.0,
            'grand_total' => 800.0,
            'paid_amount' => 800.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SaleItem::create([
            'sale_id' => $s2->id,
            'product_id' => $prodA->id,
            'product_name' => $prodA->name,
            'product_code' => $prodA->code,
            'quantity' => 8.0,
            'base_quantity' => 8.0,
            'unit_price' => 100.0,
            'subtotal' => 800.0,
            'total_cogs' => 0.0,
            'base_unit_cost' => 0.0,
        ]);

        // Return-only product returned on 2026-03-25 (2 units @ 80 = 160)
        SaleReturn::create([
            'reference_no' => 'SR-CROSS-P3',
            'sale_reference_no' => 'SL-PRIOR',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-03-25 12:00:00',
            'status' => 'Completed',
            'subtotal' => 160.0,
            'grand_total' => 160.0,
            'paid_amount' => 160.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'items_payload' => json_encode([
                [
                    'product_id' => $prodReturnOnly->id,
                    'product_name' => $prodReturnOnly->name,
                    'product_code' => $prodReturnOnly->code,
                    'quantity' => 2,
                    'conversion_rate' => 1,
                    'base_quantity' => 2,
                    'unit_price' => 80.0,
                    'subtotal' => 160.0,
                ],
            ]),
        ]);

        $topRes = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/top-selling?warehouse_name={$this->wh1->id}&start_date=2026-03-25&end_date=2026-03-25")
            ->assertStatus(200);
        $marginsRes = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/product-margins?warehouse_name={$this->wh1->id}&start_date=2026-03-25&end_date=2026-03-25")
            ->assertStatus(200);

        // Mixed costed (120) + uncosted (400) = 520 COGS (NOT understated to 120!)
        $this->assertEqualsWithDelta(520.0, (float)$topRes->json('data.0.total_cost'), 0.01);
        $this->assertEqualsWithDelta(480.0, (float)$topRes->json('data.0.gross_profit'), 0.01);

        // Reconciled net revenue & quantity match Product Margins 0.00 Diff!
        $this->assertEqualsWithDelta(160.0, (float)$topRes->json('summary.cross_period_return_adjustment_revenue'), 0.01);
        $this->assertEqualsWithDelta(2.0, (float)$topRes->json('summary.cross_period_return_adjustment_qty'), 0.01);
        $this->assertEqualsWithDelta(
            (float)$marginsRes->json('summary.total_revenue'),
            (float)$topRes->json('summary.reconciled_net_revenue'),
            0.01
        );
        $this->assertEqualsWithDelta(
            (float)$marginsRes->json('summary.total_units_sold'),
            (float)$topRes->json('summary.reconciled_net_quantity'),
            0.01
        );
    }

    public function test_sales_and_purchases_net_formulas_ignore_out_of_period_backed_returned_credit_and_avoid_max_flaw(): void
    {
        // Jan Sale #1 (1000) returned in FEB (300 AR credit, backed by sale_returns row dated Feb 2)
        Sale::create([
            'reference_no' => 'SL-JAN-1',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-01-05 10:00:00',
            'status' => 'Completed',
            'subtotal' => 1000.0,
            'grand_total' => 1000.0,
            'paid_amount' => 700.0,
            'returned_credit_amount' => 300.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SaleReturn::create([
            'reference_no' => 'SR-FEB-BACKED',
            'sale_reference_no' => 'SL-JAN-1',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-02-02 10:00:00',
            'status' => 'Completed',
            'grand_total' => 300.0,
            'paid_amount' => 0.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Store Credit',
        ]);

        // Jan Sale #2 (500) with Jan 15 Cash Return (200)
        Sale::create([
            'reference_no' => 'SL-JAN-2',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-01-10 10:00:00',
            'status' => 'Completed',
            'subtotal' => 500.0,
            'grand_total' => 500.0,
            'paid_amount' => 500.0,
            'returned_credit_amount' => 0.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SaleReturn::create([
            'reference_no' => 'SR-JAN-CASH',
            'sale_reference_no' => 'SL-JAN-2',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-01-15 10:00:00',
            'status' => 'Completed',
            'grand_total' => 200.0,
            'paid_amount' => 200.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);

        // Jan Sales Report: Gross 1500, Jan Returns 200 -> Net Revenue MUST be 1300 (NOT 1500 - max(300, 200) = 1200!)
        $slJan = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/sales?warehouse={$this->wh1->id}&start_date=2026-01-01&end_date=2026-01-31")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(1500.0, (float)$slJan->json('data.total_revenue'), 0.01);
        $this->assertEqualsWithDelta(200.0, (float)$slJan->json('data.total_returns'), 0.01);
        $this->assertEqualsWithDelta(1300.0, (float)$slJan->json('data.net_revenue'), 0.01);

        // Same test for Purchases Report
        $sup = Supplier::create(['name' => 'Net Formula Vendor', 'phone' => '096667778', 'status' => 'Active']);
        Purchase::create([
            'reference_no' => 'PO-JAN-1',
            'supplier_id' => $sup->id,
            'supplier_name' => $sup->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-01-05 10:00:00',
            'status' => 'Received',
            'subtotal' => 2000.0,
            'grand_total' => 2000.0,
            'paid_amount' => 1500.0,
            'returned_credit_amount' => 500.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        PurchaseReturn::create([
            'reference_no' => 'PR-FEB-BACKED',
            'purchase_reference_no' => 'PO-JAN-1',
            'supplier_id' => $sup->id,
            'supplier_name' => $sup->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-02-04 10:00:00',
            'status' => 'Completed',
            'grand_total' => 500.0,
            'paid_amount' => 0.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Credit Note',
        ]);
        Purchase::create([
            'reference_no' => 'PO-JAN-2',
            'supplier_id' => $sup->id,
            'supplier_name' => $sup->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-01-12 10:00:00',
            'status' => 'Received',
            'subtotal' => 600.0,
            'grand_total' => 600.0,
            'paid_amount' => 600.0,
            'returned_credit_amount' => 0.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        PurchaseReturn::create([
            'reference_no' => 'PR-JAN-CASH',
            'purchase_reference_no' => 'PO-JAN-2',
            'supplier_id' => $sup->id,
            'supplier_name' => $sup->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-01-18 10:00:00',
            'status' => 'Completed',
            'grand_total' => 150.0,
            'paid_amount' => 150.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);

        // Jan Purchases Report: Gross 2600, Jan Returns 150 -> Net Cost MUST be 2450 (NOT 2600 - max(500, 150) = 2100!)
        $poJan = $this->withToken($this->admin->api_token)
            ->getJson("/api/reports/purchases?warehouse={$this->wh1->id}&start_date=2026-01-01&end_date=2026-01-31")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(2600.0, (float)$poJan->json('data.total_cost'), 0.01);
        $this->assertEqualsWithDelta(150.0, (float)$poJan->json('data.total_returns'), 0.01);
        $this->assertEqualsWithDelta(2450.0, (float)$poJan->json('data.net_cost'), 0.01);
    }
}
