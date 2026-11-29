<?php

namespace Tests\Feature;

use App\Http\Middleware\SetAppTimezone;
use App\Models\CashRegister;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\InventoryBatch;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\SubCategory;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ProductCreateService;
use App\Services\PurchaseAccountingService;
use App\Services\TelegramNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Step2DP1P2HardeningTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $wh1;
    private Outlet $wh2;
    private User $admin;
    private string $adminToken;
    private Role $adminRole;
    private ProductUnit $unit;
    private ProductCategory $cat;
    private Customer $customer;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wh1 = Outlet::create(['name' => 'Yangon Main', 'is_active' => true]);
        $this->wh2 = Outlet::create(['name' => 'Mandalay Branch', 'is_active' => true]);

        $this->adminRole = Role::create([
            'name' => 'Super Admin',
            'slug' => 'super-admin',
            'status' => 'Active',
            'permissions' => ['*'],
        ]);
        $this->adminToken = 'step2d-admin-token-' . uniqid();
        $this->admin = User::create([
            'name' => 'Owner Admin',
            'email' => 'owner2d@example.com',
            'password' => Hash::make('StrongPass123!'),
            'role' => 'Super Admin',
            'role_id' => $this->adminRole->id,
            'status' => 'Active',
            'api_token' => hash('sha256', $this->adminToken),
        ]);

        $this->unit = ProductUnit::create(['name' => 'Piece', 'short_name' => 'Pc', 'is_active' => true]);
        $this->cat = ProductCategory::create(['name' => 'Electronics', 'is_active' => true]);
        $this->customer = Customer::create([
            'name' => 'Ko Mg Mg',
            'phone' => '09111222333',
            'status' => 'Active',
            'credit_limit' => null,
        ]);
        $this->supplier = Supplier::create([
            'name' => 'Yangon Wholesale Co',
            'phone' => '09222333444',
            'status' => 'Active',
            'balance_due' => 0.0,
        ]);
    }

    private function authHeaders(?string $token = null): array
    {
        return ['Authorization' => 'Bearer ' . ($token ?? $this->adminToken)];
    }

    private function openRegister(Outlet $wh, ?User $user = null): CashRegister
    {
        $u = $user ?? $this->admin;
        return CashRegister::create([
            'reference_no' => 'REG-2D-' . uniqid(),
            'warehouse_id' => $wh->id,
            'warehouse_name' => $wh->name,
            'user_id' => $u->id,
            'user_name' => $u->name,
            'user_role' => $u->role,
            'status' => 'open',
            'opening_cash' => 100000.0,
            'expected_cash' => 100000.0,
            'opened_at' => now(),
        ]);
    }

    private function createProductWithStock(string $code, float $cost, float $price, float $qty, ?Outlet $wh = null, float $alertQty = 10.0): Product
    {
        $targetWh = $wh ?? $this->wh1;
        $p = Product::create([
            'code' => $code,
            'sku' => $code,
            'name' => 'Product ' . $code,
            'category_id' => $this->cat->id,
            'category_name' => $this->cat->name,
            'unit_id' => $this->unit->id,
            'unit_name' => $this->unit->name,
            'cost_price' => $cost,
            'purchase_price' => $cost,
            'selling_price' => $price,
            'retail_price' => $price,
            'stock_quantity' => $qty,
            'alert_quantity' => $alertQty,
            'stock_alert' => $alertQty,
            'status' => 'Active',
            'is_active' => true,
        ]);
        StockBalance::create([
            'warehouse_id' => $targetWh->id,
            'product_id' => $p->id,
            'product_variant_id' => null,
            'quantity' => $qty,
        ]);
        if ($qty > 0 && $cost > 0) {
            InventoryBatch::create([
                'warehouse_id' => $targetWh->id,
                'product_id' => $p->id,
                'product_variant_id' => null,
                'initial_quantity' => $qty,
                'remaining_quantity' => $qty,
                'unit_cost' => $cost,
                'source_type' => 'opening_stock',
                'source_reference' => 'INIT-' . $code,
                'received_date' => now()->subDays(5)->format('Y-m-d H:i:s'),
                'status' => 'active',
            ]);
        }
        return $p;
    }

    /**
     * BUG-015: Timezone cache reset + ISO UTC timestamp normalization (+6.5h Yangon) on Sale & SaleReturn.
     */
    public function test_bug015_timezone_cache_reset_and_utc_timestamp_normalization(): void
    {
        // Update timezone via SettingController -> must update config + SetAppTimezone static cache
        $this->withHeaders($this->authHeaders())
            ->postJson('/api/settings', ['timezone' => 'Asia/Yangon'])
            ->assertStatus(200);
        $this->assertSame('Asia/Yangon', config('app.timezone'));

        // Switch timezone to Asia/Bangkok and back to Asia/Yangon via API -> cache & DB update cleanly
        $this->withHeaders($this->authHeaders())
            ->postJson('/api/settings', ['timezone' => 'Asia/Bangkok'])
            ->assertStatus(200);
        $this->assertSame('Asia/Bangkok', config('app.timezone'));

        $this->withHeaders($this->authHeaders())
            ->postJson('/api/settings', ['timezone' => 'Asia/Yangon'])
            ->assertStatus(200);
        $this->assertSame('Asia/Yangon', config('app.timezone'));

        $reg = $this->openRegister($this->wh1);
        $prod = $this->createProductWithStock('TZ-001', 500.0, 1000.0, 10.0);

        // Send UTC timestamp 2026-11-28T18:00:00Z -> must store as 2026-11-29 00:30:00 (Asia/Yangon +06:30)
        $saleRes = $this->withHeaders($this->authHeaders())->postJson('/api/sales', [
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'cash_register_id' => $reg->id,
            'date' => '2026-11-28T18:00:00Z',
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 1000.0,
            'subtotal' => 1000.0,
            'grand_total' => 1000.0,
            'items' => [[
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'quantity' => 1,
                'unit_price' => 1000.0,
                'subtotal' => 1000.0,
            ]],
        ])->assertStatus(201);

        $saleId = (int)$saleRes->json('data.id');
        $sale = Sale::findOrFail($saleId);
        $this->assertSame('2026-11-29 00:30:00', (string)$sale->date);

        // Sale update with ISO UTC timestamp -> must normalize to Yangon (+06:30)
        $this->withHeaders($this->authHeaders())->putJson("/api/sales/{$saleId}", [
            'date' => '2026-11-28T19:00:00Z',
        ])->assertStatus(200);
        $this->assertSame('2026-11-29 01:30:00', (string)$sale->fresh()->date);

        // SaleReturn store with ISO UTC timestamp -> must normalize to Yangon (+06:30)
        $srRes = $this->withHeaders($this->authHeaders())->postJson('/api/sale-returns', [
            'sale_id' => $saleId,
            'sale_reference_no' => $sale->reference_no,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'cash_register_id' => $reg->id,
            'date' => '2026-11-28T20:00:00Z',
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 1000.0,
            'items' => [[
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'quantity' => 1,
                'unit_price' => 1000.0,
            ]],
        ])->assertStatus(201);

        $sr = SaleReturn::findOrFail((int)$srRes->json('data.id'));
        $this->assertSame('2026-11-29 02:30:00', (string)$sr->date);
    }

    /**
     * BUG-016: Uniform discount capping at lineGross & taxExclusiveBaseTotal across Purchases & SaleReturns.
     */
    public function test_bug016_uncapped_discount_ceilings_enforced(): void
    {
        $accounting = app(PurchaseAccountingService::class);
        $calc = $accounting->calculateDocumentTotals(
            items: [[
                'quantity' => 2,
                'unit_cost' => 100.0, // lineGross = 200
                'discount' => 350.0,  // exceeds lineGross! Must cap to 200
                'tax' => 25.0,
            ]],
            orderDiscount: 500.0, // exceeds taxExclusiveBaseTotal (0)! Must cap to 0
            taxRate: 10.0,
            shipping: 30.0,
            isTaxRecoverable: false
        );

        $this->assertEqualsWithDelta(200.0, (float)$calc['items'][0]['discount'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float)$calc['discount'], 0.01);
        // Line tax (25) + shipping (30) must NOT be eroded by order discount!
        $this->assertEqualsWithDelta(55.0, (float)$calc['grand_total'], 0.01);

        // SaleReturn: order discount capped at taxExclusiveBase (not tax-inclusive subtotal)
        $reg = $this->openRegister($this->wh1);
        $prod = $this->createProductWithStock('DISC-001', 50.0, 100.0, 5.0);
        $sale = Sale::create([
            'reference_no' => 'SA-DISC-01',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'subtotal' => 220.0,
            'tax_rate' => 0.0,
            'tax_amount' => 0.0,
            'discount' => 0.0,
            'shipping' => 0.0,
            'grand_total' => 220.0,
            'paid_amount' => 220.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $prod->id,
            'product_code' => $prod->code,
            'product_name' => $prod->name,
            'quantity' => 2,
            'base_quantity' => 2,
            'conversion_rate' => 1,
            'unit_price' => 100.0,
            'tax' => 20.0,
            'discount' => 0.0,
            'subtotal' => 220.0,
        ]);

        $srRes = $this->withHeaders($this->authHeaders())->postJson('/api/sale-returns', [
            'sale_id' => $sale->id,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'cash_register_id' => $reg->id,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'discount' => 220.0, // exceeds tax-exclusive base 200 -> must cap at 200, preserving line tax 20!
            'items' => [[
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'quantity' => 2,
                'unit_price' => 100.0,
                'tax' => 20.0,
            ]],
        ])->assertStatus(201);

        $this->assertEqualsWithDelta(200.0, (float)$srRes->json('data.discount'), 0.01);
        $this->assertEqualsWithDelta(20.0, (float)$srRes->json('data.grand_total'), 0.01);
    }

    /**
     * BUG-017: CurrencyController preserves currency_position, Sale rejects spoofed change_amount,
     * Supplier opening & Transfer shipping clamp +0.01 overpayment.
     */
    public function test_bug017_currency_position_preserved_change_validation_and_overpay_clamp(): void
    {
        // 1. Set currency_position to Prefix, then set default currency -> MUST NOT clobber to Suffix!
        Setting::set('currency_position', 'Prefix');
        $usd = Currency::create(['name' => 'US Dollar', 'code' => 'USD', 'symbol' => '$', 'rate' => 1.0, 'is_default' => false, 'status' => 'Active']);
        $this->withHeaders($this->authHeaders())
            ->postJson("/api/currencies/{$usd->id}/set-default")
            ->assertStatus(200);
        $this->assertSame('Prefix', Setting::get('currency_position'));

        // 2. Spoofed change_amount > 0 when received_amount == paid_amount MUST return 422!
        $reg = $this->openRegister($this->wh1);
        $prod = $this->createProductWithStock('CHG-001', 500.0, 1000.0, 5.0);
        $this->withHeaders($this->authHeaders())->postJson('/api/sales', [
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $reg->id,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'subtotal' => 1000.0,
            'grand_total' => 1000.0,
            'paid_amount' => 1000.0,
            'received_amount' => 1000.0,
            'change_amount' => 500.0,
            'items' => [[
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'quantity' => 1,
                'unit_price' => 1000.0,
                'subtotal' => 1000.0,
            ]],
        ])->assertStatus(422);

        // 3. Supplier opening balance +0.01 overpayment clamped so due becomes exactly 0.00 (never -0.01)
        $openSup = Supplier::create([
            'name' => 'Clamp Vendor',
            'phone' => '09444555666',
            'status' => 'Active',
            'balance_due' => 100.00,
            'opening_balance' => 100.00,
        ]);
        $this->withHeaders($this->authHeaders())->postJson("/api/suppliers/{$openSup->id}/opening-payments", [
            'amount' => 100.01,
            'payment_type' => 'KBZPay',
            'warehouse_id' => $this->wh1->id,
        ])->assertStatus(201);
        $this->assertEqualsWithDelta(0.0, (float)$openSup->fresh()->balance_due, 0.001);
    }

    /**
     * BUG-019: Canonical expense filtering ('Canceled'/'Cancelled' on status & payment_status),
     * Dashboard uncapped low_stock_count (>30), and Stock Ledger valuation parity regardless of item count.
     */
    public function test_bug019_report_expense_parity_uncapped_low_stock_and_stock_ledger_consistency(): void
    {
        $today = now()->toDateString();

        // Active expense 500 + Canceled (US spelling) 900 + Cancelled (UK spelling) 800
        Expense::create([
            'reference_no' => 'EXP-ACT-19',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'expense_category_name' => 'Utilities',
            'title' => 'Active Electricity',
            'amount' => 500.0,
            'paid_amount' => 500.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_method' => 'Cash',
            'date' => $today . ' 10:00:00',
        ]);
        Expense::create([
            'reference_no' => 'EXP-CANC-US-19',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'expense_category_name' => 'Utilities',
            'title' => 'Canceled US Expense',
            'amount' => 900.0,
            'paid_amount' => 900.0,
            'due_amount' => 0.0,
            'payment_status' => 'Canceled',
            'payment_method' => 'Cash',
            'date' => $today . ' 10:05:00',
        ]);
        Expense::create([
            'reference_no' => 'EXP-CANC-UK-19',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'expense_category_name' => 'Utilities',
            'title' => 'Cancelled UK Expense',
            'amount' => 800.0,
            'paid_amount' => 800.0,
            'due_amount' => 0.0,
            'payment_status' => 'Cancelled',
            'payment_method' => 'Cash',
            'date' => $today . ' 10:10:00',
        ]);

        // Expense Report, Cash Flow, P&L, and Telegram MUST all see exactly 500.00 (excluding both Canceled & Cancelled!)
        $expRes = $this->withHeaders($this->authHeaders())
            ->getJson("/api/reports/expenses?start_date={$today}&end_date={$today}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(500.0, (float)$expRes->json('data.total_expense'), 0.01);

        $pnlRes = $this->withHeaders($this->authHeaders())
            ->getJson("/api/reports/profit-loss?start_date={$today}&end_date={$today}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(500.0, (float)$pnlRes->json('data.summary.total_expenses'), 0.01);

        $cfRes = $this->withHeaders($this->authHeaders())
            ->getJson("/api/reports/cash-flow?start_date={$today}&end_date={$today}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(500.0, (float)$cfRes->json('summary.total_outflow'), 0.01);

        $tg = app(TelegramNotificationService::class)->buildDailyBusinessSummary($today, null, null, true, true, false, 'en', 'QA');
        $this->assertEqualsWithDelta(500.0, (float)$tg['summary']['expenses'], 0.01);

        // Seed 35 low-stock products (>30) -> Dashboard low_stock_count MUST equal 35 (not capped at 30!)
        for ($i = 1; $i <= 35; $i++) {
            $this->createProductWithStock("LOW-{$i}", 100.0, 200.0, 2.0, $this->wh1, 10.0);
        }
        $dashRes = $this->withHeaders($this->authHeaders())
            ->getJson("/api/reports/dashboard-summary?date_filter=today")
            ->assertStatus(200);
        $this->assertSame(35, (int)$dashRes->json('data.low_stock_count'));
        $this->assertCount(10, $dashRes->json('data.low_stock_products'));

        // Stock Ledger valuation consistency: 35 products (<=50) vs 55 products (>50, adding 20 zero-stock products) MUST match!
        $ledgerSmall = $this->withHeaders($this->authHeaders())
            ->getJson("/api/reports/stock-ledger?warehouse_id={$this->wh1->id}&start_date={$today}&end_date={$today}")
            ->assertStatus(200);
        $smallClosingCost = (float)$ledgerSmall->json('summary.total_closing_cost');
        $this->assertEqualsWithDelta(7000.0, $smallClosingCost, 0.01); // 35 * 2 * 100

        for ($j = 1; $j <= 20; $j++) {
            $this->createProductWithStock("ZERO-{$j}", 50.0, 100.0, 0.0, $this->wh1, 10.0);
        }
        $ledgerLarge = $this->withHeaders($this->authHeaders())
            ->getJson("/api/reports/stock-ledger?warehouse_id={$this->wh1->id}&start_date={$today}&end_date={$today}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta($smallClosingCost, (float)$ledgerLarge->json('summary.total_closing_cost'), 0.01);
    }

    /**
     * BUG-020: Transfer receive requires destination outlet access; reversing consumed $0 transfer stock returns 422 (never 500).
     */
    public function test_bug020_transfer_receive_destination_scope_and_unbatched_reversal_422(): void
    {
        $prod = $this->createProductWithStock('TRF-ZERO', 0.0, 100.0, 10.0, $this->wh1);

        // Source-only staff (assigned only to wh1) with transfers.receive
        $staffRole = Role::create([
            'name' => 'Branch1 Clerk',
            'slug' => 'branch1-clerk',
            'status' => 'Active',
            'permissions' => ['transfers.view', 'transfers.create', 'transfers.receive'],
        ]);
        $staffToken = 'branch1-token-' . uniqid();
        $staff = User::create([
            'name' => 'Branch1 Staff',
            'email' => 'b1@example.com',
            'password' => Hash::make('StrongPass123!'),
            'role' => 'Branch1 Clerk',
            'role_id' => $staffRole->id,
            'status' => 'Active',
            'api_token' => hash('sha256', $staffToken),
        ]);
        $staff->outlets()->sync([$this->wh1->id]);

        // Create Sent transfer from wh1 -> wh2
        $trfRes = $this->withHeaders($this->authHeaders())->postJson('/api/transfers', [
            'from_warehouse_id' => $this->wh1->id,
            'from_warehouse' => $this->wh1->name,
            'to_warehouse_id' => $this->wh2->id,
            'to_warehouse' => $this->wh2->name,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Sent',
            'items' => [[
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'quantity' => 5,
                'unit_cost' => 0.0,
            ]],
        ])->assertStatus(201);
        $trfId = (int)$trfRes->json('data.id');

        // Source-only staff attempting to receive transfer at wh2 MUST get 403!
        $this->withHeaders($this->authHeaders($staffToken))
            ->postJson("/api/transfers/{$trfId}/receive")
            ->assertStatus(403);

        // Admin receives transfer at wh2
        $this->withHeaders($this->authHeaders())
            ->postJson("/api/transfers/{$trfId}/receive")
            ->assertStatus(200);

        // Sell 3 of the 5 unbatched $0 units at wh2
        $reg2 = $this->openRegister($this->wh2);
        $this->withHeaders($this->authHeaders())->postJson('/api/sales', [
            'warehouse_id' => $this->wh2->id,
            'warehouse_name' => $this->wh2->name,
            'cash_register_id' => $reg2->id,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'subtotal' => 300.0,
            'grand_total' => 300.0,
            'paid_amount' => 300.0,
            'items' => [[
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'quantity' => 3,
                'unit_price' => 100.0,
                'subtotal' => 300.0,
            ]],
        ])->assertStatus(201);

        // Attempt to delete completed transfer whose unbatched $0 destination stock was consumed -> clean 422 (NOT 500!)
        $this->withHeaders($this->authHeaders())
            ->deleteJson("/api/transfers/{$trfId}")
            ->assertStatus(422);
    }

    /**
     * BUG-021: Supplier opening payment orphan guards, cost-blind bulkImport guard, negative opening advance preservation,
     * and outlet-filtered AP disclosure metadata.
     */
    public function test_bug021_supplier_opening_guards_negative_advance_and_outlet_ap_clarity(): void
    {
        $sup = Supplier::create([
            'name' => 'Opening Guard Supplier',
            'phone' => '09777888999',
            'status' => 'Active',
            'balance_due' => 5000.0,
            'opening_balance' => 5000.0,
        ]);

        // Settle full opening balance so balance_due becomes 0.00
        $this->withHeaders($this->authHeaders())->postJson("/api/suppliers/{$sup->id}/opening-payments", [
            'amount' => 5000.0,
            'payment_type' => 'KBZPay',
            'warehouse_id' => $this->wh1->id,
        ])->assertStatus(201);
        $this->assertEqualsWithDelta(0.0, (float)$sup->fresh()->balance_due, 0.01);

        // Editing balance_due directly when opening payment exists -> 422
        $this->withHeaders($this->authHeaders())->putJson("/api/suppliers/{$sup->id}", [
            'balance_due' => 9999.0,
        ])->assertStatus(422);

        // Deleting supplier when opening payment exists (even with balance_due == 0) -> 422
        $this->withHeaders($this->authHeaders())->deleteJson("/api/suppliers/{$sup->id}")
            ->assertStatus(422);

        // Cost-blind user cannot inject balance_due via bulkImport
        $blindRole = Role::create([
            'name' => 'Supplier Importer',
            'slug' => 'supplier-importer',
            'status' => 'Active',
            'permissions' => ['suppliers.view', 'suppliers.create', 'suppliers.update', 'suppliers.import'],
        ]);
        $blindToken = 'blind-sup-token-' . uniqid();
        User::create([
            'name' => 'Blind Importer',
            'email' => 'blindsup@example.com',
            'password' => Hash::make('StrongPass123!'),
            'role' => 'Supplier Importer',
            'role_id' => $blindRole->id,
            'status' => 'Active',
            'api_token' => hash('sha256', $blindToken),
        ]);
        $this->withHeaders($this->authHeaders($blindToken))->postJson('/api/suppliers/bulk-import', [
            'suppliers' => [[
                'name' => 'Blind Imported Vendor',
                'phone' => '09666777888',
                'balance_due' => 88888.0,
            ]],
        ])->assertStatus(200);
        $importedSup = Supplier::where('phone', '09666777888')->firstOrFail();
        $this->assertEqualsWithDelta(0.0, (float)$importedSup->balance_due, 0.01);

        // Negative opening advance (-5000) + PO due (+8000) => net_due MUST be +3000 (not 8000!)
        $advSup = Supplier::create([
            'name' => 'Advance Vendor',
            'phone' => '09555666777',
            'status' => 'Active',
            'balance_due' => 3000.0,       // -5000 opening + 8000 PO due = 3000
            'opening_balance' => -5000.0,
        ]);
        Purchase::create([
            'reference_no' => 'PO-ADV-01',
            'supplier_id' => $advSup->id,
            'supplier_name' => $advSup->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Received',
            'subtotal' => 8000.0,
            'grand_total' => 8000.0,
            'paid_amount' => 0.0,
            'due_amount' => 8000.0,
            'payment_status' => 'Unpaid',
            'payment_type' => 'Unpaid',
        ]);
        $supRep = $this->withHeaders($this->authHeaders())->getJson('/api/reports/suppliers')->assertStatus(200);
        $advRow = collect($supRep->json('data.suppliers'))->firstWhere('id', $advSup->id);
        $this->assertNotNull($advRow);
        $this->assertEqualsWithDelta(3000.0, (float)$advRow['net_due'], 0.01);

        // Outlet-filtered AP report clearly flags global opening balances excluded
        $outSupRep = $this->withHeaders($this->authHeaders())
            ->getJson("/api/reports/suppliers?warehouse_name=" . urlencode($this->wh1->name))
            ->assertStatus(200);
        $this->assertTrue((bool)$outSupRep->json('data.summary.opening_balances_excluded_by_outlet_filter'));
    }

    /**
     * BUG-022: Single-param DELETE /api/sale-returns/payments/{paymentId}, return_window_days setting + update check,
     * and SaleReturn void audit fields (void_reason, voided_by, voided_at).
     */
    public function test_bug022_sale_return_delete_payment_route_window_setting_and_void_audit(): void
    {
        // 1. Update return_window_days via Settings API (now allowlisted!)
        $this->withHeaders($this->authHeaders())
            ->postJson('/api/settings', ['return_window_days' => '7'])
            ->assertStatus(200);
        $this->assertSame('7', (string)Setting::get('return_window_days'));

        $reg = $this->openRegister($this->wh1);
        $prod = $this->createProductWithStock('SR-22', 100.0, 200.0, 10.0);
        $sale = Sale::create([
            'reference_no' => 'SA-SR-22',
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'date' => now()->subDays(2)->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'subtotal' => 400.0,
            'grand_total' => 400.0,
            'paid_amount' => 400.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $prod->id,
            'product_code' => $prod->code,
            'product_name' => $prod->name,
            'quantity' => 2,
            'base_quantity' => 2,
            'conversion_rate' => 1,
            'unit_price' => 200.0,
            'subtotal' => 400.0,
        ]);

        // Create Sale Return within 7-day window
        $srRes = $this->withHeaders($this->authHeaders())->postJson('/api/sale-returns', [
            'sale_id' => $sale->id,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'cash_register_id' => $reg->id,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 200.0,
            'items' => [[
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'quantity' => 1,
                'unit_price' => 200.0,
            ]],
        ])->assertStatus(201);
        $srId = (int)$srRes->json('data.id');
        $sr = SaleReturn::findOrFail($srId);
        $payRef = $sr->payments[0]['reference_no'];

        // 2. Editing return date beyond 7-day window MUST be blocked with 422!
        $this->withHeaders($this->authHeaders())->putJson("/api/sale-returns/{$srId}", [
            'date' => now()->addDays(15)->format('Y-m-d H:i:s'),
        ])->assertStatus(422);

        // 3. Single-parameter DELETE /api/sale-returns/payments/{paymentRef} MUST work!
        $this->withHeaders($this->authHeaders())
            ->deleteJson("/api/sale-returns/payments/{$payRef}")
            ->assertStatus(200);
        $this->assertEqualsWithDelta(0.0, (float)$sr->fresh()->paid_amount, 0.01);
        $this->assertSame('Unpaid', $sr->fresh()->payment_status);

        // 4. Voiding SaleReturn persists void_reason, voided_by, voided_at!
        $this->withHeaders($this->authHeaders())->putJson("/api/sale-returns/{$srId}", [
            'status' => 'Voided',
            'void_reason' => 'Duplicate entry entered by cashier',
        ])->assertStatus(200);
        $voidedSr = $sr->fresh();
        $this->assertSame('Voided', $voidedSr->status);
        $this->assertSame('Duplicate entry entered by cashier', $voidedSr->void_reason);
        $this->assertSame('Owner Admin', $voidedSr->voided_by);
        $this->assertNotNull($voidedSr->voided_at);
    }

    /**
     * BUG-023: Legacy 'Completed' PO guards, symmetric Opening Stock on Product update,
     * and HTTP 422 when payment_status='Partial' lacks paid_amount.
     */
    public function test_bug023_completed_po_guards_opening_stock_symmetry_and_partial_422(): void
    {
        $prod = $this->createProductWithStock('PO-COMP-23', 100.0, 200.0, 0.0, $this->wh1);

        // 1. Legacy 'Completed' PO can be returned against via PurchaseReturn & blocked from deletion if batch consumed
        $po = Purchase::create([
            'reference_no' => 'PO-LEGACY-COMP',
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->subDays(2)->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'subtotal' => 1000.0,
            'grand_total' => 1000.0,
            'paid_amount' => 1000.0,
            'due_amount' => 0.0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        $poItem = PurchaseItem::create([
            'purchase_id' => $po->id,
            'product_id' => $prod->id,
            'product_code' => $prod->code,
            'product_name' => $prod->name,
            'quantity' => 10,
            'base_quantity' => 10,
            'conversion_rate' => 1,
            'unit_cost' => 100.0,
            'base_unit_cost' => 100.0,
            'subtotal' => 1000.0,
        ]);
        StockBalance::where('warehouse_id', $this->wh1->id)->where('product_id', $prod->id)->update(['quantity' => 10]);
        $prod->update(['stock_quantity' => 10]);
        InventoryBatch::create([
            'warehouse_id' => $this->wh1->id,
            'product_id' => $prod->id,
            'purchase_item_id' => $poItem->id,
            'initial_quantity' => 10,
            'remaining_quantity' => 8, // 2 already consumed!
            'unit_cost' => 100.0,
            'source_type' => 'purchase',
            'source_reference' => $po->reference_no,
            'received_date' => now()->subDays(2)->format('Y-m-d H:i:s'),
            'status' => 'active',
        ]);

        // Deleting consumed legacy 'Completed' PO MUST be blocked with 422!
        $this->withHeaders($this->authHeaders())->deleteJson("/api/purchases/{$po->id}")
            ->assertStatus(422);

        // Creating Purchase Return against legacy 'Completed' PO MUST succeed!
        $this->withHeaders($this->authHeaders())->postJson('/api/purchase-returns', [
            'purchase_reference_no' => $po->reference_no,
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'payment_status' => 'Unpaid',
            'grand_total' => 200.0,
            'items' => [[
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'quantity' => 2,
                'unit_cost' => 100.0,
                'subtotal' => 200.0,
            ]],
        ])->assertStatus(201);

        // 2. ProductCreateService::update opening_stocks creates Opening Stock Purchase symmetrically with create()
        $svc = app(ProductCreateService::class);
        $svc->update($prod->fresh(), [
            'opening_stocks' => [[
                'warehouse_id' => $this->wh2->id,
                'quantity' => 5,
                'unit_type' => 'base',
                'unit_cost' => 120.0,
            ]],
        ]);
        $openPo = Purchase::where('warehouse_id', $this->wh2->id)
            ->where('payment_type', 'Opening Stock')
            ->first();
        $this->assertNotNull($openPo);
        $this->assertEqualsWithDelta(600.0, (float)$openPo->grand_total, 0.01);

        // 3. Sale with payment_status='Partial' and NO paid_amount MUST return 422 (no silent 50% fabrication!)
        $reg = $this->openRegister($this->wh1);
        $this->withHeaders($this->authHeaders())->postJson('/api/sales', [
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'cash_register_id' => $reg->id,
            'customer_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'payment_status' => 'Partial',
            'payment_type' => 'Cash',
            'items' => [[
                'product_id' => $prod->id,
                'product_code' => $prod->code,
                'product_name' => $prod->name,
                'quantity' => 1,
                'unit_price' => 200.0,
                'subtotal' => 200.0,
            ]],
        ])->assertStatus(422);
    }

    /**
     * BUG-027, BUG-029, BUG-030: Outlet delete dependency guard, bulkImport cost/soft-delete guards,
     * /categories/{category}/subcategories filter, unified AD_/TR_ defaults & read-only pos:normalize-returns.
     */
    public function test_bug027_bug029_bug030_outlet_guard_subcategories_and_prefix_immutability(): void
    {
        // BUG-027: Outlet with active stock CANNOT be deleted (HTTP 422); empty unused outlet CAN be deleted
        $this->createProductWithStock('OUT-27', 50.0, 100.0, 4.0, $this->wh2);
        $this->withHeaders($this->authHeaders())->deleteJson("/api/outlets/{$this->wh2->id}")
            ->assertStatus(422);

        $emptyWh = Outlet::create(['name' => 'Temporary Pop-up', 'is_active' => true]);
        $this->withHeaders($this->authHeaders())->deleteJson("/api/outlets/{$emptyWh->id}")
            ->assertStatus(200);

        // BUG-027: Cost-blind ProductController::bulkImport preserves existing product cost
        $prodForImp = $this->createProductWithStock('IMP-27', 750.0, 1200.0, 5.0, $this->wh1);
        $impRole = Role::create([
            'name' => 'Product Clerk',
            'slug' => 'product-clerk',
            'status' => 'Active',
            'permissions' => ['products.view', 'products.import', 'products.update'],
        ]);
        $impToken = 'prod-clerk-token-' . uniqid();
        $impUser = User::create([
            'name' => 'Prod Clerk',
            'email' => 'prodclerk@example.com',
            'password' => Hash::make('StrongPass123!'),
            'role' => 'Product Clerk',
            'role_id' => $impRole->id,
            'status' => 'Active',
            'api_token' => hash('sha256', $impToken),
        ]);
        $impUser->outlets()->sync([$this->wh1->id]);
        $this->withHeaders($this->authHeaders($impToken))->postJson('/api/products/bulk-import', [
            'products' => [[
                'code' => 'IMP-27',
                'name' => 'Updated Name Only',
                'cost_price' => 1.0, // MUST be stripped for cost-blind caller!
                'selling_price' => 1300.0,
            ]],
        ])->assertStatus(200);
        $this->assertEqualsWithDelta(750.0, (float)$prodForImp->fresh()->cost_price, 0.01);

        // BUG-029: GET /api/categories/{category}/subcategories strictly filters by {category}
        $cat2 = ProductCategory::create(['name' => 'Clothing', 'is_active' => true]);
        SubCategory::create(['parent_category_id' => $this->cat->id, 'parent_category_name' => $this->cat->name, 'name' => 'Phones', 'status' => 'Active']);
        SubCategory::create(['parent_category_id' => $cat2->id, 'parent_category_name' => $cat2->name, 'name' => 'Shirts', 'status' => 'Active']);

        $subRes = $this->withHeaders($this->authHeaders())
            ->getJson("/api/categories/{$cat2->id}/subcategories")
            ->assertStatus(200);
        $subNames = collect($subRes->json('data'))->pluck('name')->all();
        $this->assertSame(['Shirts'], $subNames);

        // BUG-030: Default Adjustment & Transfer prefixes unified to AD_ and TR_
        $adjCodeRes = $this->withHeaders($this->authHeaders())->getJson('/api/adjustments/generate-code')->assertStatus(200);
        $trfCodeRes = $this->withHeaders($this->authHeaders())->getJson('/api/transfers/generate-code')->assertStatus(200);
        $this->assertStringStartsWith('AD_', (string)$adjCodeRes->json('code'));
        $this->assertStringStartsWith('TR_', (string)$trfCodeRes->json('code'));

        // BUG-030: pos:normalize-returns is strictly audit-only and NEVER mutates historical voucher codes
        $histPr = PurchaseReturn::create([
            'reference_no' => 'LEGACY-PR-999',
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->name,
            'warehouse_id' => $this->wh1->id,
            'warehouse_name' => $this->wh1->name,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'grand_total' => 100.0,
            'paid_amount' => 0.0,
            'due_amount' => 100.0,
            'payment_status' => 'Unpaid',
        ]);
        Artisan::call('pos:normalize-returns');
        $this->assertSame('LEGACY-PR-999', $histPr->fresh()->reference_no);
    }
}
