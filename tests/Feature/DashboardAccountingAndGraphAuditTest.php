<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Expense;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\Supplier;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardAccountingAndGraphAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_reconciles_tax_exclusive_revenue_partial_cogs_and_date_only_rows_with_profit_loss(): void
    {
        $year = Carbon::today()->year;
        $today = Carbon::today()->toDateString();
        $janFirst = "{$year}-01-01";

        $outlet = Outlet::create([
            'name' => 'Downtown Flagship',
            'code' => 'DT-01',
        ]);

        $product = Product::create([
            'name' => 'Tea Mix 30s',
            'code' => 'PRD-TEA-01',
            'cost_price' => 3000.0,
            'retail_price' => 5000.0,
            'stock_quantity' => 100,
        ]);

        // 1. Today sale WITH 5% Commercial Tax (50,000 subtotal + 2,500 tax = 52,500 grand_total) and precomputed COGS 30,000
        // Stored as 10-char YYYY-MM-DD (no 00:00:00) to prove lower-bound matching works!
        Sale::create([
            'reference_no' => 'SL-TAX-01',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $today,
            'status' => 'Completed',
            'subtotal' => 50000.0,
            'tax_rate' => 5.0,
            'tax_amount' => 2500.0,
            'grand_total' => 52500.0,
            'paid_amount' => 52500.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'total_cogs' => 30000.0,
        ]);

        // 2. Today sale with MISSING precomputed total_cogs (0) -> must trigger partial fallback COGS (2 * 3,000 = 6,000)!
        $saleMissingCogs = Sale::create([
            'reference_no' => 'SL-MISS-COGS',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $today . ' 10:15:00',
            'status' => 'Completed',
            'subtotal' => 10000.0,
            'tax_amount' => 0.0,
            'shipping' => 1000.0,
            'grand_total' => 11000.0,
            'paid_amount' => 11000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'total_cogs' => 0.0,
        ]);

        SaleItem::create([
            'sale_id' => $saleMissingCogs->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_code' => $product->code,
            'quantity' => 2,
            'base_quantity' => 2,
            'unit_price' => 5000.0,
            'subtotal' => 10000.0,
            'total_cogs' => 0.0,
        ]);

        // 3. Today Expense stored as 10-char YYYY-MM-DD (must NOT be dropped by 00:00:00 comparison!)
        Expense::create([
            'reference_no' => 'EX-TODAY-01',
            'title' => 'Store Electricity',
            'expense_category_name' => 'Utilities',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $today,
            'amount' => 4000.0,
            'payment_status' => 'Paid',
        ]);

        // 4. Jan 1 Sale stored as 10-char YYYY-01-01 (must appear in monthly_trends[0]!)
        Sale::create([
            'reference_no' => 'SL-JAN1-01',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $janFirst,
            'status' => 'Completed',
            'subtotal' => 20000.0,
            'tax_amount' => 1000.0,
            'grand_total' => 21000.0,
            'paid_amount' => 21000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'total_cogs' => 12000.0,
        ]);

        // 5. Today Sale Return with tax (5,000 net + 250 tax = 5,250 grand_total, returned COGS 3,000)
        SaleReturn::create([
            'reference_no' => 'SR-TODAY-01',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $today,
            'status' => 'Completed',
            'tax_amount' => 250.0,
            'grand_total' => 5250.0,
            'return_cost_total' => 3000.0,
        ]);

        // Expected Today figures (Option A / BUG-008: product revenue ex-shipping; net shipping income added to Net Profit):
        // Gross Sales ex-tax/ex-shipping = 50,000 + 10,000 = 60,000
        // Sale Returns ex-tax = 5,000
        // Net Sales = 55,000
        // COGS = 30,000 + 6,000 (fallback!) - 3,000 (returned) = 33,000
        // Gross Profit = 22,000
        // Shipping Income = 1,000
        // Expenses = 4,000
        // Net Profit = 22,000 + 1,000 - 4,000 = 19,000
        $dashRes = $this->getJson("/api/reports/dashboard-summary?date_filter=today&year={$year}&compact=1");
        $dashRes->assertStatus(200)
            ->assertJsonPath('data.total_sales', 60000)
            ->assertJsonPath('data.total_sale_returns', 5000)
            ->assertJsonPath('data.net_sales', 55000)
            ->assertJsonPath('data.cogs', 33000)
            ->assertJsonPath('data.total_expenses', 4000)
            ->assertJsonPath('data.gross_profit', 22000)
            ->assertJsonPath('data.shipping_income', 1000)
            ->assertJsonPath('data.net_profit', 19000)
            ->assertJsonPath('data.today_sales', 55000)
            ->assertJsonPath('data.today_expenses', 4000)
            ->assertJsonPath('data.today_cogs', 33000)
            ->assertJsonPath('data.today_profit', 19000);

        // Must match Profit & Loss Report to the exact kyat!
        $pnlRes = $this->getJson('/api/reports/profit-loss?date_filter=today');
        $pnlRes->assertStatus(200);
        $this->assertEquals(
            (float)$pnlRes->json('data.net_sales'),
            (float)$dashRes->json('data.net_sales'),
            'Dashboard Net Sales must equal Profit & Loss Net Sales'
        );
        $this->assertEquals(
            (float)$pnlRes->json('data.net_profit'),
            (float)$dashRes->json('data.net_profit'),
            'Dashboard Net Profit must equal Profit & Loss Net Profit'
        );

        // Jan 1 date-only sale must appear in monthly_trends[0] (20,000 net sales, 8,000 net profit if today isn't Jan)
        $monthlySales = $dashRes->json('data.monthly_trends.sales');
        $monthlyProfit = $dashRes->json('data.monthly_trends.net_profit');
        $this->assertGreaterThanOrEqual(20000.0, (float)$monthlySales[0]);
        $this->assertEquals(
            round((float)$monthlySales[0] - 12000.0 - (Carbon::today()->month === 1 ? 37000.0 : 0.0), 2),
            round((float)$monthlyProfit[0], 2)
        );
    }

    public function test_mirrored_order_tax_is_never_double_subtracted_while_additive_line_tax_still_works(): void
    {
        $year = Carbon::today()->year;
        $today = Carbon::today()->toDateString();

        $outlet = Outlet::create(['name' => 'Tax Audit Branch', 'code' => 'TAX-01']);
        $supplier = Supplier::create(['name' => 'Tax Audit Supplier', 'phone' => '099999999']);
        $product = Product::create([
            'name' => 'Tax Audit Widget',
            'code' => 'PRD-TAX-AUD',
            'cost_price' => 4000.0,
            'retail_price' => 10000.0,
            'stock_quantity' => 50,
        ]);

        // Sale A: Legacy/seeded mirrored order-level 5% tax (si.subtotal = 10,000 EX-TAX, si.tax = 500 mirrored from sales.tax_amount)
        $saleMirrored = Sale::create([
            'reference_no' => 'SL-MIRROR-TAX',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $today,
            'status' => 'Completed',
            'subtotal' => 10000.0,
            'tax_rate' => 5.0,
            'tax_amount' => 500.0,
            'grand_total' => 10500.0,
            'paid_amount' => 10500.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'total_cogs' => 4000.0,
        ]);
        SaleItem::create([
            'sale_id' => $saleMirrored->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_code' => $product->code,
            'quantity' => 1,
            'base_quantity' => 1,
            'unit_price' => 10000.0,
            'discount' => 0.0,
            'tax' => 500.0,
            'subtotal' => 10000.0,
            'total_cogs' => 4000.0,
        ]);

        // Sale B: Genuine additive line-item tax (si.subtotal = 10,500 INCL. line tax 500, sales.tax_amount = 0)
        $saleAdditive = Sale::create([
            'reference_no' => 'SL-ADDITIVE-TAX',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $today,
            'status' => 'Completed',
            'subtotal' => 10500.0,
            'tax_rate' => 0.0,
            'tax_amount' => 0.0,
            'grand_total' => 10500.0,
            'paid_amount' => 10500.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'total_cogs' => 4000.0,
        ]);
        SaleItem::create([
            'sale_id' => $saleAdditive->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_code' => $product->code,
            'quantity' => 1,
            'base_quantity' => 1,
            'unit_price' => 10000.0,
            'discount' => 0.0,
            'tax' => 500.0,
            'subtotal' => 10500.0,
            'total_cogs' => 4000.0,
        ]);

        // Purchase A: Recoverable mirrored order tax (pi.subtotal = 20,000 EX-TAX, pi.tax = 1,000 mirrored from purchases.tax_amount)
        $purchMirrored = Purchase::create([
            'reference_no' => 'PO-MIRROR-TAX',
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $today,
            'status' => 'Received',
            'tax_rate' => 5.0,
            'tax_amount' => 1000.0,
            'is_tax_recoverable' => true,
            'grand_total' => 21000.0,
            'paid_amount' => 21000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        PurchaseItem::create([
            'purchase_id' => $purchMirrored->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_code' => $product->code,
            'quantity' => 1,
            'unit_cost' => 20000.0,
            'discount' => 0.0,
            'tax' => 1000.0,
            'subtotal' => 20000.0,
        ]);

        // Purchase B: Recoverable genuine additive line-item tax (pi.subtotal = 21,000 INCL. line tax 1,000, purchases.tax_amount = 0)
        $purchAdditive = Purchase::create([
            'reference_no' => 'PO-ADDITIVE-TAX',
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $today,
            'status' => 'Received',
            'tax_rate' => 0.0,
            'tax_amount' => 0.0,
            'is_tax_recoverable' => true,
            'grand_total' => 21000.0,
            'paid_amount' => 21000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        PurchaseItem::create([
            'purchase_id' => $purchAdditive->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_code' => $product->code,
            'quantity' => 1,
            'unit_cost' => 20000.0,
            'discount' => 0.0,
            'tax' => 1000.0,
            'subtotal' => 21000.0,
        ]);

        // 1. Dashboard Summary: exact ex-tax sales = 20,000, tax_collected = 1,000, net_purchases = 40,000, top product rev = 20,000
        $dash = $this->getJson("/api/reports/dashboard-summary?date_filter=today&year={$year}&compact=1")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(20000.0, (float)$dash->json('data.total_sales'), 0.01);
        $this->assertEqualsWithDelta(20000.0, (float)$dash->json('data.net_sales'), 0.01);
        $this->assertEqualsWithDelta(1000.0, (float)$dash->json('data.tax_collected'), 0.01);
        $this->assertEqualsWithDelta(40000.0, (float)$dash->json('data.total_purchases'), 0.01);
        $this->assertEqualsWithDelta(40000.0, (float)$dash->json('data.net_purchases'), 0.01);
        $this->assertEqualsWithDelta(20000.0, (float)$dash->json('data.top_products_by_revenue.0.total_revenue'), 0.01);

        // 2. Profit & Loss Report: exact match to 0.00 Ks
        $pnl = $this->getJson('/api/reports/profit-loss?date_filter=today')->assertStatus(200);
        $this->assertEqualsWithDelta(20000.0, (float)$pnl->json('data.summary.total_net_sales'), 0.01);
        $this->assertEqualsWithDelta(1000.0, (float)$pnl->json('data.summary.total_tax_collected'), 0.01);
        $this->assertEqualsWithDelta(40000.0, (float)$pnl->json('data.summary.total_net_purchases'), 0.01);

        // 3. Top Selling Report: exact match to 0.00 Ks
        $top = $this->getJson("/api/reports/top-selling?start_date={$today}&end_date={$today}")->assertStatus(200);
        $this->assertEqualsWithDelta(20000.0, (float)$top->json('data.0.total_sales_revenue'), 0.01);

        // 4. Commercial Tax Report: output tax = 1,000 (not 1,500), input tax = 2,000 (not 3,000)
        $tax = $this->getJson("/api/reports/commercial-tax?start_date={$today}&end_date={$today}")->assertStatus(200);
        $this->assertEqualsWithDelta(1000.0, (float)$tax->json('output_tax.gross_sales_tax'), 0.01);
        $this->assertEqualsWithDelta(2000.0, (float)$tax->json('input_tax.gross_purchases_tax'), 0.01);
    }

    public function test_monthly_purchases_graph_is_signed_and_reconciles_to_annual_net_purchases(): void
    {
        $year = Carbon::today()->year;
        $outlet = Outlet::create(['name' => 'Signed Trend Outlet', 'code' => 'SGN-01']);
        $supplier = Supplier::create(['name' => 'Signed Supplier', 'phone' => '098888888']);

        // Month 1: Purchase 10,000
        Purchase::create([
            'reference_no' => 'PO-JAN-1',
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => "{$year}-01-10",
            'status' => 'Received',
            'grand_total' => 10000.0,
            'paid_amount' => 10000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);

        // Month 2: Purchase 5,000 + Purchase Return 12,000 => net -7,000 in Feb, annual net = +3,000
        Purchase::create([
            'reference_no' => 'PO-FEB-1',
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => "{$year}-02-05",
            'status' => 'Received',
            'grand_total' => 5000.0,
            'paid_amount' => 5000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        PurchaseReturn::create([
            'reference_no' => 'PR-FEB-1',
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => "{$year}-02-15",
            'status' => 'Completed',
            'grand_total' => 12000.0,
            'paid_amount' => 12000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
        ]);

        $dash = $this->getJson("/api/reports/dashboard-summary?date_filter=custom&start_date={$year}-01-01&end_date={$year}-12-31&year={$year}&compact=1")
            ->assertStatus(200);

        $monthlyPurch = $dash->json('data.monthly_trends.purchases');
        $this->assertEqualsWithDelta(10000.0, (float)$monthlyPurch[0], 0.01);
        $this->assertEqualsWithDelta(-7000.0, (float)$monthlyPurch[1], 0.01);
        $this->assertEqualsWithDelta(
            (float)$dash->json('data.net_purchases'),
            round(array_sum($monthlyPurch), 2),
            0.01,
            'SUM(monthly_trends.purchases) must reconcile exactly to annual net_purchases'
        );
    }

    public function test_dashboard_ap_reconciles_allocations_and_numeric_warehouse_and_ar_merges_walkin_null_id(): void
    {
        $year = Carbon::today()->year;
        $today = Carbon::today()->toDateString();

        $outlet = Outlet::create(['name' => 'AP AR Audit Branch', 'code' => 'APAR-01']);
        $supplier = Supplier::create(['name' => 'Allocation Supplier', 'phone' => '097777777']);
        $walkIn = Customer::create([
            'customer_id' => 'CUST-001',
            'name' => 'Walk-in Customer',
            'phone' => '090000000',
            'status' => 'Active',
        ]);

        // Unpaid PO 10,000 + Purchase Return 4,000 allocated to that PO => net AP = 6,000
        $po = Purchase::create([
            'reference_no' => 'PO-AP-ALLOC-1',
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $today,
            'status' => 'Received',
            'grand_total' => 10000.0,
            'paid_amount' => 0.0,
            'due_amount' => 10000.0,
            'payment_status' => 'Unpaid',
            'payment_type' => 'Credit',
        ]);
        $pr = PurchaseReturn::create([
            'reference_no' => 'PR-AP-ALLOC-1',
            'purchase_id' => $po->id,
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $today,
            'status' => 'Completed',
            'grand_total' => 4000.0,
            'paid_amount' => 0.0,
            'due_amount' => 4000.0,
            'payment_status' => 'Unpaid',
        ]);
        DB::table('purchase_return_allocations')->insert([
            'purchase_return_id' => $pr->id,
            'purchase_id' => $po->id,
            'amount' => 4000.0,
            'released_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Walk-in credit sale (with customer_id = $walkIn->id) 5,000 + Walk-in return (with customer_id = NULL) 2,000 => net AR = 3,000
        Sale::create([
            'reference_no' => 'SL-WALKIN-AR',
            'customer_id' => $walkIn->id,
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $today,
            'status' => 'Completed',
            'subtotal' => 5000.0,
            'grand_total' => 5000.0,
            'paid_amount' => 0.0,
            'due_amount' => 5000.0,
            'payment_status' => 'Unpaid',
            'payment_type' => 'Credit',
            'total_cogs' => 2000.0,
        ]);
        SaleReturn::create([
            'reference_no' => 'SR-WALKIN-NULLID',
            'customer_id' => null,
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'date' => $today,
            'status' => 'Completed',
            'grand_total' => 2000.0,
            'paid_amount' => 0.0,
            'due_amount' => 2000.0,
            'return_cost_total' => 800.0,
        ]);

        // Both All-warehouse and numeric warehouse_id filter must return exact AP (6,000) & AR (3,000)
        $dashAll = $this->getJson("/api/reports/dashboard-summary?date_filter=today&year={$year}&compact=1")->assertStatus(200);
        $dashWh = $this->getJson("/api/reports/dashboard-summary?date_filter=today&year={$year}&warehouse={$outlet->id}&compact=1")->assertStatus(200);
        $apAging = $this->getJson('/api/reports/ap-aging')->assertStatus(200);
        $arAging = $this->getJson('/api/reports/ar-aging')->assertStatus(200);

        $this->assertEqualsWithDelta(6000.0, (float)$dashAll->json('data.supplier_due'), 0.01);
        $this->assertEqualsWithDelta(6000.0, (float)$dashWh->json('data.supplier_due'), 0.01);
        $this->assertEqualsWithDelta((float)$apAging->json('summary.total_payable'), (float)$dashAll->json('data.supplier_due'), 0.01);

        $this->assertEqualsWithDelta(3000.0, (float)$dashAll->json('data.customer_due'), 0.01);
        $this->assertEqualsWithDelta(3000.0, (float)$dashWh->json('data.customer_due'), 0.01);
        $this->assertEqualsWithDelta((float)$arAging->json('summary.total_receivable'), (float)$dashAll->json('data.customer_due'), 0.01);
    }

    public function test_top5_sale_return_items_projection_mirrored_tax_zero_rev_freebie_and_warehouse_name_parity(): void
    {
        $year = Carbon::today()->year;
        $today = Carbon::today()->toDateString();

        $wh1 = Outlet::create(['name' => 'Yangon Central', 'code' => 'YGN-C']);
        $wh2 = Outlet::create(['name' => 'Mandalay North', 'code' => 'MDY-N']);

        $prodHero = Product::create([
            'name' => 'Paid Hero Coffee',
            'code' => 'PRD-HERO',
            'unit_name' => 'Box',
            'cost_price' => 4000.0,
            'retail_price' => 10000.0,
            'stock_quantity' => 50,
        ]);
        $prodMirrored = Product::create([
            'name' => 'Mirrored Tax Tea',
            'code' => 'PRD-MIRR',
            'unit_name' => 'Pack',
            'cost_price' => 2000.0,
            'retail_price' => 5000.0,
            'stock_quantity' => 50,
        ]);
        $prodPromo = Product::create([
            'name' => 'Zero Revenue Promo Sample',
            'code' => 'PRD-PROMO',
            'unit_name' => 'Pcs',
            'cost_price' => 100.0,
            'retail_price' => 1000.0,
            'stock_quantity' => 100,
        ]);

        // Sale 1 (wh1): 5 pcs Paid Hero Coffee = 50,000
        $s1 = Sale::create([
            'reference_no' => 'SL-TOP5-HERO',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $wh1->id,
            'warehouse_name' => $wh1->name,
            'date' => $today . ' 09:00:00',
            'status' => 'Completed',
            'subtotal' => 50000.0,
            'discount' => 0.0,
            'tax_amount' => 0.0,
            'grand_total' => 50000.0,
            'paid_amount' => 50000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'total_cogs' => 20000.0,
        ]);
        SaleItem::create([
            'sale_id' => $s1->id,
            'product_id' => $prodHero->id,
            'product_name' => $prodHero->name,
            'product_code' => $prodHero->code,
            'quantity' => 5,
            'base_quantity' => 5,
            'unit_price' => 10000.0,
            'subtotal' => 50000.0,
            'total_cogs' => 20000.0,
        ]);

        // Sale 2 (wh1): 4 pcs Mirrored Tax Tea = 20,000 ex-tax + 5% header tax (1,000) mirrored on line
        $s2 = Sale::create([
            'reference_no' => 'SL-TOP5-MIRR',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $wh1->id,
            'warehouse_name' => $wh1->name,
            'date' => $today . ' 10:00:00',
            'status' => 'Completed',
            'subtotal' => 20000.0,
            'discount' => 0.0,
            'tax_rate' => 5.0,
            'tax_amount' => 1000.0,
            'grand_total' => 21000.0,
            'paid_amount' => 21000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'total_cogs' => 8000.0,
        ]);
        SaleItem::create([
            'sale_id' => $s2->id,
            'product_id' => $prodMirrored->id,
            'product_name' => $prodMirrored->name,
            'product_code' => $prodMirrored->code,
            'quantity' => 4,
            'base_quantity' => 4,
            'unit_price' => 5000.0,
            'tax' => 1000.0,
            'subtotal' => 20000.0,
            'total_cogs' => 8000.0,
        ]);

        // Sale 3 (wh1): 10 pcs 100%-discounted Promo Sample (net revenue = 0 Ks!)
        $s3 = Sale::create([
            'reference_no' => 'SL-TOP5-PROMO',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $wh1->id,
            'warehouse_name' => $wh1->name,
            'date' => $today . ' 11:00:00',
            'status' => 'Completed',
            'subtotal' => 10000.0,
            'discount' => 10000.0,
            'tax_amount' => 0.0,
            'grand_total' => 0.0,
            'paid_amount' => 0.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'total_cogs' => 1000.0,
        ]);
        SaleItem::create([
            'sale_id' => $s3->id,
            'product_id' => $prodPromo->id,
            'product_name' => $prodPromo->name,
            'product_code' => $prodPromo->code,
            'quantity' => 10,
            'base_quantity' => 10,
            'unit_price' => 1000.0,
            'subtotal' => 10000.0,
            'total_cogs' => 1000.0,
        ]);

        // Sale 4 (wh2): separate branch sale to verify branch filtering isolation
        $s4 = Sale::create([
            'reference_no' => 'SL-TOP5-WH2',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $wh2->id,
            'warehouse_name' => $wh2->name,
            'date' => $today . ' 11:30:00',
            'status' => 'Completed',
            'subtotal' => 90000.0,
            'grand_total' => 90000.0,
            'paid_amount' => 90000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'total_cogs' => 36000.0,
        ]);
        SaleItem::create([
            'sale_id' => $s4->id,
            'product_id' => $prodHero->id,
            'product_name' => $prodHero->name,
            'product_code' => $prodHero->code,
            'quantity' => 9,
            'base_quantity' => 9,
            'unit_price' => 10000.0,
            'subtotal' => 90000.0,
            'total_cogs' => 36000.0,
        ]);

        // Return A (via Eloquent): returns 2 pcs Mirrored Tax Tea WITH mirrored 5% order tax (500) on line
        // Must sync sale_return_items with net_revenue = 10,000 (NOT 9,500) and line_tax_total = 0!
        $srMirrored = SaleReturn::create([
            'reference_no' => 'SR-TOP5-MIRR',
            'sale_reference_no' => $s2->reference_no,
            'customer_name' => 'Walk-in',
            'warehouse_id' => $wh1->id,
            'warehouse_name' => $wh1->name,
            'date' => $today . ' 12:00:00',
            'status' => 'Completed',
            'subtotal' => 10000.0,
            'discount' => 0.0,
            'tax_rate' => 5.0,
            'tax_amount' => 500.0,
            'grand_total' => 10500.0,
            'return_cost_total' => 4000.0,
            'items_payload' => json_encode([[
                'product_id' => $prodMirrored->id,
                'quantity' => 2,
                'conversion_rate' => 1,
                'base_quantity' => 2,
                'unit_price' => 5000.0,
                'tax' => 500.0,
                'subtotal' => 10000.0,
            ]]),
        ]);

        $srMirrored->refresh();
        $this->assertTrue((bool)$srMirrored->has_return_items);
        $this->assertEqualsWithDelta(0.0, (float)$srMirrored->line_tax_total, 0.01);
        $projRow = DB::table('sale_return_items')->where('sale_return_id', $srMirrored->id)->first();
        $this->assertNotNull($projRow);
        $this->assertEqualsWithDelta(2.0, (float)$projRow->base_quantity, 0.001);
        $this->assertEqualsWithDelta(10000.0, (float)$projRow->net_revenue, 0.01);

        // Return B (raw DB::table insert with has_return_items = 0): returns 1 pc Paid Hero Coffee (10,000)
        // Verifies hybrid fast projection + unsynced JSON fallback work together seamlessly!
        DB::table('sale_returns')->insert([
            'reference_no' => 'SR-TOP5-RAW',
            'customer_name' => 'Walk-in',
            'warehouse_id' => $wh1->id,
            'warehouse_name' => $wh1->name,
            'date' => $today . ' 12:30:00',
            'status' => 'Completed',
            'subtotal' => 10000.0,
            'discount' => 0.0,
            'tax_amount' => 0.0,
            'line_tax_total' => 0.0,
            'has_return_items' => 0,
            'grand_total' => 10000.0,
            'return_cost_total' => 4000.0,
            'items_payload' => json_encode([[
                'product_id' => $prodHero->id,
                'quantity' => 1,
                'conversion_rate' => 1,
                'base_quantity' => 1,
                'unit_price' => 10000.0,
                'subtotal' => 10000.0,
            ]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Compare Dashboard by warehouse display name vs numeric warehouse ID -> MUST match to 0.00 Ks
        $dashByName = $this->getJson('/api/reports/dashboard-summary?date_filter=today&year=' . $year . '&warehouse=' . urlencode('Yangon Central') . '&compact=1')
            ->assertStatus(200);
        $dashById = $this->getJson("/api/reports/dashboard-summary?date_filter=today&year={$year}&warehouse={$wh1->id}&compact=1")
            ->assertStatus(200);

        $this->assertEqualsWithDelta(50000.0, (float)$dashByName->json('data.net_sales'), 0.01);
        $this->assertEqualsWithDelta((float)$dashById->json('data.net_sales'), (float)$dashByName->json('data.net_sales'), 0.01);
        $this->assertEqualsWithDelta((float)$dashById->json('data.net_profit'), (float)$dashByName->json('data.net_profit'), 0.01);
        $this->assertEquals($dashById->json('data.monthly_trends.sales'), $dashByName->json('data.monthly_trends.sales'));

        // Top 5 by Qty includes Promo (10), Hero (4), Mirrored (2) with canonical aliases
        $topQty = $dashByName->json('data.top_products');
        $this->assertCount(3, $topQty);
        $this->assertSame($prodPromo->id, $topQty[0]['product_id']);
        $this->assertEqualsWithDelta(10.0, (float)$topQty[0]['total_sold_quantity'], 0.01);
        $this->assertSame($prodHero->id, $topQty[1]['product_id']);
        $this->assertSame('Box', $topQty[1]['unit_name']);
        $this->assertEqualsWithDelta(4.0, (float)$topQty[1]['total_quantity'], 0.01);
        $this->assertEqualsWithDelta(40000.0, (float)$topQty[1]['total_sales_revenue'], 0.01);
        $this->assertSame($prodMirrored->id, $topQty[2]['product_id']);
        $this->assertEqualsWithDelta(2.0, (float)$topQty[2]['total_quantity'], 0.01);
        $this->assertEqualsWithDelta(10000.0, (float)$topQty[2]['total_revenue'], 0.01);

        // Top 5 by Revenue MUST exclude 0 Ks Zero Revenue Promo Sample!
        $topRev = $dashByName->json('data.top_products_by_revenue');
        $this->assertCount(2, $topRev);
        $this->assertSame($prodHero->id, $topRev[0]['product_id']);
        $this->assertEqualsWithDelta(40000.0, (float)$topRev[0]['total_revenue'], 0.01);
        $this->assertSame($prodMirrored->id, $topRev[1]['product_id']);
        $this->assertEqualsWithDelta(10000.0, (float)$topRev[1]['total_revenue'], 0.01);

        // Exact 0.00 Ks reconciliation with Top Selling Report!
        $topReport = $this->getJson("/api/reports/top-selling?warehouse={$wh1->id}&start_date={$today}&end_date={$today}&sort_by=revenue")
            ->assertStatus(200);
        $repRows = collect($topReport->json('data'))->keyBy('product_id');
        $this->assertEqualsWithDelta(40000.0, (float)$repRows[$prodHero->id]['total_sales_revenue'], 0.01);
        $this->assertEqualsWithDelta(10000.0, (float)$repRows[$prodMirrored->id]['total_sales_revenue'], 0.01);

        // Updating SaleReturn automatically updates sale_return_items projection
        $srMirrored->update([
            'subtotal' => 5000.0,
            'tax_amount' => 250.0,
            'grand_total' => 5250.0,
            'items_payload' => json_encode([[
                'product_id' => $prodMirrored->id,
                'quantity' => 1,
                'conversion_rate' => 1,
                'base_quantity' => 1,
                'unit_price' => 5000.0,
                'tax' => 250.0,
                'subtotal' => 5000.0,
            ]]),
        ]);
        $dashAfterUpdate = $this->getJson("/api/reports/dashboard-summary?date_filter=today&year={$year}&warehouse={$wh1->id}&compact=1")
            ->assertStatus(200);
        $topRevAfter = collect($dashAfterUpdate->json('data.top_products_by_revenue'))->keyBy('product_id');
        $this->assertEqualsWithDelta(3.0, (float)$topRevAfter[$prodMirrored->id]['total_quantity'], 0.01);
        $this->assertEqualsWithDelta(15000.0, (float)$topRevAfter[$prodMirrored->id]['total_revenue'], 0.01);

        // Deleting SaleReturn automatically removes its sale_return_items rows
        $srIdDeleted = $srMirrored->id;
        $srMirrored->delete();
        $this->assertSame(0, DB::table('sale_return_items')->where('sale_return_id', $srIdDeleted)->count());
    }
}
