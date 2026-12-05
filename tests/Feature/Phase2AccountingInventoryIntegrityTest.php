<?php

namespace Tests\Feature;

use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\InventoryBatch;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductUnitLink;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\StockBalance;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\SupplierOpeningPayment;
use App\Models\User;
use App\Services\InventoryReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Phase2AccountingInventoryIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $costBlindStaff;
    private Outlet $wh1;
    private Outlet $wh2;
    private Customer $customer;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $superRole = Role::create([
            'name' => 'Super Admin',
            'slug' => 'super-admin',
            'status' => 'Active',
            'permissions' => ['*'],
        ]);

        $clerkRole = Role::create([
            'name' => 'Inventory Clerk',
            'slug' => 'inventory-clerk',
            'status' => 'Active',
            'permissions' => [
                'products.view', 'products.create', 'products.update',
                'suppliers.view', 'suppliers.create', 'suppliers.update',
                'transfers.view', 'transfers.create', 'transfers.update',
            ],
        ]);

        $this->wh1 = Outlet::create(['name' => 'Branch Alpha', 'code' => 'WH-A', 'is_active' => true]);
        $this->wh2 = Outlet::create(['name' => 'Branch Beta', 'code' => 'WH-B', 'is_active' => true]);

        $this->admin = User::create([
            'name' => 'Phase2 Super Admin',
            'email' => 'phase2.admin@test.local',
            'password' => bcrypt('Secret123!'),
            'role' => 'Super Admin',
            'role_id' => $superRole->id,
            'status' => 'Active',
            'api_token' => 'phase2-admin-token-001',
        ]);

        $this->costBlindStaff = User::create([
            'name' => 'Phase2 Cost-Blind Clerk',
            'email' => 'phase2.clerk@test.local',
            'password' => bcrypt('Secret123!'),
            'role' => 'Inventory Clerk',
            'role_id' => $clerkRole->id,
            'status' => 'Active',
            'api_token' => 'phase2-clerk-token-001',
        ]);
        $this->costBlindStaff->outlets()->sync([$this->wh1->id, $this->wh2->id]);

        $this->customer = Customer::create([
            'name' => 'Phase2 Registered Client',
            'phone' => '09777000111',
            'status' => 'Active',
        ]);

        $this->supplier = Supplier::create([
            'name' => 'Phase2 Primary Vendor',
            'phone' => '09777000222',
            'balance_due' => 0.0,
            'status' => 'Active',
        ]);
    }

    /**
     * A2.1 + A2.4a: Cross-shift Cash Sale Void must NOT double-deduct Cash Flow
     * AND must preserve closed Shift #1 historical Z-Report / Register cash_sales parity.
     */
    public function test_a2_1_and_a2_4a_cross_shift_void_preserves_cash_flow_and_closed_shift_immutability(): void
    {
        $product = Product::create([
            'name' => 'Void Parity Widget',
            'code' => 'P2-VOID-01',
            'cost_price' => 40.0,
            'selling_price' => 100.0,
            'retail_price' => 100.0,
            'stock_quantity' => 10.0,
            'unit_name' => 'Piece',
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $product->id, 'quantity' => 10.0]);
        InventoryBatch::create([
            'warehouse_id' => $this->wh1->id,
            'product_id' => $product->id,
            'initial_quantity' => 10.0,
            'remaining_quantity' => 10.0,
            'unit_cost' => 40.0,
            'source_type' => 'opening_stock',
            'received_date' => '2026-11-01 08:00:00',
            'status' => 'active',
        ]);

        // Day 1: Open Shift #1 (opening 0), record 100 Cash Sale, close Shift #1 at 100
        $shift1 = CashRegister::create([
            'reference_no' => 'REG-P2-DAY1',
            'register_name' => 'Counter 1',
            'user_id' => $this->admin->id,
            'user_name' => $this->admin->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 0.0,
            'expected_cash' => 0.0,
            'status' => 'open',
            'opened_at' => '2026-11-10 08:00:00',
        ]);

        $saleRes = $this->withToken($this->admin->api_token)->postJson('/api/sales', [
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $shift1->id,
            'date' => '2026-11-10 10:00:00',
            'status' => 'Completed',
            'payment_type' => 'Cash',
            'subtotal' => 100.0,
            'grand_total' => 100.0,
            'paid_amount' => 100.0,
            'items' => [[
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'unit_price' => 100.0,
                'quantity' => 1,
                'subtotal' => 100.0,
            ]],
            'payments' => [[
                'payment_type' => 'Cash',
                'amount' => 100.0,
                'payment_date' => '2026-11-10 10:00:00',
                'cash_register_id' => $shift1->id,
            ]],
        ])->assertStatus(201);
        $saleId = (int)$saleRes->json('data.id');

        $shift1->update([
            'status' => 'closed',
            'expected_cash' => 100.0,
            'closing_cash' => 100.0,
            'cash_difference' => 0.0,
            'closed_at' => '2026-11-10 20:00:00',
        ]);

        // Day 2: Open Shift #2 (opening 500), void Day 1 sale
        $shift2 = CashRegister::create([
            'reference_no' => 'REG-P2-DAY2',
            'register_name' => 'Counter 1',
            'user_id' => $this->admin->id,
            'user_name' => $this->admin->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 500.0,
            'expected_cash' => 500.0,
            'status' => 'open',
            'opened_at' => '2026-11-11 08:00:00',
        ]);

        $this->withToken($this->admin->api_token)->postJson("/api/sales/{$saleId}/void", [
            'reason' => 'Next-day cross-shift customer void',
        ])->assertStatus(200);

        // Pin void_refund timestamp cleanly inside 2026-11-11 for deterministic date-range query
        DB::table('cash_register_transactions')
            ->where('cash_register_id', $shift2->id)
            ->where('type', 'void_refund')
            ->update(['created_at' => '2026-11-11 11:00:00']);

        // 1. Historical closed-shift Cash leg must be preserved with preserved_on_void = true
        $preservedPay = SalePayment::where('sale_id', $saleId)->first();
        $this->assertNotNull($preservedPay);
        $this->assertTrue((bool)$preservedPay->preserved_on_void);
        $this->assertEquals($shift1->id, (int)$preservedPay->cash_register_id);

        // 2. Cumulative 2-day Cash Flow: +100 Day-1 inflow - 100 Day-2 void_refund = 0.00 Net (NO double deduction!)
        $cfRes = $this->withToken($this->admin->api_token)
            ->getJson('/api/reports/cash-flow?start_date=2026-11-10&end_date=2026-11-11&warehouse_id=' . $this->wh1->id)
            ->assertStatus(200);
        $cfSummary = $cfRes->json('summary');
        $this->assertEqualsWithDelta(100.0, (float)$cfSummary['sales_cash_received'], 0.01);
        $this->assertEqualsWithDelta(100.0, (float)$cfSummary['refunds_paid'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float)$cfSummary['net_cash_flow'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float)$cfSummary['closing_balance'], 0.01);

        // 3. Closed Shift #1 details & Register Report keep Cash Sales = 100 matching Expected Cash = 100
        $shift1Details = $this->withToken($this->admin->api_token)
            ->getJson("/api/cash-register/details/{$shift1->id}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(100.0, (float)$shift1Details->json('register.cash_sales'), 0.01);
        $this->assertEqualsWithDelta(100.0, (float)$shift1Details->json('register.expected_cash'), 0.01);

        $regRep = $this->withToken($this->admin->api_token)
            ->getJson('/api/reports/register?start_date=2026-11-10&end_date=2026-11-11&warehouse_id=' . $this->wh1->id)
            ->assertStatus(200);
        $shift1Row = collect($regRep->json('data'))->firstWhere('id', $shift1->id);
        $this->assertNotNull($shift1Row);
        $this->assertEqualsWithDelta(100.0, (float)$shift1Row['cash_sales'], 0.01);
        $this->assertEqualsWithDelta(100.0, (float)$shift1Row['expected_cash'], 0.01);

        // 4. Open Shift #2 expected_cash decremented by 100 -> 400
        $this->assertEqualsWithDelta(400.0, (float)$shift2->fresh()->expected_cash, 0.01);

        // 5. Accrual P&L excludes the Voided sale completely (Net Revenue = 0, COGS = 0)
        $pnlRes = $this->withToken($this->admin->api_token)
            ->getJson('/api/reports/profit-loss?start_date=2026-11-10&end_date=2026-11-11&warehouse_id=' . $this->wh1->id)
            ->assertStatus(200);
        $this->assertEqualsWithDelta(0.0, (float)$pnlRes->json('summary.net_sales'), 0.01);
        $this->assertEqualsWithDelta(0.0, (float)$pnlRes->json('summary.cogs'), 0.01);
    }

    /**
     * A2.4b + A2.5: Closed-shift non-cash sale edit must NOT hijack cash_register_id to today's open shift,
     * changing warehouse on a closed-shift sale must return 422, and empty payments: [] must NOT wipe existing payments.
     */
    public function test_a2_4b_and_a2_5_closed_shift_non_cash_immutability_and_empty_payments_guard(): void
    {
        $product = Product::create([
            'name' => 'Digital Sale Widget',
            'code' => 'P2-DIG-01',
            'cost_price' => 50.0,
            'selling_price' => 200.0,
            'retail_price' => 200.0,
            'stock_quantity' => 20.0,
            'unit_name' => 'Piece',
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $product->id, 'quantity' => 20.0]);
        StockBalance::create(['warehouse_id' => $this->wh2->id, 'product_id' => $product->id, 'quantity' => 20.0]);

        $closedShift = CashRegister::create([
            'reference_no' => 'REG-P2-CL-NC',
            'register_name' => 'Counter 1',
            'user_id' => $this->admin->id,
            'user_name' => $this->admin->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 1000.0,
            'expected_cash' => 1000.0,
            'closing_cash' => 1000.0,
            'status' => 'closed',
            'opened_at' => '2026-11-10 08:00:00',
            'closed_at' => '2026-11-10 20:00:00',
        ]);

        $openShift = CashRegister::create([
            'reference_no' => 'REG-P2-OP-NC',
            'register_name' => 'Counter 1',
            'user_id' => $this->admin->id,
            'user_name' => $this->admin->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 2000.0,
            'expected_cash' => 2000.0,
            'status' => 'open',
            'opened_at' => '2026-11-11 08:00:00',
        ]);

        $sale = Sale::create([
            'reference_no' => 'SA-P2-NC-01',
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $closedShift->id,
            'date' => '2026-11-10 12:00:00',
            'status' => 'Completed',
            'subtotal' => 200.0,
            'grand_total' => 200.0,
            'paid_amount' => 200.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'KBZPay',
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'quantity' => 1.0,
            'base_quantity' => 1.0,
            'conversion_rate' => 1.0,
            'unit_price' => 200.0,
            'base_unit_price' => 200.0,
            'subtotal' => 200.0,
        ]);
        $origPay = SalePayment::create([
            'sale_id' => $sale->id,
            'cash_register_id' => $closedShift->id,
            'reference_no' => 'PAY-P2-KBZ-1',
            'payment_date' => '2026-11-10 12:00:00',
            'payment_type' => 'KBZPay',
            'amount' => 200.0,
            'received_amount' => 200.0,
            'change_amount' => 0.0,
        ]);

        // 1. A2.5: Sending empty payments: [] during notes edit must NOT wipe existing payment or set Paid -> Unpaid!
        $this->withToken($this->admin->api_token)->putJson("/api/sales/{$sale->id}", [
            'notes' => 'Updated note with empty payments array',
            'payments' => [],
        ])->assertStatus(200);

        $freshSale = $sale->fresh(['payments']);
        $this->assertEquals('Paid', $freshSale->payment_status);
        $this->assertEqualsWithDelta(200.0, (float)$freshSale->paid_amount, 0.01);
        $this->assertCount(1, $freshSale->payments);
        $this->assertEquals($closedShift->id, (int)$freshSale->payments->first()->cash_register_id);

        // 2. A2.4b: Editing notes/payment_status on closed-shift KBZPay sale while openShift is active MUST keep closedShift ID!
        $this->withToken($this->admin->api_token)->putJson("/api/sales/{$sale->id}", [
            'notes' => 'Notes edited next day',
            'paid_amount' => 200.0,
            'payment_type' => 'KBZPay',
            'payment_status' => 'Paid',
        ])->assertStatus(200);
        $this->assertEquals($closedShift->id, (int)$origPay->fresh()->cash_register_id);

        // 3. A2.4b: Attempting to change warehouse_id on closed-shift sale MUST return 422
        $this->withToken($this->admin->api_token)->putJson("/api/sales/{$sale->id}", [
            'warehouse_id' => $this->wh2->id,
            'warehouse_name' => $this->wh2->name,
        ])->assertStatus(422);
    }

    /**
     * A2.2 + A2.3: Multi-line same-SKU Sale Return must NOT double-restore expensive FIFO layer,
     * AND SaleReturnController::update() increasing paid_amount without payments array must append leg & decrement open register.
     */
    public function test_a2_2_and_a2_3_multiline_same_sku_return_fifo_and_update_payment_delta(): void
    {
        $product = Product::create([
            'name' => 'Multi-Layer Return SKU',
            'code' => 'P2-RET-SKU',
            'cost_price' => 20.0,
            'selling_price' => 50.0,
            'retail_price' => 50.0,
            'stock_quantity' => 10.0,
            'unit_name' => 'Piece',
        ]);
        ProductUnitLink::create([
            'product_id' => $product->id,
            'unit_type' => 'sale',
            'unit_name' => 'Pack',
            'conversion_rate' => 4.0,
            'is_default' => false,
            'is_active' => true,
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $product->id, 'quantity' => 10.0]);

        // Two distinct FIFO cost layers: 5 units @ 10 Ks (older) + 5 units @ 30 Ks (newer)
        InventoryBatch::create([
            'warehouse_id' => $this->wh1->id,
            'product_id' => $product->id,
            'initial_quantity' => 5.0,
            'remaining_quantity' => 5.0,
            'unit_cost' => 10.0,
            'source_type' => 'purchase',
            'received_date' => '2026-11-01 08:00:00',
            'status' => 'active',
        ]);
        InventoryBatch::create([
            'warehouse_id' => $this->wh1->id,
            'product_id' => $product->id,
            'initial_quantity' => 5.0,
            'remaining_quantity' => 5.0,
            'unit_cost' => 30.0,
            'source_type' => 'purchase',
            'received_date' => '2026-11-05 08:00:00',
            'status' => 'active',
        ]);

        $openShift = CashRegister::create([
            'reference_no' => 'REG-P2-RET-OPEN',
            'register_name' => 'Counter 1',
            'user_id' => $this->admin->id,
            'user_name' => $this->admin->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 1000.0,
            'expected_cash' => 1000.0,
            'status' => 'open',
            'opened_at' => '2026-11-12 08:00:00',
        ]);

        // Sell all 10 units -> Total Sale COGS = (5 * 10) + (5 * 30) = 200 Ks
        $saleRes = $this->withToken($this->admin->api_token)->postJson('/api/sales', [
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $openShift->id,
            'date' => '2026-11-12 09:00:00',
            'status' => 'Completed',
            'payment_type' => 'Cash',
            'subtotal' => 500.0,
            'grand_total' => 500.0,
            'paid_amount' => 500.0,
            'items' => [[
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'unit_name' => 'Piece',
                'unit_price' => 50.0,
                'quantity' => 10,
                'subtotal' => 500.0,
            ]],
            'payments' => [[
                'payment_type' => 'Cash',
                'amount' => 500.0,
                'cash_register_id' => $openShift->id,
            ]],
        ])->assertStatus(201);
        $saleId = (int)$saleRes->json('data.id');
        $this->assertEqualsWithDelta(200.0, (float)$saleRes->json('data.total_cogs'), 0.01);
        $this->assertEqualsWithDelta(1500.0, (float)$openShift->fresh()->expected_cash, 0.01);

        // Return 8 units in ONE voucher split into 2 lines of the SAME SKU:
        // Line 1: 1 Pack (4 base pcs) -> LIFO restores 4 pcs from @30 batch = 120 Ks
        // Line 2: 4 Piece (4 base pcs) -> LIFO MUST restore remaining 1 pc @30 + 3 pcs @10 = 60 Ks (TOTAL = 180 Ks, NOT 120+120=240 Ks!)
        // Initial partial Cash refund = 40 Ks -> expected_cash = 1500 - 40 = 1460
        $retRes = $this->withToken($this->admin->api_token)->postJson('/api/sale-returns', [
            'sale_id' => $saleId,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $openShift->id,
            'date' => '2026-11-12 10:00:00',
            'status' => 'Completed',
            'refund_tender' => 'Cash',
            'paid_amount' => 40.0,
            'payment_status' => 'Partial',
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_code' => $product->code,
                    'product_name' => $product->name,
                    'unit_name' => 'Pack',
                    'conversion_rate' => 4.0,
                    'quantity' => 1,
                    'unit_price' => 200.0,
                    'subtotal' => 200.0,
                ],
                [
                    'product_id' => $product->id,
                    'product_code' => $product->code,
                    'product_name' => $product->name,
                    'unit_name' => 'Piece',
                    'conversion_rate' => 1.0,
                    'quantity' => 4,
                    'unit_price' => 50.0,
                    'subtotal' => 200.0,
                ],
            ],
        ])->assertStatus(201);

        $returnId = (int)$retRes->json('data.id');
        $returnObj = SaleReturn::find($returnId);
        // Exact LIFO restored cost MUST be 180.0 (5 * 30 + 3 * 10), NOT 240.0!
        $this->assertEqualsWithDelta(180.0, (float)$returnObj->return_cost_total, 0.01);
        $this->assertEqualsWithDelta(1460.0, (float)$openShift->fresh()->expected_cash, 0.01);

        // A2.3: Update return increasing paid_amount 40 -> 100 WITHOUT passing payments array
        $updRes = $this->withToken($this->admin->api_token)->putJson("/api/sale-returns/{$returnId}", [
            'paid_amount' => 100.0,
            'payment_status' => 'Partial',
            'refund_tender' => 'Cash',
        ])->assertStatus(200);

        $freshRet = SaleReturn::find($returnId);
        $legs = is_array($freshRet->payments) ? $freshRet->payments : [];
        $legsSum = round(array_sum(array_map(fn($l) => (float)($l['amount'] ?? 0), $legs)), 2);
        $this->assertEqualsWithDelta(100.0, $legsSum, 0.01);
        // Open register expected_cash MUST be decremented by the +60 incremental refund (1460 -> 1400)!
        $this->assertEqualsWithDelta(1400.0, (float)$openShift->fresh()->expected_cash, 0.01);
    }

    /**
     * A2.6: Offline negative stock overdraft must be absorbed when Purchase arrives,
     * legacy over-batched inventory must be capped to book_qty, AND All-Warehouses reconciliation must NOT net Branch A +10 vs Branch B -10.
     */
    public function test_a2_6_offline_overdraft_fifo_absorption_valuation_cap_and_per_warehouse_audit(): void
    {
        $product = Product::create([
            'name' => 'Offline Overdraft Item',
            'code' => 'P2-OVD-01',
            'cost_price' => 100.0,
            'selling_price' => 150.0,
            'retail_price' => 150.0,
            'stock_quantity' => 0.0,
            'unit_name' => 'Piece',
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $product->id, 'quantity' => 0.0]);

        // 1. Offline POS sale via bulk-sync creates -5 negative stock overdraft
        $this->withToken($this->admin->api_token)->postJson('/api/sales/bulk-sync', [
            'sales' => [[
                'idempotency_key' => 'p2-ovd-sync-01',
                'customer_id' => $this->customer->id,
                'customer_name' => $this->customer->name,
                'warehouse_id' => $this->wh1->id,
                'warehouse_name' => $this->wh1->name,
                'date' => '2026-11-12 09:00:00',
                'status' => 'Completed',
                'payment_type' => 'Cash',
                'subtotal' => 750.0,
                'grand_total' => 750.0,
                'paid_amount' => 750.0,
                'is_offline_sync' => true,
                'items' => [[
                    'product_id' => $product->id,
                    'product_code' => $product->code,
                    'product_name' => $product->name,
                    'quantity' => 5,
                    'unit_price' => 150.0,
                    'subtotal' => 750.0,
                ]],
            ]],
        ])->assertStatus(200)->assertJsonPath('synced_count', 1);

        $this->assertEqualsWithDelta(
            -5.0,
            (float)StockBalance::where('warehouse_id', $this->wh1->id)->where('product_id', $product->id)->value('quantity'),
            0.0001
        );

        // 2. Purchase receives +10 @ 100 Ks -> book stock becomes +5, FIFO batch initial=10 & remaining MUST be 5!
        $this->withToken($this->admin->api_token)->postJson('/api/purchases', [
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-11-12 10:00:00',
            'status' => 'Received',
            'payment_type' => 'Cash',
            'subtotal' => 1000.0,
            'grand_total' => 1000.0,
            'paid_amount' => 1000.0,
            'items' => [[
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'quantity' => 10,
                'unit_cost' => 100.0,
                'subtotal' => 1000.0,
            ]],
        ])->assertStatus(201);

        $batch = InventoryBatch::where('warehouse_id', $this->wh1->id)->where('product_id', $product->id)->first();
        $this->assertNotNull($batch);
        $this->assertEqualsWithDelta(10.0, (float)$batch->initial_quantity, 0.0001);
        $this->assertEqualsWithDelta(5.0, (float)$batch->remaining_quantity, 0.0001);

        $recon = app(InventoryReconciliationService::class);
        $val = $recon->computeValuation($this->wh1->id, [$product->id]);
        $valSummary = $recon->computeValuationSummary($this->wh1->id, null, [$product->id]);
        $this->assertEqualsWithDelta(500.0, (float)$val['effective_valuation'], 0.01);
        $this->assertEqualsWithDelta(500.0, (float)$valSummary['effective_valuation'], 0.01);

        // 3. Legacy over-batched DB fixture (book=5, fifo=10 @ 100) MUST cap valuation to 500 (never 1000!)
        $legacyProd = Product::create([
            'name' => 'Legacy Overbatched Item',
            'code' => 'P2-LEG-OVB',
            'cost_price' => 100.0,
            'selling_price' => 150.0,
            'stock_quantity' => 5.0,
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $legacyProd->id, 'quantity' => 5.0]);
        InventoryBatch::create([
            'warehouse_id' => $this->wh1->id,
            'product_id' => $legacyProd->id,
            'initial_quantity' => 10.0,
            'remaining_quantity' => 10.0,
            'unit_cost' => 100.0,
            'source_type' => 'purchase',
            'received_date' => '2026-11-01 08:00:00',
            'status' => 'active',
        ]);
        $legacyVal = $recon->computeValuation($this->wh1->id, [$legacyProd->id]);
        $legacySum = $recon->computeValuationSummary($this->wh1->id, null, [$legacyProd->id]);
        $this->assertEqualsWithDelta(500.0, (float)$legacyVal['effective_valuation'], 0.01);
        $this->assertEqualsWithDelta(500.0, (float)$legacySum['effective_valuation'], 0.01);

        // 4. Cross-branch mismatch (WH1: book=10, fifo=0; WH2: book=0, fifo=10) MUST NOT cancel to balanced in All-Warehouses audit!
        $crossProd = Product::create([
            'name' => 'Cross Branch Mismatch Item',
            'code' => 'P2-CROSS-01',
            'cost_price' => 50.0,
            'selling_price' => 90.0,
            'stock_quantity' => 10.0,
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $crossProd->id, 'quantity' => 10.0]);
        StockBalance::create(['warehouse_id' => $this->wh2->id, 'product_id' => $crossProd->id, 'quantity' => 0.0]);
        InventoryBatch::create([
            'warehouse_id' => $this->wh2->id,
            'product_id' => $crossProd->id,
            'initial_quantity' => 10.0,
            'remaining_quantity' => 10.0,
            'unit_cost' => 50.0,
            'source_type' => 'purchase',
            'received_date' => '2026-11-01 08:00:00',
            'status' => 'active',
        ]);
        $crossVal = $recon->computeValuation(null, [$crossProd->id]);
        $this->assertCount(2, $crossVal['sku_discrepancies']);
        $audit = $recon->audit(null, null);
        $this->assertFalse((bool)$audit['is_balanced']);
    }

    /**
     * A2.7: Cost-blind user (!products.view_cost) editing Product (single & variant) or Supplier
     * MUST NOT wipe cost_price / purchase_price / suppliers.balance_due to 0.00 or fail with 422.
     */
    public function test_a2_7_cost_blind_edits_preserve_product_costs_and_supplier_balance_due(): void
    {
        $product = Product::create([
            'name' => 'Protected Cost Jacket',
            'code' => 'P2-COST-01',
            'sku' => 'P2-COST-01',
            'cost_price' => 12500.0,
            'purchase_price' => 12500.0,
            'selling_price' => 25000.0,
            'retail_price' => 25000.0,
            'has_variants' => true,
            'unit_name' => 'Piece',
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Large',
            'sku' => 'P2-COST-01-L',
            'cost_price' => 13200.0,
            'selling_price' => 26000.0,
            'is_active' => true,
        ]);

        // Cost-blind clerk submits 0.00 costs while renaming product & variant
        $prodRes = $this->withToken($this->costBlindStaff->api_token)->putJson("/api/products/{$product->id}", [
            'name' => 'Protected Cost Jacket Renamed',
            'cost_price' => 0.0,
            'purchase_price' => 0.0,
            'selling_price' => 25500.0,
            'has_variants' => true,
            'variants' => [[
                'id' => $variant->id,
                'name' => 'Large Updated',
                'sku' => 'P2-COST-01-L',
                'cost_price' => 0.0,
                'selling_price' => 26500.0,
            ]],
        ])->assertStatus(200);

        $this->assertNull($prodRes->json('data.cost_price'));
        $this->assertEqualsWithDelta(12500.0, (float)$product->fresh()->cost_price, 0.01);
        $this->assertEqualsWithDelta(12500.0, (float)$product->fresh()->purchase_price, 0.01);
        $this->assertEqualsWithDelta(13200.0, (float)$variant->fresh()->cost_price, 0.01);

        // Supplier with 75,000 opening AP + active PO: cost-blind clerk editing phone with balance_due: 0.0 MUST succeed (200) and preserve 75,000!
        $this->supplier->update(['balance_due' => 75000.0]);
        Purchase::create([
            'reference_no' => 'PO-P2-CB-01',
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-11-10 10:00:00',
            'status' => 'Received',
            'grand_total' => 25000.0,
            'paid_amount' => 0.0,
            'due_amount' => 25000.0,
            'payment_status' => 'Unpaid',
        ]);

        $supRes = $this->withToken($this->costBlindStaff->api_token)->putJson("/api/suppliers/{$this->supplier->id}", [
            'name' => 'Phase2 Vendor Updated',
            'phone' => '09888999000',
            'balance_due' => 0.0,
        ])->assertStatus(200);

        $this->assertTrue((bool)$supRes->json('cost_masked'));
        $this->assertNull($supRes->json('data.balance_due'));
        $this->assertEqualsWithDelta(75000.0, (float)$this->supplier->fresh()->balance_due, 0.01);
    }

    /**
     * A2.8: Supplier Opening Balance Settlement endpoint reconciles suppliers.balance_due,
     * Open Cash Register expected_cash, Cash Flow Operating Outflows, live & As-Of AP Aging, and blocks delete on closed register.
     */
    public function test_a2_8_supplier_opening_balance_settlement_reconciles_ap_cash_flow_and_register(): void
    {
        // Supplier created on 2026-11-01 with 50,000 opening AP + 20,000 Unpaid PO (total balance_due = 70,000)
        $sup = Supplier::create([
            'name' => 'Opening AP Supplier',
            'phone' => '09500112233',
            'balance_due' => 70000.0,
            'status' => 'Active',
        ]);
        DB::table('suppliers')->where('id', $sup->id)->update(['created_at' => '2026-11-01 08:00:00']);

        Purchase::create([
            'reference_no' => 'PO-P2-OPENAP-01',
            'supplier_id' => $sup->id,
            'supplier_name' => $sup->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-11-05 10:00:00',
            'status' => 'Received',
            'grand_total' => 20000.0,
            'paid_amount' => 0.0,
            'due_amount' => 20000.0,
            'payment_status' => 'Unpaid',
        ]);

        $openReg = CashRegister::create([
            'reference_no' => 'REG-P2-OPENAP',
            'register_name' => 'Counter 1',
            'user_id' => $this->admin->id,
            'user_name' => $this->admin->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'opening_cash' => 100000.0,
            'expected_cash' => 100000.0,
            'status' => 'open',
            'opened_at' => '2026-11-12 08:00:00',
        ]);

        // 1. Overpaying opening balance (55,000 > 50,000 opening AP) MUST fail with 422
        $this->withToken($this->admin->api_token)->postJson("/api/suppliers/{$sup->id}/opening-payments", [
            'amount' => 55000.0,
            'payment_type' => 'Cash',
            'warehouse_id' => $this->wh1->id,
            'cash_register_id' => $openReg->id,
            'payment_date' => '2026-11-12 10:00:00',
        ])->assertStatus(422);

        // 2. Valid 30,000 Cash opening AP payment succeeds
        $payRes = $this->withToken($this->admin->api_token)->postJson("/api/suppliers/{$sup->id}/opening-payments", [
            'amount' => 30000.0,
            'payment_type' => 'Cash',
            'warehouse_id' => $this->wh1->id,
            'cash_register_id' => $openReg->id,
            'payment_date' => '2026-11-12 10:00:00',
            'notes' => 'Partial settlement of go-live AP',
        ])->assertStatus(201);
        $paymentId = (int)$payRes->json('data.payment.id');

        $this->assertEqualsWithDelta(40000.0, (float)$sup->fresh()->balance_due, 0.01);
        $this->assertEqualsWithDelta(20000.0, (float)$payRes->json('data.remaining_opening_balance_due'), 0.01);
        $this->assertEqualsWithDelta(70000.0, (float)$openReg->fresh()->expected_cash, 0.01);

        // 3. Cash Flow Statement includes 30,000 as Purchase/Supplier Operating Outflow
        $cfRes = $this->withToken($this->admin->api_token)
            ->getJson('/api/reports/cash-flow?start_date=2026-11-12&end_date=2026-11-12&warehouse_id=' . $this->wh1->id)
            ->assertStatus(200);
        $this->assertEqualsWithDelta(30000.0, (float)$cfRes->json('summary.purchases_cash_paid'), 0.01);

        // 4. Live AP Aging shows 40,000 (20k PO + 20k remaining opening); Historical As-Of 2026-11-10 shows 70,000!
        $apLive = $this->withToken($this->admin->api_token)->getJson('/api/reports/ap-aging?as_of_date=2026-11-15')->assertStatus(200);
        $liveRow = collect($apLive->json('data'))->firstWhere('supplier_id', $sup->id);
        $this->assertEqualsWithDelta(40000.0, (float)$liveRow['total_due'], 0.01);

        $apPast = $this->withToken($this->admin->api_token)->getJson('/api/reports/ap-aging?as_of_date=2026-11-10')->assertStatus(200);
        $pastRow = collect($apPast->json('data'))->firstWhere('supplier_id', $sup->id);
        $this->assertEqualsWithDelta(70000.0, (float)$pastRow['total_due'], 0.01);

        // 5. Register Details includes 30,000 inside cash_purchases_paid -> expected_cash = 100k - 30k = 70k
        $regDet = $this->withToken($this->admin->api_token)->getJson("/api/cash-register/details/{$openReg->id}")->assertStatus(200);
        $this->assertEqualsWithDelta(30000.0, (float)$regDet->json('register.cash_purchases_paid'), 0.01);
        $this->assertEqualsWithDelta(70000.0, (float)$regDet->json('register.expected_cash'), 0.01);

        // 6. Delete reverses cleanly on open shift; closed shift blocks deletion with 422
        $openReg->update(['status' => 'closed', 'closed_at' => '2026-11-12 20:00:00']);
        $this->withToken($this->admin->api_token)
            ->deleteJson("/api/suppliers/{$sup->id}/opening-payments/{$paymentId}")
            ->assertStatus(422);

        $openReg->update(['status' => 'open', 'closed_at' => null]);
        $this->withToken($this->admin->api_token)
            ->deleteJson("/api/suppliers/{$sup->id}/opening-payments/{$paymentId}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(70000.0, (float)$sup->fresh()->balance_due, 0.01);
        $this->assertEqualsWithDelta(100000.0, (float)$openReg->fresh()->expected_cash, 0.01);
        $this->assertEquals(0, SupplierOpeningPayment::where('supplier_id', $sup->id)->count());
    }

    /**
     * A2.9 + A2.10: AdjustmentController rejects forged client conversion_rate with 422,
     * AND PurchaseReturnController resolves 'Piece' (unit_id=1) as 1.0 even when 'Box' has purchase_units.id=1 (rate 12).
     */
    public function test_a2_9_and_a2_10_adjustment_and_purchase_return_unit_conversion_integrity(): void
    {
        $product = Product::create([
            'name' => 'Multi-Unit Disambiguation SKU',
            'code' => 'P2-UNIT-01',
            'cost_price' => 100.0,
            'selling_price' => 150.0,
            'base_unit_id' => 1,
            'unit_name' => 'Piece',
            'stock_quantity' => 50.0,
        ]);
        // Cross-table unit_id collision: purchase_units.id = 1 ('Box', rate 12) collides with product_units.id = 1 ('Piece', rate 1)!
        ProductUnitLink::create([
            'product_id' => $product->id,
            'unit_type' => 'purchase',
            'unit_id' => 1,
            'unit_name' => 'Box',
            'conversion_rate' => 12.0,
            'is_default' => true,
            'is_active' => true,
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $product->id, 'quantity' => 50.0]);
        InventoryBatch::create([
            'warehouse_id' => $this->wh1->id,
            'product_id' => $product->id,
            'initial_quantity' => 50.0,
            'remaining_quantity' => 50.0,
            'unit_cost' => 100.0,
            'source_type' => 'purchase',
            'received_date' => '2026-11-01 08:00:00',
            'status' => 'active',
        ]);

        // 1. A2.9: Stock Adjustment with forged unconfigured unit & conversion_rate: 1000 MUST return 422!
        $this->withToken($this->admin->api_token)->postJson('/api/adjustments', [
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-11-12 10:00:00',
            'type' => 'Addition',
            'reason_code' => 'Audit Correction',
            'items' => [[
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'unit_name' => 'ForgedMegaPallet',
                'conversion_rate' => 1000.0,
                'quantity' => 1,
                'type' => 'Addition',
                'unit_cost' => 100.0,
            ]],
        ])->assertStatus(422);

        // 2. A2.10: Purchase Return returning 2 'Piece' with unit_id=1 MUST deduct ONLY 2 base units (NOT 24!)
        $seedPo = Purchase::create([
            'reference_no' => 'PO-P2-A210',
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-11-10 10:00:00',
            'status' => 'Received',
            'subtotal' => 5000.0,
            'grand_total' => 5000.0,
            'paid_amount' => 5000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
        ]);
        $seedPo->items()->create([
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'unit_name' => 'Piece',
            'conversion_rate' => 1.0,
            'quantity' => 50.0,
            'base_quantity' => 50.0,
            'unit_cost' => 100.0,
            'base_unit_cost' => 100.0,
            'subtotal' => 5000.0,
        ]);
        $prRes = $this->withToken($this->admin->api_token)->postJson('/api/purchase-returns', [
            'purchase_reference_no' => $seedPo->reference_no,
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-11-12 11:00:00',
            'status' => 'Completed',
            'payment_type' => 'Credit Note',
            'subtotal' => 200.0,
            'grand_total' => 200.0,
            'paid_amount' => 0.0,
            'items' => [[
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'unit_id' => 1,
                'unit_name' => 'Piece',
                'quantity' => 2,
                'unit_cost' => 100.0,
                'subtotal' => 200.0,
            ]],
        ])->assertStatus(201);

        $this->assertEqualsWithDelta(
            48.0,
            (float)StockBalance::where('warehouse_id', $this->wh1->id)->where('product_id', $product->id)->value('quantity'),
            0.0001
        );

        // Purchase Return with forged arbitrary conversion_rate on product with 0 unit links MUST also fail with 422!
        $noLinkProd = Product::create([
            'name' => 'No Link Product',
            'code' => 'P2-NOLINK-01',
            'cost_price' => 50.0,
            'selling_price' => 80.0,
            'unit_name' => 'Piece',
            'stock_quantity' => 20.0,
        ]);
        StockBalance::create(['warehouse_id' => $this->wh1->id, 'product_id' => $noLinkProd->id, 'quantity' => 20.0]);
        $noLinkPo = Purchase::create([
            'reference_no' => 'PO-P2-NOLINK',
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-11-10 10:05:00',
            'status' => 'Received',
            'subtotal' => 1000.0,
            'grand_total' => 1000.0,
            'paid_amount' => 1000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
        ]);
        $noLinkPo->items()->create([
            'product_id' => $noLinkProd->id,
            'product_code' => $noLinkProd->code,
            'product_name' => $noLinkProd->name,
            'unit_name' => 'Piece',
            'conversion_rate' => 1.0,
            'quantity' => 20.0,
            'base_quantity' => 20.0,
            'unit_cost' => 50.0,
            'base_unit_cost' => 50.0,
            'subtotal' => 1000.0,
        ]);
        $this->withToken($this->admin->api_token)->postJson('/api/purchase-returns', [
            'purchase_reference_no' => $noLinkPo->reference_no,
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => '2026-11-12 11:05:00',
            'status' => 'Completed',
            'payment_type' => 'Credit Note',
            'subtotal' => 50.0,
            'grand_total' => 50.0,
            'items' => [[
                'product_id' => $noLinkProd->id,
                'product_code' => $noLinkProd->code,
                'product_name' => $noLinkProd->name,
                'unit_name' => 'FakeBox',
                'conversion_rate' => 500.0,
                'quantity' => 1,
                'unit_cost' => 50.0,
                'subtotal' => 50.0,
            ]],
        ])->assertStatus(422);
    }

    /**
     * A2.11a/b/c: TransferController (a) returns 422 instead of 500 when source has no stock_balances row,
     * (b) blocks addPayment on 'Pending' transfers with 422, (c) ignores forged client unit_cost in favor of authoritative DB master cost.
     */
    public function test_a2_11_transfer_missing_balance_422_pending_payment_block_and_forged_cost_guard(): void
    {
        // Product has stock ONLY in wh2 (NO stock_balances row in wh1!)
        $prodNoWh1 = Product::create([
            'name' => 'No WH1 Row Product',
            'code' => 'P2-TRF-NOWH1',
            'cost_price' => 250.0,
            'selling_price' => 400.0,
            'stock_quantity' => 10.0,
            'unit_name' => 'Piece',
        ]);
        StockBalance::create(['warehouse_id' => $this->wh2->id, 'product_id' => $prodNoWh1->id, 'quantity' => 10.0]);

        // 1. A2.11a: Transferring out of wh1 (missing stock_balances row) MUST return 422 (NOT 500 product_warehouse SQL crash!)
        $this->withToken($this->admin->api_token)->postJson('/api/transfers', [
            'from_warehouse_id' => $this->wh1->id,
            'from_warehouse' => $this->wh1->name,
            'to_warehouse_id' => $this->wh2->id,
            'to_warehouse' => $this->wh2->name,
            'date' => '2026-11-12 10:00:00',
            'status' => 'Completed',
            'items' => [[
                'product_id' => $prodNoWh1->id,
                'product_code' => $prodNoWh1->code,
                'product_name' => $prodNoWh1->name,
                'quantity' => 2,
            ]],
        ])->assertStatus(422);

        // 2. A2.11b: 'Pending' transfer MUST reject POST /api/transfers/{id}/payments with 422
        $pendingTrf = StockTransfer::create([
            'reference_no' => 'TR-P2-PENDING-01',
            'from_warehouse_id' => $this->wh1->id,
            'from_warehouse' => $this->wh1->name,
            'to_warehouse_id' => $this->wh2->id,
            'to_warehouse' => $this->wh2->name,
            'date' => '2026-11-12 10:00:00',
            'status' => 'Pending',
            'shipping_charge' => 5000.0,
            'items_count' => 1,
            'total_quantity' => 2,
        ]);
        $this->withToken($this->admin->api_token)->postJson("/api/transfers/{$pendingTrf->id}/payments", [
            'amount' => 5000.0,
            'payment_type' => 'Cash',
        ])->assertStatus(422);

        // 3. A2.11c: Unbatched transfer by cost-blind staff forging unit_cost = 999999 MUST mint destination batch at authoritative DB cost (250), NOT 999999!
        $trfRes = $this->withToken($this->costBlindStaff->api_token)->postJson('/api/transfers', [
            'from_warehouse_id' => $this->wh2->id,
            'from_warehouse' => $this->wh2->name,
            'to_warehouse_id' => $this->wh1->id,
            'to_warehouse' => $this->wh1->name,
            'date' => '2026-11-12 11:00:00',
            'status' => 'Completed',
            'items' => [[
                'product_id' => $prodNoWh1->id,
                'product_code' => $prodNoWh1->code,
                'product_name' => $prodNoWh1->name,
                'quantity' => 3,
                'unit_cost' => 999999.0,
                'base_unit_cost' => 999999.0,
            ]],
        ])->assertStatus(201);

        $destBatch = InventoryBatch::where('warehouse_id', $this->wh1->id)
            ->where('product_id', $prodNoWh1->id)
            ->first();
        $this->assertNotNull($destBatch);
        $this->assertEqualsWithDelta(250.0, (float)$destBatch->unit_cost, 0.01);
        $this->assertEqualsWithDelta(3.0, (float)$destBatch->remaining_quantity, 0.0001);
    }
}
