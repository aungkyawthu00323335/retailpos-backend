<?php

namespace Tests\Feature;

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Sale;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Senior Accounting Audit Test Suite for Per-Product Line-Item Discounts
 * across Quotations, Sales, Purchases (IAS 2 FIFO), Sale Returns,
 * Daily Sales Z-Report, P&L, and CSV Exports.
 */
class LineItemDiscountAccountingAuditTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;
    private User $admin;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outlet = Outlet::create([
            'name' => 'Main Branch Outlet',
            'code' => 'MBO-01',
            'status' => 'Active',
        ]);

        $this->admin = User::create([
            'user_id' => 'USR-DISC-ADMIN',
            'name' => 'Senior Accountant',
            'email' => 'acct@retailpos.test',
            'password' => bcrypt('password123'),
            'role' => 'Super Admin',
            'branch' => $this->outlet->name,
            'status' => 'active',
            'api_token' => 'line_disc_audit_token_001',
        ]);

        $this->product = Product::create([
            'code' => 'DISC-PROD-01',
            'name' => 'Premium Coffee Beans',
            'sku' => 'DISC-PROD-01',
            'barcode' => 'DISC-PROD-01',
            'cost_price' => 5000.00,
            'purchase_price' => 5000.00,
            'selling_price' => 10000.00,
            'stock_quantity' => 100.0,
            'unit_name' => 'Pack',
            'status' => 'Active',
        ]);

        StockBalance::create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->outlet->id,
            'quantity' => 100.0,
        ]);
    }

    public function test_quotation_line_discount_reconciles_tax_exclusive_totals_export_and_sale_conversion(): void
    {
        // Gross: 2 * 10,000 = 20,000 | Item Discount: 1,500 | Tax-Excl Base: 18,500
        // Order Discount: 500 | Taxable Base: 18,000 | Tax 5%: 900 | Shipping: 1,000
        // Grand Total = 18,500 - 500 + 900 + 1,000 = 19,900.00
        $res = $this->withToken($this->admin->api_token)->postJson('/api/quotations', [
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => '2026-12-02 10:00:00',
            'expiry_date' => '2026-12-31',
            'status' => 'Sent',
            'tax_rate' => 5.0,
            'discount' => 500.0,
            'shipping' => 1000.0,
            'grand_total' => 19900.0,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'product_code' => $this->product->code,
                    'product_name' => $this->product->name,
                    'unit_name' => 'Pack',
                    'quantity' => 2.0,
                    'unit_price' => 10000.0,
                    'discount' => 1500.0,
                    'tax' => 0.0,
                    'subtotal' => 18500.0,
                ],
            ],
        ]);

        $res->assertStatus(201);
        $quoId = (int) $res->json('data.id');
        $this->assertEquals(19900.0, (float) $res->json('data.grand_total'));
        $this->assertEquals(900.0, (float) $res->json('data.tax_amount'));
        $this->assertEquals(500.0, (float) $res->json('data.discount'));
        $this->assertEquals(1500.0, (float) $res->json('data.items.0.discount'));
        $this->assertEquals(18500.0, (float) $res->json('data.items.0.subtotal'));

        // Verify Quotation CSV export includes Item Discounts column & exact 1500 total
        $csv = $this->withToken($this->admin->api_token)->get('/api/quotations/export')->streamedContent();
        $this->assertStringContainsString('Item Discounts', $csv);
        $this->assertStringContainsString(',1500', $csv);

        // Convert Quotation -> Sale directly via API and verify line discount transfers 1:1
        $conv = $this->withToken($this->admin->api_token)->postJson("/api/quotations/{$quoId}/convert-to-sale", [
            'payment_type' => 'Cash',
            'paid_amount' => 19900.0,
        ]);
        $conv->assertStatus(201);
        $this->assertEquals(19900.0, (float) $conv->json('data.sale.grand_total'));
        $this->assertEquals(1500.0, (float) $conv->json('data.sale.items.0.discount'));
        $this->assertEquals(18500.0, (float) $conv->json('data.sale.items.0.subtotal'));
    }

    public function test_sale_line_discount_reconciles_z_report_pnl_export_and_return_refund_cap(): void
    {
        // Sale: Qty 3 * 10,000 = 30,000 | Item Discount = 3,000 -> Line Subtotal = 27,000
        // Order Discount = 1,000 | Tax 0% | Grand Total = 26,000 (Total Discounts = 4,000)
        $saleRes = $this->withToken($this->admin->api_token)->postJson('/api/sales', [
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => '2026-12-02 11:00:00',
            'status' => 'Completed',
            'discount' => 1000.0,
            'tax_rate' => 0.0,
            'shipping' => 0.0,
            'subtotal' => 27000.0,
            'grand_total' => 26000.0,
            'paid_amount' => 26000.0,
            'payment_type' => 'Cash',
            'payment_status' => 'Paid',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'product_code' => $this->product->code,
                    'product_name' => $this->product->name,
                    'unit_name' => 'Pack',
                    'quantity' => 3.0,
                    'unit_price' => 10000.0,
                    'discount' => 3000.0,
                    'tax' => 0.0,
                    'subtotal' => 27000.0,
                ],
            ],
        ]);
        $saleRes->assertStatus(201);
        $saleId = (int) $saleRes->json('data.id');
        $saleRef = (string) $saleRes->json('data.reference_no');
        $this->assertEquals(27000.0, (float) $saleRes->json('data.subtotal'));
        $this->assertEquals(26000.0, (float) $saleRes->json('data.grand_total'));

        // 1. P&L recognizes net revenue = 26,000 (after BOTH 3,000 line disc & 1,000 order disc)
        $pl = $this->withToken($this->admin->api_token)->getJson('/api/reports/profit-loss?start_date=2026-12-02&end_date=2026-12-02');
        $pl->assertStatus(200);
        $this->assertEquals(26000.0, (float) $pl->json('data.total_net_sales'));

        // 2. Daily Register / Z-Report includes BOTH order discount (1,000) + line discount (3,000) = 4,000
        $zRep = $this->withToken($this->admin->api_token)->getJson('/api/reports/z-report?start_date=2026-12-02&end_date=2026-12-02');
        $zRep->assertStatus(200);
        $rows = $zRep->json('data') ?? [];
        $this->assertNotEmpty($rows);
        $this->assertEquals(4000.0, (float) ($rows[0]['discounts'] ?? 0.0));

        // 3. Sale CSV export exposes Item Discounts column = 3000 alongside Order Discount = 1000
        $csv = $this->withToken($this->admin->api_token)->get('/api/sales/export')->streamedContent();
        $this->assertStringContainsString('Item Discounts', $csv);
        $this->assertStringContainsString(',3000', $csv);

        // 4. Sale Return blocks attempting to refund undiscounted 10,000 for 1 returned unit (net sold = 9,000/unit)
        $badReturn = $this->withToken($this->admin->api_token)->postJson('/api/sale-returns', [
            'sale_id' => $saleId,
            'sale_reference_no' => $saleRef,
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => '2026-12-02 12:00:00',
            'status' => 'Completed',
            'payment_type' => 'Cash',
            'paid_amount' => 10000.0,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'product_code' => $this->product->code,
                    'product_name' => $this->product->name,
                    'unit_name' => 'Pack',
                    'quantity' => 1.0,
                    'unit_price' => 10000.0,
                    'discount' => 0.0,
                ],
            ],
        ]);
        $badReturn->assertStatus(422);

        // Pro-rated line discount (1,000 off 1 returned unit -> net 9,000) + pro-rated order discount (333.33) -> 8,666.67 succeeds cleanly
        $goodReturn = $this->withToken($this->admin->api_token)->postJson('/api/sale-returns', [
            'sale_id' => $saleId,
            'sale_reference_no' => $saleRef,
            'customer_name' => 'Walk-in Customer',
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => '2026-12-02 12:05:00',
            'status' => 'Completed',
            'payment_type' => 'Cash',
            'discount' => 333.33,
            'paid_amount' => 8666.67,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'product_code' => $this->product->code,
                    'product_name' => $this->product->name,
                    'unit_name' => 'Pack',
                    'quantity' => 1.0,
                    'unit_price' => 10000.0,
                    'discount' => 1000.0,
                ],
            ],
        ]);
        $goodReturn->assertStatus(201);
        $this->assertEquals(8666.67, (float) $goodReturn->json('data.grand_total'));
    }

    public function test_purchase_line_trade_discount_reduces_ias2_fifo_landed_cost_and_exports_cleanly(): void
    {
        $supplier = Supplier::create([
            'name' => 'Myanmar Coffee Co.',
            'phone' => '0911122233',
            'status' => 'Active',
        ]);

        // Fresh product with 0 stock so FIFO layer comes purely from this discounted purchase
        $freshProd = Product::create([
            'code' => 'PO-DISC-01',
            'name' => 'Matcha Powder',
            'sku' => 'PO-DISC-01',
            'barcode' => 'PO-DISC-01',
            'cost_price' => 0.0,
            'purchase_price' => 0.0,
            'selling_price' => 15000.0,
            'stock_quantity' => 0.0,
            'unit_name' => 'Tin',
            'status' => 'Active',
        ]);

        // Purchase 10 tins @ 5,000 = 50,000 | Per-item supplier trade discount = 5,000
        // IAS 2 Net Landed Cost = 45,000 -> 4,500 / tin!
        $poRes = $this->withToken($this->admin->api_token)->postJson('/api/purchases', [
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'warehouse_id' => $this->outlet->id,
            'warehouse_name' => $this->outlet->name,
            'date' => '2026-12-02 09:00:00',
            'status' => 'Received',
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
            'paid_amount' => 45000.0,
            'discount' => 0.0,
            'grand_total' => 45000.0,
            'items' => [
                [
                    'product_id' => $freshProd->id,
                    'product_code' => $freshProd->code,
                    'product_name' => $freshProd->name,
                    'unit_name' => 'Tin',
                    'quantity' => 10.0,
                    'unit_cost' => 5000.0,
                    'discount' => 5000.0,
                    'tax' => 0.0,
                    'subtotal' => 45000.0,
                ],
            ],
        ]);
        $poRes->assertStatus(201);
        $this->assertEquals(45000.0, (float) $poRes->json('data.grand_total'));

        // Verify FIFO inventory batch unit_cost is 4,500 (IAS 2 net of line trade discount!)
        $batch = DB::table('inventory_batches')->where('product_id', $freshProd->id)->first();
        $this->assertNotNull($batch);
        $this->assertEquals(4500.0, round((float) $batch->unit_cost, 2));

        // Verify Purchase CSV export includes Item Discounts column = 5000
        $csv = $this->withToken($this->admin->api_token)->get('/api/purchases/export')->streamedContent();
        $this->assertStringContainsString('Item Discounts', $csv);
        $this->assertStringContainsString(',5000', $csv);
    }
}
