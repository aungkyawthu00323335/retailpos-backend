<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\Product;
use App\Models\Outlet;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ProfitLossDateFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_profit_loss_date_filter_presets_and_fifo_cogs(): void
    {
        // Pin mid-month so "today" and "yesterday" always fall inside "this_month"
        Carbon::setTestNow(Carbon::create(2026, 11, 15, 12, 0, 0));
        $outletA = Outlet::create(['name' => 'Downtown Branch', 'code' => 'DT-01']);
        $outletB = Outlet::create(['name' => 'Uptown Branch', 'code' => 'UT-02']);

        $product = Product::create([
            'name' => 'High Grade Rice',
            'code' => 'RICE-01',
            'cost_price' => 50.0,
            'retail_price' => 100.0,
            'stock_quantity' => 100,
        ]);

        $today = Carbon::today()->toDateString();
        $yesterday = Carbon::yesterday()->toDateString();

        // 1. Sale Today on Downtown Branch (Gross = 1,000, FIFO COGS = 500)
        $saleTodayId = DB::table('sales')->insertGetId([
            'reference_no' => 'SL-1001',
            'warehouse_name' => $outletA->name,
            'customer_name' => 'Customer A',
            'date' => $today . ' 10:30:00',
            'status' => 'Completed',
            'subtotal' => 1000.0,
            'grand_total' => 1000.0,
            'paid_amount' => 1000.0,
            'due_amount' => 0.0,
            'total_cogs' => 500.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('sale_items')->insert([
            'sale_id' => $saleTodayId,
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'unit_price' => 100.0,
            'quantity' => 10,
            'base_quantity' => 10,
            'subtotal' => 1000.0,
            'total_cogs' => 500.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 2. Sale Yesterday on Uptown Branch (Gross = 2,000, FIFO COGS = 1,000)
        $saleYestId = DB::table('sales')->insertGetId([
            'reference_no' => 'SL-1002',
            'warehouse_name' => $outletB->name,
            'customer_name' => 'Customer B',
            'date' => $yesterday . ' 14:00:00',
            'status' => 'Completed',
            'subtotal' => 2000.0,
            'grand_total' => 2000.0,
            'paid_amount' => 2000.0,
            'due_amount' => 0.0,
            'total_cogs' => 1000.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('sale_items')->insert([
            'sale_id' => $saleYestId,
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'unit_price' => 100.0,
            'quantity' => 20,
            'base_quantity' => 20,
            'subtotal' => 2000.0,
            'total_cogs' => 1000.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 3. Operating Expense Today ($150 on Downtown)
        DB::table('expenses')->insert([
            'reference_no' => 'EXP-1001',
            'title' => 'Electricity Bill',
            'warehouse_name' => $outletA->name,
            'expense_category_name' => 'Utilities',
            'date' => $today,
            'amount' => 150.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 4. Test 'today' preset on Downtown
        $resToday = $this->getJson('/api/reports/profit-loss?date_filter=today&warehouse_name=' . urlencode($outletA->name) . '&force_refresh=true');
        $resToday->assertStatus(200);
        $dataToday = $resToday->json('data');

        $this->assertEquals(1000.0, $dataToday['total_net_sales']);
        $this->assertEquals(500.0, $dataToday['total_cogs']);
        $this->assertEquals(500.0, $dataToday['total_gross_profit']);
        $this->assertEquals(150.0, $dataToday['total_expenses']);
        $this->assertEquals(350.0, $dataToday['total_net_profit']); // 500 - 150 = 350
        $this->assertEquals(35.0, $dataToday['net_margin_percentage']); // 350 / 1000 = 35%
        $this->assertEquals(1, $dataToday['total_orders']);
        $this->assertEquals(1000.0, $dataToday['average_order_value']);

        // 5. Test 'yesterday' preset on Uptown
        $resYest = $this->getJson('/api/reports/profit-loss?date_filter=yesterday&warehouse_name=' . urlencode($outletB->name) . '&force_refresh=true');
        $resYest->assertStatus(200);
        $dataYest = $resYest->json('data');

        $this->assertEquals(2000.0, $dataYest['total_net_sales']);
        $this->assertEquals(1000.0, $dataYest['total_cogs']);
        $this->assertEquals(1000.0, $dataYest['total_gross_profit']);
        $this->assertEquals(1000.0, $dataYest['total_net_profit']);

        // 6. Test 'this_month' across All warehouses
        $resMonth = $this->getJson('/api/reports/profit-loss?date_filter=this_month&warehouse=All&force_refresh=true');
        $resMonth->assertStatus(200);
        $dataMonth = $resMonth->json('data');

        $this->assertEquals(3000.0, $dataMonth['total_net_sales']);
        $this->assertEquals(1500.0, $dataMonth['total_cogs']);
        $this->assertEquals(1500.0, $dataMonth['total_gross_profit']);
        $this->assertEquals(1350.0, $dataMonth['total_net_profit']); // 1500 - 150 = 1350
        $this->assertEquals(2, $dataMonth['total_orders']);
        $this->assertEquals(1500.0, $dataMonth['average_order_value']);
    }

    public function test_profit_loss_7_days_alias_warehouse_id_param_and_shipping_reconciliation(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 15, 12, 0, 0));

        $outletA = Outlet::create(['name' => 'Yangon Main', 'code' => 'YGN-01']);
        $outletB = Outlet::create(['name' => 'Mandalay Hub', 'code' => 'MDY-02']);

        $day = Carbon::today()->subDays(2)->toDateString();

        // Outlet A sale: subtotal 10,000, tax 500, shipping 1,200 => grand_total 11,700; COGS 6,000
        DB::table('sales')->insert([
            'reference_no' => 'SL-SHIP-1',
            'warehouse_id' => $outletA->id,
            'warehouse_name' => $outletA->name,
            'customer_name' => 'Walk-in',
            'date' => $day . ' 09:00:00',
            'status' => 'Completed',
            'subtotal' => 10000.0,
            'tax_amount' => 500.0,
            'shipping' => 1200.0,
            'grand_total' => 11700.0,
            'paid_amount' => 11700.0,
            'due_amount' => 0.0,
            'total_cogs' => 6000.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Outlet A partial return: product 2,000, tax 100, shipping refunded 200 => grand_total 2,300; returned COGS 1,200
        DB::table('sale_returns')->insert([
            'reference_no' => 'SR-SHIP-1',
            'warehouse_id' => $outletA->id,
            'warehouse_name' => $outletA->name,
            'customer_name' => 'Walk-in',
            'date' => $day . ' 11:00:00',
            'status' => 'Completed',
            'tax_amount' => 100.0,
            'line_tax_total' => 0.0,
            'shipping' => 200.0,
            'grand_total' => 2300.0,
            'paid_amount' => 2300.0,
            'due_amount' => 0.0,
            'return_cost_total' => 1200.0,
            'items_payload' => '[]',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Outlet B sale (should be excluded when filtering by ?warehouse_id=$outletA->id)
        DB::table('sales')->insert([
            'reference_no' => 'SL-SHIP-2',
            'warehouse_id' => $outletB->id,
            'warehouse_name' => $outletB->name,
            'customer_name' => 'Walk-in',
            'date' => $day . ' 10:00:00',
            'status' => 'Completed',
            'subtotal' => 5000.0,
            'tax_amount' => 0.0,
            'shipping' => 500.0,
            'grand_total' => 5500.0,
            'paid_amount' => 5500.0,
            'due_amount' => 0.0,
            'total_cogs' => 2500.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Verify '7_days' alias matches 'last_7_days'
        $res7d = $this->getJson('/api/reports/profit-loss?date_filter=7_days&warehouse_id=' . $outletA->id)->assertStatus(200);
        $resLast7d = $this->getJson('/api/reports/profit-loss?date_filter=last_7_days&warehouse_id=' . $outletA->id)->assertStatus(200);

        $d = $res7d->json('data');
        $s7 = $d['summary'];
        $sLast7 = $resLast7d->json('data.summary');
        unset($s7['date_filter'], $sLast7['date_filter']);
        $this->assertEquals($sLast7, $s7);

        // Net Sales = 10,000 - 2,000 = 8,000; COGS = 6,000 - 1,200 = 4,800; GP = 3,200
        // Shipping Income = 1,200 - 200 = 1,000; Net Profit = 3,200 + 1,000 = 4,200
        $this->assertEqualsWithDelta(10000.0, (float)$d['total_gross_sales'], 0.01);
        $this->assertEqualsWithDelta(2000.0, (float)$d['total_sales_return'], 0.01);
        $this->assertEqualsWithDelta(8000.0, (float)$d['total_net_sales'], 0.01);
        $this->assertEqualsWithDelta(4800.0, (float)$d['total_cogs'], 0.01);
        $this->assertEqualsWithDelta(3200.0, (float)$d['total_gross_profit'], 0.01);
        $this->assertEqualsWithDelta(1000.0, (float)$d['total_shipping_income'], 0.01);
        $this->assertEqualsWithDelta(1000.0, (float)$d['shipping_income'], 0.01);
        $this->assertEqualsWithDelta(4200.0, (float)$d['total_net_profit'], 0.01);
        $this->assertCount(1, $d['periods']);
        $this->assertEqualsWithDelta(1000.0, (float)$d['periods'][0]['shipping_income'], 0.01);
        $this->assertEqualsWithDelta(4200.0, (float)$d['periods'][0]['net_profit'], 0.01);
    }

    public function test_profit_loss_single_pass_adjustments_mixed_fallback_and_filtered_reconciliation(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 15, 12, 0, 0));

        $outletA = Outlet::create(['name' => 'Profit Branch', 'code' => 'PB-01']);
        $outletB = Outlet::create(['name' => 'Loss Branch', 'code' => 'LB-02']);
        $product = Product::create([
            'name' => 'Test Oil',
            'code' => 'OIL-01',
            'cost_price' => 100.0,
            'retail_price' => 200.0,
            'stock_quantity' => 100,
        ]);

        // Profit Branch: Net Sales 10,000, COGS 4,000 => GP 6,000; OPEX 500 (Rent)
        DB::table('sales')->insert([
            'reference_no' => 'SL-ADJ-A',
            'warehouse_id' => $outletA->id,
            'warehouse_name' => $outletA->name,
            'customer_name' => 'Cust A',
            'date' => '2026-11-10 10:00:00',
            'status' => 'Completed',
            'subtotal' => 10000.0,
            'grand_total' => 10000.0,
            'paid_amount' => 10000.0,
            'due_amount' => 0.0,
            'total_cogs' => 4000.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('expenses')->insert([
            'reference_no' => 'EXP-ADJ-A',
            'title' => 'Shop Rent',
            'warehouse_id' => $outletA->id,
            'warehouse_name' => $outletA->name,
            'expense_category_name' => 'Rent',
            'payment_status' => 'Paid',
            'date' => '2026-11-10',
            'amount' => 500.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Profit Branch fast-header operating gain (+300) and non-P&L opening equity (+5,000)
        $adjOpFastId = DB::table('stock_adjustments')->insertGetId([
            'reference_no' => 'ADJ-OP-FAST',
            'warehouse_id' => $outletA->id,
            'warehouse_name' => $outletA->name,
            'date' => '2026-11-10',
            'type' => 'Addition',
            'reason_code' => 'physical_count_gain',
            'affects_pnl' => 1,
            'total_value' => 300.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_adjustment_items')->insert([
            'stock_adjustment_id' => $adjOpFastId,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_code' => $product->code,
            'quantity' => 3,
            'unit_cost' => 100.0,
            'subtotal' => 300.0,
            'type' => 'Addition',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $adjCapFastId = DB::table('stock_adjustments')->insertGetId([
            'reference_no' => 'ADJ-CAP-A',
            'warehouse_id' => $outletA->id,
            'warehouse_name' => $outletA->name,
            'date' => '2026-11-10',
            'type' => 'Addition',
            'reason_code' => 'opening_stock',
            'affects_pnl' => 0,
            'total_value' => 5000.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_adjustment_items')->insert([
            'stock_adjustment_id' => $adjCapFastId,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_code' => $product->code,
            'quantity' => 50,
            'unit_cost' => 100.0,
            'subtotal' => 5000.0,
            'type' => 'Addition',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Loss Branch: Net Sales 1,000, COGS 800 => GP 200; OPEX 1,500 (Utilities);
        // Mixed adjustment header (triggers exact items fallback: +100 Gain & -400 Loss => Net -300)
        // Plus Non-P&L equity +2,000 on Loss Branch
        DB::table('sales')->insert([
            'reference_no' => 'SL-ADJ-B',
            'warehouse_id' => $outletB->id,
            'warehouse_name' => $outletB->name,
            'customer_name' => 'Cust B',
            'date' => '2026-11-11 10:00:00',
            'status' => 'Completed',
            'subtotal' => 1000.0,
            'grand_total' => 1000.0,
            'paid_amount' => 1000.0,
            'due_amount' => 0.0,
            'total_cogs' => 800.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('expenses')->insert([
            'reference_no' => 'EXP-ADJ-B',
            'title' => 'Power Bill',
            'warehouse_id' => $outletB->id,
            'warehouse_name' => $outletB->name,
            'expense_category_name' => 'Utilities',
            'payment_status' => 'Paid',
            'date' => '2026-11-11',
            'amount' => 1500.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $adjMixedId = DB::table('stock_adjustments')->insertGetId([
            'reference_no' => 'ADJ-OP-MIXED',
            'warehouse_id' => $outletB->id,
            'warehouse_name' => $outletB->name,
            'date' => '2026-11-11',
            'type' => 'Mixed',
            'reason_code' => 'damage',
            'affects_pnl' => 1,
            'total_value' => 0.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_adjustment_items')->insert([
            [
                'stock_adjustment_id' => $adjMixedId,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'product_code' => $product->code,
                'quantity' => 1,
                'unit_cost' => 100.0,
                'subtotal' => 100.0,
                'type' => 'Addition',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'stock_adjustment_id' => $adjMixedId,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'product_code' => $product->code,
                'quantity' => 4,
                'unit_cost' => 100.0,
                'subtotal' => 400.0,
                'type' => 'Subtraction',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        $adjCapBId = DB::table('stock_adjustments')->insertGetId([
            'reference_no' => 'ADJ-CAP-B',
            'warehouse_id' => $outletB->id,
            'warehouse_name' => $outletB->name,
            'date' => '2026-11-11',
            'type' => 'Addition',
            'reason_code' => 'opening_stock',
            'affects_pnl' => 0,
            'total_value' => 2000.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_adjustment_items')->insert([
            'stock_adjustment_id' => $adjCapBId,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_code' => $product->code,
            'quantity' => 20,
            'unit_cost' => 100.0,
            'subtotal' => 2000.0,
            'type' => 'Addition',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Unfiltered: Total Gain = 400 (300 fast + 100 mixed), Total Loss = 400 (mixed), Non-PnL = 7,000
        $allRes = $this->getJson('/api/reports/profit-loss?date_filter=this_month')->assertStatus(200)->json('data');
        $this->assertEqualsWithDelta(400.0, (float)$allRes['inventory_gain'], 0.01);
        $this->assertEqualsWithDelta(400.0, (float)$allRes['inventory_loss'], 0.01);
        $this->assertEqualsWithDelta(7000.0, (float)$allRes['non_pnl_adjustments'], 0.01);
        // Profit Branch Net = 6,000 - 500 + 300 = 5,800; Loss Branch Net = 200 - 1,500 + 100 - 400 = -1,600 => Total 4,200
        $this->assertEqualsWithDelta(4200.0, (float)$allRes['total_net_profit'], 0.01);

        // Filtered by status=Loss: ONLY Loss Branch should appear, and BOTH expense_breakdown & non_pnl_adjustments must reconcile!
        $lossRes = $this->getJson('/api/reports/profit-loss?date_filter=this_month&status=Loss')->assertStatus(200)->json('data');
        $this->assertCount(1, $lossRes['periods']);
        $this->assertSame('Loss Branch', $lossRes['periods'][0]['warehouse_name']);
        $this->assertEqualsWithDelta(-1600.0, (float)$lossRes['total_net_profit'], 0.01);
        $this->assertEqualsWithDelta(1500.0, (float)$lossRes['total_expenses'], 0.01);
        $this->assertEqualsWithDelta(2000.0, (float)$lossRes['non_pnl_adjustments'], 0.01);
        $this->assertCount(1, $lossRes['expense_breakdown']);
        $this->assertSame('Utilities', $lossRes['expense_breakdown'][0]['category']);
        $this->assertEqualsWithDelta(1500.0, (float)$lossRes['expense_breakdown'][0]['amount'], 0.01);
    }

    public function test_profit_loss_cost_masked_rbac_hides_costs_and_status_side_channel(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 15, 12, 0, 0));

        $outlet = Outlet::create(['name' => 'Main Outlet', 'code' => 'MO-01']);
        $role = Role::create([
            'name' => 'PL Revenue Only Viewer',
            'slug' => 'pl-revenue-only-viewer',
            'permissions' => ['report_profit_loss.view'], // No products.view_cost!
        ]);
        $user = User::create([
            'name' => 'Revenue Auditor',
            'email' => 'rev_auditor@example.com',
            'password' => bcrypt('password123'),
            'role_id' => $role->id,
            'api_token' => 'pl_rev_only_token_001',
        ]);
        $user->outlets()->sync([$outlet->id]);

        // Loss-making month (Sales 1,000, COGS 2,000, OPEX 300 => actual Net Loss -1,300)
        DB::table('sales')->insert([
            'reference_no' => 'SL-RBAC-1',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'customer_name' => 'Cust',
            'date' => '2026-11-12 10:00:00',
            'status' => 'Completed',
            'subtotal' => 1000.0,
            'shipping' => 150.0,
            'grand_total' => 1150.0,
            'paid_amount' => 1150.0,
            'due_amount' => 0.0,
            'total_cogs' => 2000.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('expenses')->insert([
            'reference_no' => 'EXP-RBAC-1',
            'title' => 'Internet',
            'warehouse_id' => $outlet->id,
            'warehouse_name' => $outlet->name,
            'expense_category_name' => 'Utilities',
            'payment_status' => 'Paid',
            'date' => '2026-11-12',
            'amount' => 300.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $res = $this->withToken($user->api_token)
            ->getJson('/api/reports/profit-loss?date_filter=this_month&status=Loss')
            ->assertStatus(200);

        $this->assertTrue((bool)$res->json('cost_masked'));
        $data = $res->json('data');
        $this->assertTrue((bool)$data['summary']['cost_masked']);
        $this->assertEqualsWithDelta(1000.0, (float)$data['total_net_sales'], 0.01);
        $this->assertEqualsWithDelta(150.0, (float)$data['total_shipping_income'], 0.01);
        $this->assertEqualsWithDelta(300.0, (float)$data['total_expenses'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float)$data['total_cogs'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float)$data['total_gross_profit'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float)$data['total_net_profit'], 0.01);
        // Status must be masked to Protected (cannot leak Loss/Profitable via row status or ?status=Loss filter)
        $this->assertCount(1, $data['periods']);
        $this->assertSame('Protected', $data['periods'][0]['status']);
        $this->assertEqualsWithDelta(0.0, (float)$data['periods'][0]['net_profit'], 0.01);
    }
}
