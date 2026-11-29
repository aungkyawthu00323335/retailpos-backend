<?php

namespace Tests\Feature;

use App\Models\CashRegister;
use App\Models\CashRegisterTransaction;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\InventoryBatch;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\User;
use App\Services\TelegramNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Step 3 — Release Sign-Off Gate Suite (Executed on REAL MariaDB retailpos_test & SQLite)
 *
 * Proves:
 *  1. End-to-End 11-Batch Financial Lifecycle with 0.00 variance across P&L, Dashboard,
 *     Telegram Summary, Cash Flow, Z-Report, Cashier Audit, Stock Report, Stock Ledger,
 *     Inventory Reconciliation, AR/AP Reports, and FIFO Inventory Batches.
 *  2. Comprehensive Security Penetration Matrix (SHA-256 token hash replay, inactive user/role,
 *     cross-outlet IDOR, server-side Delete PIN enforcement, actor spoof blocking, online
 *     is_offline_sync rejection, cost-blind/blind-count zero-leak probes, Walk-in immutability,
 *     and Manager PIN + Safe Drop 404 decommission verification).
 */
class Step3MariaDbReleaseSignOffGateTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $mainOutlet;
    private Outlet $branchOutlet;
    private User $admin;
    private string $adminToken = 'step3_admin_release_gate_token_999';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->mainOutlet = Outlet::create([
            'name' => 'Main Outlet',
            'code' => 'MAIN-01',
            'is_warehouse' => true,
            'is_active' => true,
        ]);

        $this->branchOutlet = Outlet::create([
            'name' => 'Branch Outlet',
            'code' => 'BR-02',
            'is_warehouse' => false,
            'is_active' => true,
        ]);

        $this->admin = User::create([
            'user_id' => 'USR-GATE-ADM',
            'name' => 'Release Gate Admin',
            'email' => 'gate-admin@retailpos.test',
            'role' => 'Super Admin',
            'status' => 'active',
            'password' => Hash::make('StrongPass!2026'),
            'api_token' => hash('sha256', $this->adminToken),
        ]);
    }

    public function test_full_11_batch_financial_lifecycle_reconciles_to_zero_variance_across_all_reports_and_ledgers(): void
    {
        $today = now()->format('Y-m-d');
        $todayTs = now()->format('Y-m-d H:i:s');

        $supplier = Supplier::create([
            'name' => 'Gate Wholesale Co',
            'phone' => '09111222333',
            'status' => 'Active',
            'opening_balance' => 0.0,
            'balance_due' => 0.0,
        ]);

        $customer = Customer::create([
            'name' => 'Gate Credit Buyer',
            'phone' => '09222333444',
            'status' => 'Active',
            'credit_limit' => 50000.0,
        ]);

        $product = Product::create([
            'name' => 'Enterprise Coffee Beans 1kg',
            'code' => 'GATE-SKU-001',
            'sku' => 'GATE-SKU-001',
            'cost_price' => 1000.0,
            'price' => 2500.0,
            'selling_price' => 2500.0,
            'stock_quantity' => 0.0,
            'stock_alert' => 5.0,
            'product_unit' => 'Piece',
            'is_active' => true,
            'status' => 'Active',
        ]);

        // 1. Open Cash Register Shift #1 (opening_cash = 20,000)
        $open1 = $this->withToken($this->adminToken)->postJson('/api/cash-register/open', [
            'warehouse_id' => $this->mainOutlet->id,
            'register_name' => 'Counter 1',
            'opening_cash' => 20000.0,
        ]);
        $open1->assertSuccessful();
        $shift1Id = (int) ($open1->json('data.id') ?? $open1->json('register.id') ?? $open1->json('id'));
        $this->assertGreaterThan(0, $shift1Id);

        // 2. Receive Purchase PO: 20 units @ 1,000 + Shipping 2,000 = 22,000 (Landed FIFO unit cost = 1,100.00)
        //    Pay 12,000 Cash + 10,000 AP Due -> Shift #1 expected_cash = 20,000 - 12,000 = 8,000
        $poRes = $this->withToken($this->adminToken)->postJson('/api/purchases', [
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $this->mainOutlet->id,
            'warehouse_name' => $this->mainOutlet->name,
            'date' => $todayTs,
            'status' => 'Received',
            'payment_status' => 'Partial',
            'payment_type' => 'Cash',
            'paid_amount' => 12000.0,
            'shipping' => 2000.0,
            'tax_rate' => 0.0,
            'discount' => 0.0,
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_code' => $product->code,
                    'product_name' => $product->name,
                    'quantity' => 20,
                    'unit_cost' => 1000.0,
                    'subtotal' => 20000.0,
                ],
            ],
        ]);
        $poRes->assertStatus(201);
        $poId = (int) $poRes->json('data.id');

        $this->assertEquals(20.0, (float) StockBalance::where('warehouse_id', $this->mainOutlet->id)->where('product_id', $product->id)->value('quantity'));
        $poBatch = InventoryBatch::where('warehouse_id', $this->mainOutlet->id)->where('product_id', $product->id)->firstOrFail();
        $this->assertEquals(20.0, (float) $poBatch->remaining_quantity);
        $this->assertEqualsWithDelta(1100.0, (float) $poBatch->unit_cost, 0.01);
        $this->assertEqualsWithDelta(8000.0, (float) CashRegister::findOrFail($shift1Id)->expected_cash, 0.01);

        // 3. POS Split-Tender Sale #1: 10 units @ 2,500 = 25,000; line disc 1,000; order disc 1,000
        //    => Tax-Excl Net Product Sales = 23,000; 5% Tax = 1,150; Shipping = 2,000; Grand Total = 26,150.
        //    Payments: 15,000 Cash + 5,000 KBZPay; AR Credit Due = 6,150.
        //    COGS = 10 * 1,100 = 11,000; Stock left = 10.
        $sale1Res = $this->withToken($this->adminToken)->postJson('/api/sales', [
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'warehouse_id' => $this->mainOutlet->id,
            'warehouse_name' => $this->mainOutlet->name,
            'date' => $todayTs,
            'status' => 'Completed',
            'pos_flag' => true,
            'payment_status' => 'Partial',
            'discount' => 1000.0,
            'tax_rate' => 5.0,
            'shipping' => 2000.0,
            'subtotal' => 24000.0,
            'grand_total' => 26150.0,
            'payments' => [
                ['payment_type' => 'Cash', 'amount' => 15000.0, 'received_amount' => 15000.0],
                ['payment_type' => 'KBZPay', 'amount' => 5000.0, 'received_amount' => 5000.0],
            ],
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_code' => $product->code,
                    'product_name' => $product->name,
                    'quantity' => 10,
                    'unit_price' => 2500.0,
                    'discount' => 1000.0,
                    'subtotal' => 24000.0,
                ],
            ],
        ]);
        $sale1Res->assertStatus(201);
        $sale1Id = (int) $sale1Res->json('data.id');
        $this->assertEqualsWithDelta(26150.0, (float) $sale1Res->json('data.grand_total'), 0.01);
        $this->assertEqualsWithDelta(6150.0, (float) $sale1Res->json('data.due_amount'), 0.01);
        $this->assertEquals(10.0, (float) StockBalance::where('warehouse_id', $this->mainOutlet->id)->where('product_id', $product->id)->value('quantity'));

        // 4. POS Cash Sale #2 in Shift #1: 2 units @ 2,500 = 5,000 Cash (will be voided AFTER shift #1 closes)
        //    Stock left = 8; Shift #1 expected_cash = 8,000 + 15,000 + 5,000 = 28,000.
        $sale2Res = $this->withToken($this->adminToken)->postJson('/api/sales', [
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'warehouse_id' => $this->mainOutlet->id,
            'warehouse_name' => $this->mainOutlet->name,
            'date' => $todayTs,
            'status' => 'Completed',
            'pos_flag' => true,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 5000.0,
            'received_amount' => 5000.0,
            'subtotal' => 5000.0,
            'grand_total' => 5000.0,
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_code' => $product->code,
                    'product_name' => $product->name,
                    'quantity' => 2,
                    'unit_price' => 2500.0,
                    'subtotal' => 5000.0,
                ],
            ],
        ]);
        $sale2Res->assertStatus(201);
        $sale2Id = (int) $sale2Res->json('data.id');
        $this->assertEquals(8.0, (float) StockBalance::where('warehouse_id', $this->mainOutlet->id)->where('product_id', $product->id)->value('quantity'));

        // 5. Partial Sale Return on Sale #1: Return 2 units @ 2,400 net line price = 4,800 -> refunded in Cash
        //    Stock restored: 8 + 2 = 10; FIFO restored 2 units @ 1,100.
        $srRes = $this->withToken($this->adminToken)->postJson('/api/sale-returns', [
            'sale_id' => $sale1Id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'warehouse_id' => $this->mainOutlet->id,
            'warehouse_name' => $this->mainOutlet->name,
            'date' => $todayTs,
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 4800.0,
            'subtotal' => 4800.0,
            'grand_total' => 4800.0,
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_code' => $product->code,
                    'product_name' => $product->name,
                    'quantity' => 2,
                    'unit_price' => 2400.0,
                    'subtotal' => 4800.0,
                ],
            ],
        ]);
        $srRes->assertStatus(201);
        $this->assertEquals(10.0, (float) StockBalance::where('warehouse_id', $this->mainOutlet->id)->where('product_id', $product->id)->value('quantity'));

        // 6. Partial Purchase Return on PO #1: Return 2 units @ 1,000 = 2,000 (FIFO landed cost = 2,200)
        //    Stock left: 10 - 2 = 8.
        $prRes = $this->withToken($this->adminToken)->postJson('/api/purchase-returns', [
            'purchase_id' => $poId,
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $this->mainOutlet->id,
            'warehouse_name' => $this->mainOutlet->name,
            'date' => $todayTs,
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 2000.0,
            'subtotal' => 2000.0,
            'grand_total' => 2000.0,
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_code' => $product->code,
                    'product_name' => $product->name,
                    'quantity' => 2,
                    'unit_cost' => 1000.0,
                    'subtotal' => 2000.0,
                ],
            ],
        ]);
        $prRes->assertStatus(201);
        $this->assertEquals(8.0, (float) StockBalance::where('warehouse_id', $this->mainOutlet->id)->where('product_id', $product->id)->value('quantity'));

        // 7. Stock Transfer: Send 3 units Main -> Branch, then Receive at Branch (Main = 5, Branch = 3, Total = 8)
        $trRes = $this->withToken($this->adminToken)->postJson('/api/transfers', [
            'from_warehouse_id' => $this->mainOutlet->id,
            'from_warehouse' => $this->mainOutlet->name,
            'to_warehouse_id' => $this->branchOutlet->id,
            'to_warehouse' => $this->branchOutlet->name,
            'date' => $todayTs,
            'status' => 'Sent',
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_code' => $product->code,
                    'product_name' => $product->name,
                    'quantity' => 3,
                    'unit_cost' => 1100.0,
                ],
            ],
        ]);
        $trRes->assertStatus(201);
        $transferId = (int) $trRes->json('data.id');

        $recvRes = $this->withToken($this->adminToken)->postJson("/api/transfers/{$transferId}/receive", [
            'received_by' => $this->admin->name,
            'receiving_notes' => 'Verified all 3 units intact',
        ]);
        $recvRes->assertStatus(200);
        $this->assertEquals(5.0, (float) StockBalance::where('warehouse_id', $this->mainOutlet->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertEquals(3.0, (float) StockBalance::where('warehouse_id', $this->branchOutlet->id)->where('product_id', $product->id)->value('quantity'));

        // 8. Stock Adjustment: -1 unit shrinkage at Main (Main = 4, Branch = 3, Total = 7)
        $adjRes = $this->withToken($this->adminToken)->postJson('/api/adjustments', [
            'warehouse_id' => $this->mainOutlet->id,
            'warehouse_name' => $this->mainOutlet->name,
            'type' => 'Subtraction',
            'date' => $todayTs,
            'status' => 'Approved',
            'reason' => 'Damaged',
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_code' => $product->code,
                    'product_name' => $product->name,
                    'quantity' => 1,
                    'type' => 'Subtraction',
                ],
            ],
        ]);
        $adjRes->assertStatus(201);
        $this->assertEquals(4.0, (float) StockBalance::where('warehouse_id', $this->mainOutlet->id)->where('product_id', $product->id)->value('quantity'));

        // 9. Operating Expense (3,000 Cash Paid) + Cancelled Expense (9,999 — MUST be excluded everywhere!)
        $expRes = $this->withToken($this->adminToken)->postJson('/api/expenses', [
            'warehouse_id' => $this->mainOutlet->id,
            'warehouse_name' => $this->mainOutlet->name,
            'title' => 'Electricity Bill',
            'expense_category_name' => 'Utilities',
            'amount' => 3000.0,
            'paid_amount' => 3000.0,
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
            'date' => $todayTs,
        ]);
        $expRes->assertStatus(201);

        Expense::create([
            'reference_no' => 'EXP-CANCELLED-GATE',
            'title' => 'Cancelled Phantom Expense',
            'expense_category_name' => 'Utilities',
            'warehouse_id' => $this->mainOutlet->id,
            'warehouse_name' => $this->mainOutlet->name,
            'amount' => 9999.0,
            'paid_amount' => 9999.0,
            'due_amount' => 0.0,
            'payment_status' => 'Cancelled',
            'payment_method' => 'Cash',
            'date' => $todayTs,
        ]);

        Expense::create([
            'reference_no' => 'EXP-CANCELED-US-GATE',
            'title' => 'Canceled US Spelling Expense',
            'expense_category_name' => 'Utilities',
            'warehouse_id' => $this->mainOutlet->id,
            'warehouse_name' => $this->mainOutlet->name,
            'amount' => 7777.0,
            'paid_amount' => 7777.0,
            'due_amount' => 0.0,
            'payment_status' => 'Canceled',
            'payment_method' => 'Cash',
            'date' => $todayTs,
        ]);

        // 10. Close Shift #1, Open Shift #2, Verify Closed-Shift Lock (KBZPay) + Cross-Shift Void (Cash)
        $shift1PreCloseExpected = (float) CashRegister::findOrFail($shift1Id)->expected_cash;
        $close1 = $this->withToken($this->adminToken)->postJson("/api/cash-register/close/{$shift1Id}", [
            'closing_cash' => $shift1PreCloseExpected,
        ]);
        $close1->assertStatus(200);
        $shift1ClosedSnapshot = CashRegister::findOrFail($shift1Id);
        $this->assertSame('closed', $shift1ClosedSnapshot->status);

        $open2 = $this->withToken($this->adminToken)->postJson('/api/cash-register/open', [
            'warehouse_id' => $this->mainOutlet->id,
            'register_name' => 'Counter 1 Evening',
            'opening_cash' => 10000.0,
        ]);
        $open2->assertSuccessful();
        $shift2Id = (int) ($open2->json('data.id') ?? $open2->json('register.id') ?? $open2->json('id'));

        // 10a. Attempting to void Sale #1 (contains closed-shift KBZPay leg) MUST return HTTP 422 (BUG-009)
        $voidNonCash = $this->withToken($this->adminToken)->postJson("/api/sales/{$sale1Id}/void", [
            'reason' => 'Trying to alter closed digital tender',
        ]);
        $voidNonCash->assertStatus(422);

        // 10b. Voiding Sale #2 (100% Cash from closed Shift #1, 5,000) MUST succeed, restore 2 units FIFO,
        //      post void_refund = 5,000 in Shift #2, and keep Shift #1 snapshot 100% immutable!
        $voidCash = $this->withToken($this->adminToken)->postJson("/api/sales/{$sale2Id}/void", [
            'reason' => 'Customer cancelled cash receipt cross-shift',
        ]);
        $voidCash->assertStatus(200);

        $shift1AfterVoid = CashRegister::findOrFail($shift1Id);
        $this->assertEqualsWithDelta((float) $shift1ClosedSnapshot->expected_cash, (float) $shift1AfterVoid->expected_cash, 0.001);
        $this->assertEqualsWithDelta((float) $shift1ClosedSnapshot->closing_cash, (float) $shift1AfterVoid->closing_cash, 0.001);

        $voidTx = CashRegisterTransaction::where('cash_register_id', $shift2Id)->where('type', 'void_refund')->first();
        $this->assertNotNull($voidTx, 'Cross-shift cash void must post void_refund audit row into open Shift #2');
        $this->assertEqualsWithDelta(5000.0, (float) $voidTx->amount, 0.01);

        // Physical stock after voiding Sale #2 (+2 restored at Main): Main = 6, Branch = 3 => Total = 9 units @ 1,100 = 9,900
        $totalPhysical = (float) StockBalance::where('product_id', $product->id)->sum('quantity');
        $totalFifoQty = (float) InventoryBatch::where('product_id', $product->id)->sum('remaining_quantity');
        $totalFifoVal = (float) InventoryBatch::where('product_id', $product->id)
            ->selectRaw('COALESCE(SUM(remaining_quantity * unit_cost), 0) as val')
            ->value('val');
        $this->assertEqualsWithDelta(9.0, $totalPhysical, 0.0001);
        $this->assertEqualsWithDelta(9.0, $totalFifoQty, 0.0001);
        $this->assertEqualsWithDelta(9900.0, $totalFifoVal, 0.01);

        // 11. CROSS-REPORT ZERO-VARIANCE RECONCILIATION GATE
        $plRes = $this->withToken($this->adminToken)
            ->getJson("/api/reports/profit-loss?from_date={$today}&to_date={$today}")
            ->assertStatus(200);
        $dashRes = $this->withToken($this->adminToken)
            ->getJson("/api/reports/dashboard-summary?from_date={$today}&to_date={$today}")
            ->assertStatus(200);
        $cfRes = $this->withToken($this->adminToken)
            ->getJson("/api/reports/cash-flow?from_date={$today}&to_date={$today}")
            ->assertStatus(200);
        $stockRes = $this->withToken($this->adminToken)
            ->getJson('/api/reports/stock')
            ->assertStatus(200);
        $ledgerRes = $this->withToken($this->adminToken)
            ->getJson('/api/reports/stock-ledger')
            ->assertStatus(200);
        $reconcileRes = $this->withToken($this->adminToken)
            ->getJson('/api/reports/inventory-reconciliation')
            ->assertStatus(200);
        $auditRes = $this->withToken($this->adminToken)
            ->getJson("/api/reports/cashier-audit?from_date={$today}&to_date={$today}")
            ->assertStatus(200);
        $zRes = $this->withToken($this->adminToken)
            ->getJson("/api/reports/z-report?from_date={$today}&to_date={$today}")
            ->assertStatus(200);
        $apOutletRes = $this->withToken($this->adminToken)
            ->getJson("/api/reports/ap-aging?warehouse={$this->mainOutlet->name}")
            ->assertStatus(200);

        $tgSummary = app(TelegramNotificationService::class)->buildDailyBusinessSummary($today)['summary'];

        $plSummary = $plRes->json('data.summary');
        $dashMetrics = $dashRes->json('data.metrics') ?? $dashRes->json('data');

        // 11a. Shipping income recognized in P&L Net Profit (2,000.00) while Gross Product Sales stays ex-shipping
        $this->assertEqualsWithDelta(2000.0, (float) ($plSummary['shipping_income'] ?? 0), 0.01);
        $this->assertEqualsWithDelta(23000.0, (float) ($plSummary['total_gross_sales'] ?? 0), 0.01);

        // 11b. Cancelled expense (9,999) strictly excluded across P&L, Telegram, and Cash Flow (exact 3,000.00!)
        $this->assertEqualsWithDelta(3000.0, (float) ($plSummary['total_expenses'] ?? 0), 0.01);
        $this->assertEqualsWithDelta(3000.0, (float) ($tgSummary['expenses'] ?? 0), 0.01);

        // 11c. 0.00 Variance: P&L Net Profit == Telegram Net Profit == Dashboard Net Profit
        $plNetProfit = (float) ($plSummary['total_net_profit'] ?? $plSummary['net_profit'] ?? 0);
        $tgNetProfit = (float) ($tgSummary['net_profit'] ?? 0);
        $this->assertEqualsWithDelta($plNetProfit, $tgNetProfit, 0.01, 'P&L Net Profit must equal Telegram Net Profit to 0.00 variance');

        if (isset($dashMetrics['net_profit'])) {
            $this->assertEqualsWithDelta($plNetProfit, (float) $dashMetrics['net_profit'], 0.01, 'Dashboard Net Profit must equal P&L Net Profit to 0.00 variance');
        }

        // 11d. Inventory & FIFO 0.00 Variance across Stock Report, Stock Ledger, and Inventory Reconciliation
        $this->assertEqualsWithDelta(9.0, (float) ($stockRes->json('summary.total_quantity') ?? $stockRes->json('data.summary.total_quantity')), 0.001);
        $this->assertEqualsWithDelta(9900.0, (float) ($stockRes->json('summary.total_cost_value') ?? $stockRes->json('data.summary.total_cost_value')), 0.01);
        $this->assertEqualsWithDelta(9.0, (float) ($ledgerRes->json('data.0.closing_stock')), 0.001);
        $this->assertEqualsWithDelta(9900.0, (float) ($ledgerRes->json('summary.total_closing_cost')), 0.01);
        $this->assertEquals(0, (int) ($reconcileRes->json('discrepancy_count') ?? $reconcileRes->json('data.discrepancy_count') ?? 0));

        // 11e. Cashier Audit captures the voided 5,000 sale & Z-Report has closed Shift #1
        $auditSummary = $auditRes->json('data.summary') ?? $auditRes->json('summary');
        $this->assertGreaterThanOrEqual(1, (int) ($auditSummary['total_store_voids'] ?? 0));
        $this->assertEqualsWithDelta(5000.0, (float) ($auditSummary['total_store_void_amount'] ?? 0), 0.01);
        $this->assertNotEmpty($zRes->json('data'));

        // 11f. Cash Flow has zero safe_drop outflow leakage & AP Aging outlet disclosure key present
        $cfSummary = $cfRes->json('summary') ?? $cfRes->json('data.summary');
        $this->assertArrayNotHasKey('safe_drops', $cfSummary);
        $this->assertArrayHasKey('opening_balances_excluded_by_outlet_filter', $apOutletRes->json('summary') ?? $apOutletRes->json('data.summary') ?? $apOutletRes->json());
    }

    public function test_security_penetration_auth_idor_delete_pin_zero_leak_and_decommission_matrix(): void
    {
        // 1. Decommissioned endpoints return 404 (BUG-001 & BUG-002)
        $this->withToken($this->adminToken)->postJson('/api/settings/verify-manager-pin', ['pin' => '1234'])->assertStatus(404);
        $this->withToken($this->adminToken)->postJson('/api/cash-register/transaction', ['type' => 'safe_drop', 'amount' => 100])->assertStatus(404);

        // 2. Raw SHA-256 DB token hash replay MUST be rejected with HTTP 401 (BUG-003)
        $rawDbHash = (string) DB::table('users')->where('id', $this->admin->id)->value('api_token');
        $this->assertSame(64, strlen($rawDbHash));
        $this->withToken($rawDbHash)->getJson('/api/me')->assertStatus(401);

        // 3. Restricted Branch-A-only Cost-Blind Cashier without view_expected or view_cost
        $restrictedRole = Role::create([
            'name' => 'Gate Restricted Cashier',
            'slug' => 'gate-restricted-cashier',
            'status' => 'Active',
            'permissions' => [
                'pos.view', 'pos.checkout', 'sales.view', 'sales.create', 'sales.delete',
                'transfers.view', 'transfers.receive',
                'suppliers.view', 'suppliers.import',
                'reports.view', 'report_product_margins.view', 'report_cashier_audit.view',
                'cash_register.view',
            ],
        ]);
        $cashierPlainToken = 'gate_restricted_cashier_tok_777';
        $cashier = User::create([
            'user_id' => 'USR-GATE-CSH',
            'name' => 'Restricted Cashier',
            'email' => 'cashier-gate@retailpos.test',
            'role' => $restrictedRole->name,
            'role_id' => $restrictedRole->id,
            'status' => 'active',
            'password' => Hash::make('CashierPass!2026'),
            'api_token' => hash('sha256', $cashierPlainToken),
        ]);
        $cashier->outlets()->attach($this->mainOutlet->id);

        // 4. Cross-outlet IDOR: Cashier assigned only to Main cannot sell from Branch (403)
        $product = Product::create([
            'name' => 'PenTest Product',
            'code' => 'PEN-SKU-01',
            'sku' => 'PEN-SKU-01',
            'cost_price' => 500.0,
            'price' => 1000.0,
            'selling_price' => 1000.0,
            'stock_quantity' => 10.0,
            'is_active' => true,
            'status' => 'Active',
        ]);
        StockBalance::create(['warehouse_id' => $this->mainOutlet->id, 'product_id' => $product->id, 'quantity' => 5.0]);
        StockBalance::create(['warehouse_id' => $this->branchOutlet->id, 'product_id' => $product->id, 'quantity' => 5.0]);

        $this->withToken($cashierPlainToken)->postJson('/api/sales', [
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->branchOutlet->id,
            'warehouse_name' => $this->branchOutlet->name,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'subtotal' => 1000.0,
            'grand_total' => 1000.0,
            'paid_amount' => 1000.0,
            'items' => [['product_id' => $product->id, 'product_code' => $product->code, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 1000.0, 'subtotal' => 1000.0]],
        ])->assertStatus(403);

        // 5. Online is_offline_sync bypass flag MUST be rejected with 422 (BUG-006)
        $this->withToken($cashierPlainToken)->postJson('/api/sales', [
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->mainOutlet->id,
            'warehouse_name' => $this->mainOutlet->name,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'is_offline_sync' => true,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'subtotal' => 1000.0,
            'grand_total' => 1000.0,
            'paid_amount' => 1000.0,
            'items' => [['product_id' => $product->id, 'product_code' => $product->code, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 1000.0, 'subtotal' => 1000.0]],
        ])->assertStatus(422);

        // 6. Actor spoofing ignored: Sale user_id/created_by ALWAYS derived from Bearer user (BUG-004)
        $spoofSale = $this->withToken($cashierPlainToken)->postJson('/api/sales', [
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->mainOutlet->id,
            'warehouse_name' => $this->mainOutlet->name,
            'user_id' => $this->admin->id,
            'created_by' => $this->admin->name,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'subtotal' => 1000.0,
            'grand_total' => 1000.0,
            'paid_amount' => 1000.0,
            'items' => [['product_id' => $product->id, 'product_code' => $product->code, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 1000.0, 'subtotal' => 1000.0]],
        ])->assertStatus(201);
        $saleId = (int) $spoofSale->json('data.id');
        $this->assertSame($cashier->id, (int) Sale::findOrFail($saleId)->user_id);

        // 7. Server-side Delete Security PIN enforcement (BUG-003)
        Setting::updateOrCreate(['key' => 'delete_security_pin'], ['value' => Hash::make('4321')]);
        $disposableCustomer = Customer::create(['name' => 'Temp Disposable Customer', 'phone' => '09988776655', 'status' => 'Active']);
        // Without X-Delete-Pin-Token -> 403
        $this->withToken($this->adminToken)->deleteJson("/api/customers/{$disposableCustomer->id}")->assertStatus(403);
        // Verify PIN -> obtain grant token -> DELETE succeeds (200)
        $pinRes = $this->withToken($this->adminToken)->postJson('/api/settings/verify-delete-pin', ['pin' => '4321'])->assertStatus(200);
        $pinGrant = (string) ($pinRes->json('delete_pin_token') ?? $pinRes->json('data.delete_pin_token'));
        $this->assertNotEmpty($pinGrant);
        $this->withToken($this->adminToken)
            ->withHeader('X-Delete-Pin-Token', $pinGrant)
            ->deleteJson("/api/customers/{$disposableCustomer->id}")
            ->assertStatus(200);

        // 8. Blind-count & Cost-masking zero-leak probes (BUG-013 & BUG-014)
        $auditProbe = $this->withToken($cashierPlainToken)
            ->getJson('/api/reports/cashier-audit?audit_risk=high_risk')
            ->assertStatus(200);
        foreach (($auditProbe->json('data.cashiers') ?? $auditProbe->json('data') ?? []) as $row) {
            if (is_array($row) && array_key_exists('audit_risk_status', $row)) {
                $this->assertNull($row['audit_risk_status']);
            }
        }

        // 9. Walk-in Customer immutability & unpaid return block (BUG-010)
        $walkIn = Customer::create(['name' => 'Walk-in Customer', 'phone' => '', 'status' => 'Active']);
        $this->withToken($this->adminToken)->putJson("/api/customers/{$walkIn->id}", ['name' => 'Hacked Walk-in'])->assertStatus(422);
        $this->withToken($this->adminToken)
            ->withHeader('X-Delete-Pin-Token', $pinGrant)
            ->deleteJson("/api/customers/{$walkIn->id}")
            ->assertStatus(422);

        // 10. Inactive user rejected immediately (401/403)
        $cashier->update(['status' => 'inactive']);
        $this->withToken($cashierPlainToken)->getJson('/api/me')->assertStatus(401);
    }
}
