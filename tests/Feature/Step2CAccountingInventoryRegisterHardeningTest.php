<?php

namespace Tests\Feature;

use App\Models\CashRegister;
use App\Models\CashRegisterTransaction;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\InventoryBatch;
use App\Models\LateOfflineReconciliation;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\User;
use App\Services\FifoInventoryService;
use App\Services\InventoryLedgerRepairService;
use App\Services\TelegramNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class Step2CAccountingInventoryRegisterHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $wh1;
    private Outlet $wh2;
    private User $admin;
    private string $adminToken;
    private User $cashier;
    private string $cashierToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wh1 = Outlet::create(['name' => 'Yangon Main', 'is_active' => true]);
        $this->wh2 = Outlet::create(['name' => 'Mandalay Branch', 'is_active' => true]);

        $adminRole = Role::create([
            'name' => 'Super Admin',
            'slug' => 'super_admin',
            'permissions' => ['*'],
            'status' => 'Active',
        ]);

        $cashierRole = Role::create([
            'name' => 'POS Cashier',
            'slug' => 'pos-cashier-2c',
            'permissions' => [
                'pos.view',
                'pos.checkout',
                'cash_register.open_close',
                'cash_register.view',
                'report_cashier_audit.view',
            ],
            'status' => 'Active',
        ]);

        $this->adminToken = Str::random(48);
        $this->admin = User::create([
            'name' => 'Chief Auditor',
            'email' => 'auditor2c@test.local',
            'password' => bcrypt('Secret123!'),
            'role_id' => $adminRole->id,
            'role' => 'Super Admin',
            'api_token' => User::hashApiToken($this->adminToken),
            'api_token_created_at' => now(),
            'status' => 'Active',
        ]);
        $this->admin->outlets()->sync([$this->wh1->id, $this->wh2->id]);

        $this->cashierToken = Str::random(48);
        $this->cashier = User::create([
            'name' => 'Cashier Aye',
            'email' => 'aye2c@test.local',
            'password' => bcrypt('Secret123!'),
            'role_id' => $cashierRole->id,
            'role' => 'POS Cashier',
            'api_token' => User::hashApiToken($this->cashierToken),
            'api_token_created_at' => now(),
            'status' => 'Active',
        ]);
        $this->cashier->outlets()->sync([$this->wh1->id]);
    }

    public function test_bug011_inventory_ledger_repair_excludes_voided_pending_ordered_and_never_fabricates_zero_cost_opening(): void
    {
        $prod = Product::create([
            'name' => 'Ledger Audit Tea',
            'code' => 'PRD-B11-1',
            'sku' => 'SKU-B11-1',
            'cost_price' => 1000,
            'purchase_price' => 1000,
            'selling_price' => 2000,
            'retail_price' => 2000,
            'stock_quantity' => 5,
            'status' => 'Active',
            'is_active' => 1,
        ]);

        DB::table('stock_balances')->insert([
            'warehouse_id' => $this->wh1->id,
            'product_id' => $prod->id,
            'quantity' => 5,
            'created_at' => '2026-01-01 08:00:00',
            'updated_at' => '2026-01-01 08:00:00',
        ]);
        DB::table('stock_movements')->insert([
            'warehouse_id' => $this->wh1->id,
            'product_id' => $prod->id,
            'movement_type' => 'opening_stock',
            'reference_type' => 'initial_seed',
            'reference_id' => (string) $prod->id,
            'quantity_in' => 5,
            'quantity_out' => 0,
            'balance_after' => 5,
            'created_by' => $this->admin->id,
            'created_at' => '2026-01-01 08:00:00',
        ]);

        $insertSale = function (string $ref, string $status, float $qty) use ($prod): void {
            $saleId = DB::table('sales')->insertGetId([
                'reference_no' => $ref,
                'customer_name' => 'Walk-in Customer',
                'warehouse_id' => $this->wh1->id,
                'warehouse_name' => $this->wh1->name,
                'date' => '2026-02-10 10:00:00',
                'status' => $status,
                'grand_total' => $qty * 2000,
                'created_at' => '2026-02-10 10:00:00',
                'updated_at' => '2026-02-10 10:00:00',
            ]);
            DB::table('sale_items')->insert([
                'sale_id' => $saleId,
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'unit_price' => 2000,
                'quantity' => $qty,
                'base_quantity' => $qty,
                'subtotal' => $qty * 2000,
                'created_at' => '2026-02-10 10:00:00',
                'updated_at' => '2026-02-10 10:00:00',
            ]);
        };

        // Authentic completed sales (-2 and -8 => 5 - 10 = -5 overdraft)
        $insertSale('SA-B11-COMP1', 'Completed', 2);
        $insertSale('SA-B11-COMP2', 'Completed', 8);
        // Excluded statuses that MUST NOT deduct inventory
        $insertSale('SA-B11-VOIDED', 'Voided', 3);
        $insertSale('SA-B11-PENDING', 'Pending', 4);
        $insertSale('SA-B11-ORDERED', 'Ordered', 2);

        $res = app(InventoryLedgerRepairService::class)->repairAll(true);

        $this->assertSame(0, $res['opening_shortfalls_topped_up']);
        $this->assertSame(1, $res['negative_overdraft_balances']);

        // Never fabricates backdated 2025-05-01 $0 opening_stock or mutates existing opening stock
        $this->assertSame(0, DB::table('stock_movements')->where('created_at', '2025-05-01 08:00:00')->count());
        $this->assertEqualsWithDelta(
            5.0,
            (float) DB::table('stock_movements')->where('movement_type', 'opening_stock')->sum('quantity_in'),
            0.001
        );

        // Exact closing balance = 5 - 2 - 8 = -5 (Voided/Pending/Ordered excluded)
        $this->assertEqualsWithDelta(
            -5.0,
            (float) DB::table('stock_balances')->where('warehouse_id', $this->wh1->id)->where('product_id', $prod->id)->value('quantity'),
            0.001
        );
    }

    public function test_bug012_fifo_blocks_future_batch_depletion_absorbs_overdraft_and_locks_return_conversion_rate(): void
    {
        $prod = Product::create([
            'name' => 'FIFO Chronology Item',
            'code' => 'PRD-B12-1',
            'sku' => 'SKU-B12-1',
            'cost_price' => 100,
            'purchase_price' => 100,
            'selling_price' => 300,
            'retail_price' => 300,
            'stock_quantity' => 12,
            'status' => 'Active',
            'is_active' => 1,
        ]);

        $batchPast = InventoryBatch::create([
            'warehouse_id' => $this->wh1->id,
            'product_id' => $prod->id,
            'source_type' => 'purchase',
            'source_reference' => 'PO-JAN',
            'initial_quantity' => 2,
            'remaining_quantity' => 2,
            'unit_cost' => 100,
            'status' => 'active',
            'received_date' => '2026-01-01 10:00:00',
        ]);

        $batchFuture = InventoryBatch::create([
            'warehouse_id' => $this->wh1->id,
            'product_id' => $prod->id,
            'source_type' => 'purchase',
            'source_reference' => 'PO-FEB',
            'initial_quantity' => 10,
            'remaining_quantity' => 10,
            'unit_cost' => 250,
            'status' => 'active',
            'received_date' => '2026-02-01 10:00:00',
        ]);

        // 1. Backdated sale on 2026-01-15 needing 5 units MUST NOT deplete future batch from 2026-02-01
        $fifo = app(FifoInventoryService::class);
        $sale = Sale::create([
            'reference_no' => 'SA-B12-PAST',
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-01-15 12:00:00',
            'status' => 'Completed',
            'grand_total' => 1500,
            'paid_amount' => 1500,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        $saleItem = SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $prod->id,
            'product_code' => $prod->code,
            'product_name' => $prod->name,
            'unit_price' => 300,
            'quantity' => 5,
            'base_quantity' => 5,
            'subtotal' => 1500,
        ]);

        $depleteRes = $fifo->depleteFifo(
            warehouseId: $this->wh1->id,
            productId: $prod->id,
            variantId: null,
            neededBaseQty: 5.0,
            saleId: $sale->id,
            saleItemId: $saleItem->id,
            saleDate: '2026-01-15 12:00:00',
            fallbackCost: 100.0
        );

        $this->assertEqualsWithDelta(0.0, (float) $batchPast->fresh()->remaining_quantity, 0.001);
        $this->assertEqualsWithDelta(10.0, (float) $batchFuture->fresh()->remaining_quantity, 0.001);
        // 2 @ 100 + 3 fallback @ 100 = 500 (never 250 from future Feb batch!)
        $this->assertEqualsWithDelta(500.0, (float) $depleteRes['total_cogs'], 0.01);

        // 2. Backdated adjustment subtraction on 2026-01-20 MUST also not touch Feb future batch
        $adjLayers = [];
        $fifo->depleteForAdjustment(
            warehouseId: $this->wh1->id,
            productId: $prod->id,
            variantId: null,
            baseQty: 3.0,
            referenceNo: 'AD-B12-PAST',
            fallbackCost: 100.0,
            recordedLayers: $adjLayers,
            adjustmentDate: '2026-01-20 12:00:00'
        );
        $this->assertEqualsWithDelta(10.0, (float) $batchFuture->fresh()->remaining_quantity, 0.001);

        // 3. SaleReturn custom conversion_rate rejected (422) when product has no active sale unit links
        $recentSale = Sale::create([
            'reference_no' => 'SA-B12-RECENT',
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->subDay()->toDateTimeString(),
            'status' => 'Completed',
            'subtotal' => 1500,
            'grand_total' => 1500,
            'paid_amount' => 1500,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SaleItem::create([
            'sale_id' => $recentSale->id,
            'product_id' => $prod->id,
            'product_code' => $prod->code,
            'product_name' => $prod->name,
            'unit_price' => 300,
            'quantity' => 5,
            'base_quantity' => 5,
            'subtotal' => 1500,
        ]);

        $retBadRate = $this->withToken($this->adminToken)->postJson('/api/sale-returns', [
            'sale_id' => $recentSale->id,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->toDateString(),
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 300,
            'items' => [[
                'product_id' => $prod->id,
                'quantity' => 1,
                'conversion_rate' => 10,
                'unit_price' => 300,
            ]],
        ]);
        $retBadRate->assertStatus(422);

        // 4. Overdraft absorption on Sale Return: force stock balance to -3 (and remove future batch), return +5 => book = +2 & FIFO batches remaining = +2
        InventoryBatch::where('product_id', $prod->id)->delete();
        StockBalance::updateOrCreate(
            ['warehouse_id' => $this->wh1->id, 'product_id' => $prod->id, 'product_variant_id' => null],
            ['quantity' => -3.0]
        );
        $prod->update(['stock_quantity' => -3.0]);

        $retOk = $this->withToken($this->adminToken)->postJson('/api/sale-returns', [
            'sale_id' => $recentSale->id,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->toDateString(),
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 1500,
            'items' => [[
                'product_id' => $prod->id,
                'quantity' => 5,
                'unit_price' => 300,
            ]],
        ]);
        $retOk->assertStatus(201);

        $bookAfterRet = (float) StockBalance::where('warehouse_id', $this->wh1->id)->where('product_id', $prod->id)->value('quantity');
        $batchAfterRet = (float) InventoryBatch::where('warehouse_id', $this->wh1->id)->where('product_id', $prod->id)->sum('remaining_quantity');
        $this->assertEqualsWithDelta(2.0, $bookAfterRet, 0.001);
        $this->assertEqualsWithDelta(2.0, $batchAfterRet, 0.001);

        // 5. Overdraft absorption on Adjustment Addition: force Product 2 to -2, add +6 => book = +4 & FIFO batch remaining = +4
        $prod2 = Product::create([
            'name' => 'Adj Overdraft Item',
            'code' => 'PRD-B12-2',
            'sku' => 'SKU-B12-2',
            'cost_price' => 120,
            'purchase_price' => 120,
            'selling_price' => 250,
            'stock_quantity' => -2,
            'status' => 'Active',
            'is_active' => 1,
        ]);
        StockBalance::create([
            'warehouse_id' => $this->wh1->id,
            'product_id' => $prod2->id,
            'quantity' => -2.0,
        ]);

        $adjRes = $this->withToken($this->adminToken)->postJson('/api/adjustments', [
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->toDateString(),
            'type' => 'Addition',
            'reason_code' => 'Inventory Count Overage',
            'items' => [[
                'product_id' => $prod2->id,
                'product_code' => $prod2->code,
                'product_name' => $prod2->name,
                'type' => 'Addition',
                'quantity' => 6,
                'unit_cost' => 120,
            ]],
        ]);
        $adjRes->assertStatus(201);

        $bookAfterAdj = (float) StockBalance::where('warehouse_id', $this->wh1->id)->where('product_id', $prod2->id)->value('quantity');
        $batchAfterAdj = (float) InventoryBatch::where('warehouse_id', $this->wh1->id)->where('product_id', $prod2->id)->sum('remaining_quantity');
        $this->assertEqualsWithDelta(4.0, $bookAfterAdj, 0.001);
        $this->assertEqualsWithDelta(4.0, $batchAfterAdj, 0.001);
    }

    public function test_bug008_customer_shipping_income_reconciles_across_pnl_dashboard_and_telegram(): void
    {
        $today = now()->toDateString();
        $prod = Product::create([
            'name' => 'Shipping Reconciliation Shoe',
            'code' => 'PRD-B08-1',
            'sku' => 'SKU-B08-1',
            'cost_price' => 600,
            'purchase_price' => 600,
            'selling_price' => 1000,
            'stock_quantity' => 20,
            'status' => 'Active',
            'is_active' => 1,
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $prod->id, 'quantity' => 20]);
        InventoryBatch::create([
            'warehouse_id' => $this->wh1->id,
            'product_id' => $prod->id,
            'source_type' => 'opening_stock',
            'source_reference' => 'OPEN-B08',
            'initial_quantity' => 20,
            'remaining_quantity' => 20,
            'unit_cost' => 600,
            'status' => 'active',
            'received_date' => now()->subDay()->toDateTimeString(),
        ]);

        // Back-office completed sale: 10 x 1000 = 10000 product + 5000 customer shipping = 15000 grand_total; COGS = 6000
        $saleRes = $this->withToken($this->adminToken)->postJson('/api/sales', [
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => $today,
            'status' => 'Completed',
            'pos_flag' => false,
            'subtotal' => 10000,
            'shipping' => 5000,
            'grand_total' => 15000,
            'paid_amount' => 15000,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'items' => [[
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'quantity' => 10,
                'unit_price' => 1000,
                'subtotal' => 10000,
            ]],
        ])->assertStatus(201);
        $saleId = (int) $saleRes->json('data.id');

        // Partial sale return: 2 units (2000 product, COGS 1200) + 1000 shipping refund = 3000 grand_total
        $this->withToken($this->adminToken)->postJson('/api/sale-returns', [
            'sale_id' => $saleId,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => $today,
            'status' => 'Completed',
            'shipping' => 1000,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 3000,
            'items' => [[
                'product_id' => $prod->id,
                'quantity' => 2,
                'unit_price' => 1000,
            ]],
        ])->assertStatus(201);

        // Delivery expense of 3000
        Expense::create([
            'reference_no' => 'EXP-B08-DEL',
            'title' => 'Courier Fee',
            'expense_category_name' => 'Delivery',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => $today,
            'amount' => 3000,
            'paid_amount' => 3000,
            'payment_status' => 'Paid',
            'status' => 'Completed',
            'payment_type' => 'Cash',
        ]);

        // Expected GAAP Option A:
        // Gross Product Sales = 10000, Sales Return = 2000, Net Product Sales = 8000
        // Net COGS = 6000 - 1200 = 4800 => Gross Profit = 3200
        // Net Shipping Income = 5000 - 1000 = 4000
        // Expenses = 3000 => Net Profit = 3200 + 4000 - 3000 = 4200
        $plRes = $this->withToken($this->adminToken)
            ->getJson("/api/reports/profit-loss?start_date={$today}&end_date={$today}&warehouse={$this->wh1->id}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(10000.0, (float) $plRes->json('data.gross_sales'), 0.01);
        $this->assertEqualsWithDelta(8000.0, (float) $plRes->json('data.net_sales'), 0.01);
        $this->assertEqualsWithDelta(3200.0, (float) $plRes->json('data.gross_profit'), 0.01);
        $this->assertEqualsWithDelta(4000.0, (float) $plRes->json('data.shipping_income'), 0.01);
        $this->assertEqualsWithDelta(4200.0, (float) $plRes->json('data.net_profit'), 0.01);
        $this->assertEqualsWithDelta(4200.0, (float) $plRes->json('data.periods.0.net_profit'), 0.01);
        $this->assertEqualsWithDelta(4000.0, (float) $plRes->json('data.periods.0.shipping_income'), 0.01);

        $dashRes = $this->withToken($this->adminToken)
            ->getJson("/api/reports/dashboard-summary?start_date={$today}&end_date={$today}&warehouse={$this->wh1->id}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(4000.0, (float) $dashRes->json('data.shipping_income'), 0.01);
        $this->assertEqualsWithDelta(4200.0, (float) $dashRes->json('data.net_profit'), 0.01);
        $this->assertEqualsWithDelta(4200.0, (float) $dashRes->json('data.today_profit'), 0.01);

        $tgSummary = app(TelegramNotificationService::class)->buildDailyBusinessSummary($today, $this->wh1->id);
        $this->assertEqualsWithDelta(4000.0, (float) $tgSummary['summary']['shipping_income'], 0.01);
        $this->assertEqualsWithDelta(4200.0, (float) $tgSummary['summary']['net_profit'], 0.01);
    }

    public function test_bug013_cashier_audit_tracks_voids_configurable_threshold_and_masks_blind_count_risk(): void
    {
        $today = now()->toDateString();

        // Configure custom variance threshold = 40 (default was hardcoded 100)
        $this->withToken($this->adminToken)
            ->postJson('/api/settings', ['cashier_audit_variance_threshold' => '40'])
            ->assertStatus(200);

        $closedReg = CashRegister::create([
            'reference_no' => 'REG-B13-1',
            'register_name' => 'POS-1',
            'user_id' => $this->cashier->id,
            'user_name' => $this->cashier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 100.0,
            'expected_cash' => 300.0,
            'closing_cash' => 250.0,
            'cash_difference' => -50.0,
            'status' => 'closed',
            'opened_at' => "{$today} 08:00:00",
            'closed_at' => "{$today} 18:00:00",
        ]);

        // 1 active sale + 2 voided sales by Cashier Aye
        Sale::create([
            'reference_no' => 'SA-B13-ACT',
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $closedReg->id,
            'date' => "{$today} 10:00:00",
            'status' => 'Completed',
            'subtotal' => 200,
            'grand_total' => 200,
            'paid_amount' => 200,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'user_id' => $this->cashier->id,
            'user_name' => $this->cashier->name,
            'created_by' => $this->cashier->name,
        ]);
        Sale::create([
            'reference_no' => 'SA-B13-VOID1',
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => "{$today} 11:00:00",
            'status' => 'Voided',
            'subtotal' => 4000,
            'grand_total' => 4000,
            'payment_status' => 'Voided',
            'user_id' => $this->cashier->id,
            'user_name' => $this->cashier->name,
            'created_by' => $this->cashier->name,
        ]);
        Sale::create([
            'reference_no' => 'SA-B13-VOID2',
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => "{$today} 12:00:00",
            'status' => 'Voided',
            'subtotal' => 6000,
            'grand_total' => 6000,
            'payment_status' => 'Voided',
            'user_id' => $this->cashier->id,
            'user_name' => $this->cashier->name,
            'created_by' => $this->cashier->name,
        ]);

        // Admin view: sees void_count=2, void_amount=10000, variance_threshold=40, risk='critical' (|-50| > 40)
        $adminRes = $this->withToken($this->adminToken)
            ->getJson("/api/reports/cashier-audit?start_date={$today}&end_date={$today}&warehouse={$this->wh1->id}")
            ->assertStatus(200);
        $this->assertSame(2, (int) $adminRes->json('summary.total_store_voids'));
        $this->assertEqualsWithDelta(10000.0, (float) $adminRes->json('summary.total_store_void_amount'), 0.01);
        $this->assertEqualsWithDelta(40.0, (float) $adminRes->json('summary.variance_threshold'), 0.01);
        $ayeRow = collect($adminRes->json('data'))->firstWhere('cashier_name', $this->cashier->name);
        $this->assertNotNull($ayeRow);
        $this->assertSame(2, (int) $ayeRow['void_count']);
        $this->assertEqualsWithDelta(10000.0, (float) $ayeRow['void_amount'], 0.01);
        $this->assertSame('critical', $ayeRow['audit_risk_status']);

        // Blind cashier (lacks cash_register.view_expected): audit_risk_status masked (null) & ?audit_risk=critical ignored
        $blindRes = $this->withToken($this->cashierToken)
            ->getJson("/api/reports/cashier-audit?start_date={$today}&end_date={$today}&warehouse={$this->wh1->id}&audit_risk=healthy")
            ->assertStatus(200);
        $blindRow = collect($blindRes->json('data'))->firstWhere('cashier_name', $this->cashier->name);
        $this->assertNotNull($blindRow);
        $this->assertNull($blindRow['audit_risk_status']);
        $this->assertNull($blindRow['expected_cash']);
        $this->assertNull($blindRow['cash_difference']);
        $this->assertSame('All', $blindRes->json('summary.audit_risk'));
    }

    public function test_bug010_credit_limit_zero_offline_credit_block_walkin_immutability_and_unpaid_walkin_return(): void
    {
        $prod = Product::create([
            'name' => 'Credit Rule Bottle',
            'code' => 'PRD-B10-1',
            'sku' => 'SKU-B10-1',
            'cost_price' => 500,
            'purchase_price' => 500,
            'selling_price' => 1000,
            'stock_quantity' => 50,
            'status' => 'Active',
            'is_active' => 1,
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $prod->id, 'quantity' => 50]);

        $cashOnlyCust = Customer::create([
            'name' => 'Cash Only Buyer',
            'phone' => '09111222333',
            'status' => 'Active',
            'credit_limit' => 0.0,
        ]);
        $unlimitedCust = Customer::create([
            'name' => 'VIP Unlimited Buyer',
            'phone' => '09444555666',
            'status' => 'Active',
            'credit_limit' => null,
        ]);
        $walkInCust = Customer::create([
            'customer_id' => 'walk-in-customer',
            'name' => 'Walk-in Customer',
            'status' => 'Active',
        ]);

        // 1. credit_limit = 0 MUST reject Unpaid credit sale (422)
        $this->withToken($this->adminToken)->postJson('/api/sales', [
            'customer_id' => $cashOnlyCust->id,
            'customer_name' => $cashOnlyCust->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->toDateString(),
            'status' => 'Completed',
            'pos_flag' => false,
            'subtotal' => 1000,
            'grand_total' => 1000,
            'payment_status' => 'Unpaid',
            'paid_amount' => 0,
            'items' => [['product_id' => $prod->id, 'product_code' => $prod->code, 'product_name' => $prod->name, 'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000]],
        ])->assertStatus(422);

        // 2. credit_limit = 0 MUST also reject Quotation convert-to-sale as Unpaid (422)
        $quo = Quotation::create([
            'reference_no' => 'QUO-B10-ZERO',
            'customer_id' => $cashOnlyCust->id,
            'customer_name' => $cashOnlyCust->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->toDateString(),
            'status' => 'Pending',
            'subtotal' => 1000,
            'grand_total' => 1000,
        ]);
        QuotationItem::create([
            'quotation_id' => $quo->id,
            'product_id' => $prod->id,
            'product_code' => $prod->code,
            'product_name' => $prod->name,
            'quantity' => 1,
            'base_quantity' => 1,
            'unit_price' => 1000,
            'subtotal' => 1000,
        ]);
        $this->withToken($this->adminToken)->postJson("/api/quotations/{$quo->id}/convert-to-sale", [
            'payment_status' => 'Unpaid',
            'paid_amount' => 0,
        ])->assertStatus(422);

        // 3. credit_limit = null grants unlimited credit online (201)
        $this->withToken($this->adminToken)->postJson('/api/sales', [
            'customer_id' => $unlimitedCust->id,
            'customer_name' => $unlimitedCust->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->toDateString(),
            'status' => 'Completed',
            'pos_flag' => false,
            'subtotal' => 1000,
            'grand_total' => 1000,
            'payment_status' => 'Unpaid',
            'paid_amount' => 0,
            'items' => [['product_id' => $prod->id, 'product_code' => $prod->code, 'product_name' => $prod->name, 'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000]],
        ])->assertStatus(201);

        // 4. Offline POS credit sale via bulk-sync MUST be rejected even for unlimited customer
        $bulkRes = $this->withToken($this->adminToken)->postJson('/api/sales/bulk-sync', [
            'sales' => [[
                'idempotency_key' => 'offline-credit-block-1',
                'reference_no' => 'POS-OFF-CRED-1',
                'customer_id' => $unlimitedCust->id,
                'customer_name' => $unlimitedCust->name,
                'warehouse_id' => $this->wh1->id,
                'warehouse_name' => $this->wh1->name,
                'date' => now()->format('Y-m-d H:i:s'),
                'status' => 'Completed',
                'subtotal' => 1000,
                'grand_total' => 1000,
                'payment_status' => 'Unpaid',
                'paid_amount' => 0,
                'items' => [['product_id' => $prod->id, 'product_code' => $prod->code, 'product_name' => $prod->name, 'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000]],
            ]],
        ])->assertStatus(200);
        $this->assertSame(0, (int) $bulkRes->json('synced_count'));
        $this->assertSame(1, (int) $bulkRes->json('failed_count'));

        // 5. Walk-in Customer is immutable: cannot rename, deactivate, toggle status, or delete
        $this->withToken($this->adminToken)->putJson("/api/customers/{$walkInCust->id}", ['name' => 'Renamed VIP'])->assertStatus(422);
        $this->withToken($this->adminToken)->putJson("/api/customers/{$walkInCust->id}", ['status' => 'Inactive'])->assertStatus(422);
        $this->withToken($this->adminToken)->patchJson("/api/customers/{$walkInCust->id}/toggle-status")->assertStatus(422);
        $this->withToken($this->adminToken)->deleteJson("/api/customers/{$walkInCust->id}")->assertStatus(422);

        // 6. Walk-in Sale Return cannot be Unpaid or Partial (422)
        $walkInSale = $this->withToken($this->adminToken)->postJson('/api/sales', [
            'customer_id' => $walkInCust->id,
            'customer_name' => $walkInCust->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->toDateString(),
            'status' => 'Completed',
            'pos_flag' => false,
            'subtotal' => 2000,
            'grand_total' => 2000,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 2000,
            'items' => [['product_id' => $prod->id, 'product_code' => $prod->code, 'product_name' => $prod->name, 'quantity' => 2, 'unit_price' => 1000, 'subtotal' => 2000]],
        ])->assertStatus(201);

        $this->withToken($this->adminToken)->postJson('/api/sale-returns', [
            'sale_id' => $walkInSale->json('data.id'),
            'customer_id' => $walkInCust->id,
            'customer_name' => $walkInCust->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->toDateString(),
            'status' => 'Completed',
            'payment_status' => 'Unpaid',
            'paid_amount' => 0,
            'items' => [['product_id' => $prod->id, 'quantity' => 1, 'unit_price' => 1000]],
        ])->assertStatus(422);
    }

    public function test_bug009_closed_shift_non_cash_lock_open_register_enforcement_purchase_sync_and_backoffice_void_audit(): void
    {
        $prod = Product::create([
            'name' => 'Register Guard Item',
            'code' => 'PRD-B09-1',
            'sku' => 'SKU-B09-1',
            'cost_price' => 1000,
            'purchase_price' => 1000,
            'selling_price' => 2500,
            'stock_quantity' => 50,
            'status' => 'Active',
            'is_active' => 1,
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $prod->id, 'quantity' => 50]);

        // 1. Backend open-register enforcement: POS checkout with NO open shift MUST return 422
        $this->withToken($this->cashierToken)->postJson('/api/sales', [
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->toDateString(),
            'status' => 'Completed',
            'pos_flag' => true,
            'subtotal' => 2500,
            'grand_total' => 2500,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 2500,
            'items' => [['product_id' => $prod->id, 'product_code' => $prod->code, 'product_name' => $prod->name, 'quantity' => 1, 'unit_price' => 2500, 'subtotal' => 2500]],
        ])->assertStatus(422);

        // Open Shift #1 for Cashier Aye
        $openRes = $this->withToken($this->cashierToken)->postJson('/api/cash-register/open', [
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 10000,
        ]);
        $this->assertContains($openRes->getStatusCode(), [200, 201]);
        $shift1Id = (int) $openRes->json('register.id');

        // Record KBZPay (non-cash) POS sale on Shift #1
        $kbzSaleRes = $this->withToken($this->cashierToken)->postJson('/api/sales', [
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $shift1Id,
            'date' => now()->toDateString(),
            'status' => 'Completed',
            'pos_flag' => true,
            'subtotal' => 2500,
            'grand_total' => 2500,
            'payment_status' => 'Paid',
            'payment_type' => 'KBZPay',
            'paid_amount' => 2500,
            'payments' => [[
                'payment_type' => 'KBZPay',
                'amount' => 2500,
                'received_amount' => 2500,
                'cash_register_id' => $shift1Id,
            ]],
            'items' => [['product_id' => $prod->id, 'product_code' => $prod->code, 'product_name' => $prod->name, 'quantity' => 1, 'unit_price' => 2500, 'subtotal' => 2500]],
        ])->assertStatus(201);
        $kbzSaleId = (int) $kbzSaleRes->json('data.id');
        $kbzPayId = (int) SalePayment::where('sale_id', $kbzSaleId)->value('id');

        // Close Shift #1
        $this->withToken($this->cashierToken)->postJson("/api/cash-register/close/{$shift1Id}", [
            'closing_cash' => 10000,
        ])->assertStatus(200);

        // 2. Closed-shift non-cash lock: deletePayment, update tender, and voidSale MUST ALL fail (422)
        $this->withToken($this->adminToken)
            ->deleteJson("/api/sales/{$kbzSaleId}/payments/{$kbzPayId}")
            ->assertStatus(422);

        $this->withToken($this->adminToken)
            ->putJson("/api/sales/{$kbzSaleId}", [
                'payment_type' => 'WavePay',
                'payments' => [[
                    'payment_type' => 'WavePay',
                    'amount' => 2500,
                    'cash_register_id' => $shift1Id,
                ]],
            ])
            ->assertStatus(422);

        $this->withToken($this->adminToken)
            ->postJson("/api/sales/{$kbzSaleId}/void", ['reason' => 'Trying to mutate closed digital shift'])
            ->assertStatus(422);

        // 3. Cash Purchase & Cash PR expected_cash DB sync on Open Shift #2
        $open2Res = $this->withToken($this->adminToken)->postJson('/api/cash-register/open', [
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 100000,
        ]);
        $this->assertContains($open2Res->getStatusCode(), [200, 201]);
        $shift2Id = (int) $open2Res->json('register.id');

        $supplier = Supplier::create(['name' => 'Cash Register Supplier', 'phone' => '09111000222', 'status' => 'Active']);

        $poRes = $this->withToken($this->adminToken)->postJson('/api/purchases', [
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $shift2Id,
            'date' => now()->toDateString(),
            'status' => 'Received',
            'subtotal' => 30000,
            'grand_total' => 30000,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 30000,
            'items' => [[
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'quantity' => 30,
                'unit_cost' => 1000,
                'subtotal' => 30000,
            ]],
        ])->assertStatus(201);

        // DB expected_cash decremented immediately: 100,000 - 30,000 = 70,000
        $this->assertEqualsWithDelta(70000.0, (float) CashRegister::find($shift2Id)->expected_cash, 0.01);

        $this->withToken($this->adminToken)->postJson('/api/purchase-returns', [
            'purchase_reference_no' => $poRes->json('data.reference_no'),
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $shift2Id,
            'date' => now()->toDateString(),
            'status' => 'Completed',
            'subtotal' => 10000,
            'grand_total' => 10000,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 10000,
            'items' => [[
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'quantity' => 10,
                'unit_cost' => 1000,
                'subtotal' => 10000,
            ]],
        ])->assertStatus(201);

        // DB expected_cash incremented immediately: 70,000 + 10,000 = 80,000
        $this->assertEqualsWithDelta(80000.0, (float) CashRegister::find($shift2Id)->expected_cash, 0.01);

        // 4. Back-office cash sale (cash_register_id = null) void MUST create void_refund audit row & match details expected_cash
        $boSale = Sale::create([
            'reference_no' => 'SA-B09-BO',
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => null,
            'date' => now()->toDateTimeString(),
            'status' => 'Completed',
            'pos_flag' => false,
            'subtotal' => 5000,
            'grand_total' => 5000,
            'paid_amount' => 5000,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'user_id' => $this->admin->id,
            'user_name' => $this->admin->name,
        ]);
        SalePayment::create([
            'sale_id' => $boSale->id,
            'cash_register_id' => null,
            'reference_no' => 'PAY-BO-B09',
            'payment_date' => now()->toDateTimeString(),
            'payment_type' => 'Cash',
            'amount' => 5000,
            'received_amount' => 5000,
        ]);

        $this->withToken($this->adminToken)
            ->postJson("/api/sales/{$boSale->id}/void", ['reason' => 'Back-office refund audit test'])
            ->assertStatus(200);

        $this->assertTrue(
            CashRegisterTransaction::where('cash_register_id', $shift2Id)
                ->where('type', 'void_refund')
                ->where('amount', 5000)
                ->exists()
        );
        $this->assertEqualsWithDelta(75000.0, (float) CashRegister::find($shift2Id)->expected_cash, 0.01);

        $detailsRes = $this->withToken($this->adminToken)
            ->getJson("/api/cash-register/details/{$shift2Id}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(75000.0, (float) $detailsRes->json('register.expected_cash'), 0.01);
    }

    public function test_bug007_late_offline_reconciliation_list_and_resolve_workflow(): void
    {
        $prod = Product::create([
            'name' => 'Late Sync Coffee',
            'code' => 'PRD-B07-1',
            'sku' => 'SKU-B07-1',
            'cost_price' => 500,
            'purchase_price' => 500,
            'selling_price' => 1500,
            'stock_quantity' => 20,
            'status' => 'Active',
            'is_active' => 1,
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $prod->id, 'quantity' => 20]);

        $closedShift = CashRegister::create([
            'reference_no' => 'REG-B07-CLOSED',
            'register_name' => 'POS-1',
            'user_id' => $this->cashier->id,
            'user_name' => $this->cashier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 5000,
            'expected_cash' => 5000,
            'closing_cash' => 5000,
            'cash_difference' => 0,
            'status' => 'closed',
            'opened_at' => now()->subHours(5)->toDateTimeString(),
            'closed_at' => now()->subHour()->toDateTimeString(),
        ]);

        // Sync late offline cash sale targeting already-closed shift
        $syncRes = $this->withToken($this->cashierToken)->postJson('/api/sales/bulk-sync', [
            'sales' => [[
                'idempotency_key' => 'late-off-recon-007',
                'reference_no' => 'POS-LATE-007',
                'customer_name' => 'Walk-in Customer',
                'warehouse_id' => $this->wh1->id,
                'warehouse_name' => $this->wh1->name,
                'cash_register_id' => $closedShift->id,
                'date' => now()->subHours(2)->format('Y-m-d H:i:s'),
                'status' => 'Completed',
                'subtotal' => 1500,
                'grand_total' => 1500,
                'payment_status' => 'Paid',
                'payment_type' => 'Cash',
                'paid_amount' => 1500,
                'items' => [['product_id' => $prod->id, 'product_code' => $prod->code, 'product_name' => $prod->name, 'quantity' => 1, 'unit_price' => 1500, 'subtotal' => 1500]],
            ]],
        ])->assertStatus(200);
        $this->assertSame(1, (int) $syncRes->json('synced_count'));

        // List pending_review late reconciliations
        $listRes = $this->withToken($this->adminToken)
            ->getJson('/api/cash-register/late-reconciliations?status=pending_review')
            ->assertStatus(200);
        $records = $listRes->json('data');
        $this->assertCount(1, $records);
        $recId = (int) $records[0]['id'];
        $this->assertSame('pending_review', $records[0]['status']);

        // Resolve via POST /api/cash-register/late-reconciliations/{id}/resolve
        $resolveRes = $this->withToken($this->adminToken)
            ->postJson("/api/cash-register/late-reconciliations/{$recId}/resolve", [
                'resolution_action' => 'deposited_to_safe',
                'notes' => 'Cash counted and deposited to store safe',
            ])
            ->assertStatus(200);
        $this->assertSame('reconciled', $resolveRes->json('data.status'));
        $this->assertSame('deposited_to_safe', $resolveRes->json('data.resolution_action'));
        $this->assertSame($this->admin->name, $resolveRes->json('data.resolved_by_name'));

        // Re-resolving already settled record MUST return 422
        $this->withToken($this->adminToken)
            ->postJson("/api/cash-register/late-reconciliations/{$recId}/resolve", [
                'resolution_action' => 'acknowledged',
            ])
            ->assertStatus(422);
    }
}
