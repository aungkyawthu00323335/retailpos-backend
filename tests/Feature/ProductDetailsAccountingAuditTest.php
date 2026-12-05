<?php

namespace Tests\Feature;

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductDetailsAccountingAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $costBlindClerk;
    private Outlet $wh1;
    private Outlet $wh2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wh1 = Outlet::create([
            'name' => 'defaultwarehouse',
            'code' => 'WH-01',
            'is_active' => true,
        ]);
        $this->wh2 = Outlet::create([
            'name' => 'Yangon Central Branch',
            'code' => 'WH-02',
            'is_active' => true,
        ]);

        $adminRole = Role::create([
            'name' => 'Super Admin',
            'slug' => 'super-admin',
            'permissions' => ['*'],
            'status' => 'Active',
        ]);
        $clerkRole = Role::create([
            'name' => 'Sales Clerk',
            'slug' => 'sales-clerk',
            'permissions' => ['products.view', 'products.update'],
            'status' => 'Active',
        ]);

        $this->admin = User::create([
            'name' => 'Admin Auditor',
            'email' => 'admin.audit@test.local',
            'password' => bcrypt('password'),
            'role' => 'Super Admin',
            'role_id' => $adminRole->id,
            'status' => 'Active',
            'api_token' => hash('sha256', 'admin-audit-token'),
        ]);

        $this->costBlindClerk = User::create([
            'name' => 'Cost Blind Clerk',
            'email' => 'clerk.audit@test.local',
            'password' => bcrypt('password'),
            'role' => 'Sales Clerk',
            'role_id' => $clerkRole->id,
            'status' => 'Active',
            'api_token' => hash('sha256', 'clerk-audit-token'),
        ]);
    }

    public function test_product_show_returns_authoritative_fifo_valuation_zero_stock_variant_and_low_query_count(): void
    {
        $createRes = $this->withToken('admin-audit-token')->postJson('/api/products', [
            'name' => 'Ceramic Coffee Mug [Audit]',
            'code' => 'PRD-99001',
            'sku' => 'PRD-99001',
            'category_name' => 'Kitchen',
            'brand_name' => 'Sony',
            'unit_name' => 'Stick Base',
            'sale_unit' => 'Pack of 3',
            'purchase_unit' => 'Master Carton',
            'cost_price' => 18300,
            'selling_price' => 25300,
            'stock_alert' => 15,
            'has_variants' => true,
            'variants' => [
                [
                    'name' => 'Solid / Regular',
                    'sku' => 'VAR-99001-01',
                    'cost_price' => 18300,
                    'selling_price' => 25300,
                    'retail_prices' => [25300, 25100],
                    'wholesale_price' => 22000,
                    'wholesale_prices' => [22000, 21900],
                    'attribute_values' => [
                        ['attribute_name' => 'Pattern', 'attribute_value' => 'Solid'],
                        ['attribute_name' => 'Fit', 'attribute_value' => 'Regular'],
                    ],
                ],
                [
                    'name' => 'Striped / Relaxed',
                    'sku' => 'VAR-99001-02',
                    'cost_price' => 18900,
                    'selling_price' => 26100,
                    'retail_prices' => [26100, 25900],
                    'wholesale_price' => 22700,
                    'wholesale_prices' => [22700],
                    'attribute_values' => [
                        ['attribute_name' => 'Pattern', 'attribute_value' => 'Striped'],
                        ['attribute_name' => 'Fit', 'attribute_value' => 'Relaxed'],
                    ],
                ],
                [
                    'name' => 'Plain / Slim',
                    'sku' => 'VAR-99001-03',
                    'cost_price' => 19000,
                    'selling_price' => 26500,
                    'retail_prices' => [26500],
                    'wholesale_price' => 23000,
                    'wholesale_prices' => [23000],
                    'attribute_values' => [
                        ['attribute_name' => 'Pattern', 'attribute_value' => 'Plain'],
                        ['attribute_name' => 'Fit', 'attribute_value' => 'Slim'],
                    ],
                ],
            ],
            'unit_links' => [
                ['unit_type' => 'sale', 'unit_name' => 'Stick Base', 'conversion_rate' => 1, 'is_default' => true],
                ['unit_type' => 'sale', 'unit_name' => 'Pack of 3', 'conversion_rate' => 6, 'is_default' => false],
                ['unit_type' => 'purchase', 'unit_name' => 'Master Carton', 'conversion_rate' => 12, 'is_default' => true],
            ],
            'opening_stocks' => [
                ['warehouse_id' => $this->wh1->id, 'variant_sku' => 'VAR-99001-01', 'quantity' => 300, 'unit_type' => 'base'],
                ['warehouse_id' => $this->wh2->id, 'variant_sku' => 'VAR-99001-01', 'quantity' => 180, 'unit_type' => 'base'],
                ['warehouse_id' => $this->wh1->id, 'variant_sku' => 'VAR-99001-02', 'quantity' => 300, 'unit_type' => 'base'],
                ['warehouse_id' => $this->wh2->id, 'variant_sku' => 'VAR-99001-02', 'quantity' => 180, 'unit_type' => 'base'],
            ],
        ]);
        $createRes->assertStatus(201);
        $productId = (int) $createRes->json('data.id');

        // Simulate stale cached products.stock_quantity drift — show() MUST reconcile from stock_balances!
        DB::table('products')->where('id', $productId)->update(['stock_quantity' => 9999]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $showRes = $this->withToken('admin-audit-token')->getJson("/api/products/{$productId}");
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $showRes->assertStatus(200);
        $data = $showRes->json('data');

        // Authoritative reconciled stock = 480 + 480 + 0 = 960 (NOT stale 9999!)
        $this->assertEquals(960.0, (float) $data['stock_quantity']);
        // Exact FIFO cost valuation = 480*18300 + 480*18900 = 8,784,000 + 9,072,000 = 17,856,000
        $this->assertEquals(17856000.0, (float) $data['inventory_cost_value']);
        $this->assertEquals(18600.0, (float) $data['average_unit_cost']);
        $this->assertEquals('fifo', $data['valuation_method']);

        $variantsBySku = collect($data['variants'])->keyBy('sku');
        $this->assertEquals(480.0, (float) $variantsBySku['VAR-99001-01']['stock_quantity']);
        $this->assertEquals(8784000.0, (float) $variantsBySku['VAR-99001-01']['inventory_cost_value']);
        $this->assertEquals('defaultwarehouse', $variantsBySku['VAR-99001-01']['warehouse_stocks'][0]['warehouse_name']);

        $this->assertEquals(480.0, (float) $variantsBySku['VAR-99001-02']['stock_quantity']);
        $this->assertEquals(9072000.0, (float) $variantsBySku['VAR-99001-02']['inventory_cost_value']);

        // Zero-stock variant MUST report 0 stock & empty warehouse_stocks (never inherit parent stock!)
        $this->assertEquals(0.0, (float) $variantsBySku['VAR-99001-03']['stock_quantity']);
        $this->assertEquals(0.0, (float) $variantsBySku['VAR-99001-03']['inventory_cost_value']);
        $this->assertEmpty($variantsBySku['VAR-99001-03']['warehouse_stocks']);

        // Lean query count: auth + product + variants + values + images + unitLinks + stockBalances + outlets + fifo (<= 11 incl. middleware)
        $this->assertLessThanOrEqual(11, count($queries), 'GET /api/products/{id} should avoid duplicate stock/outlet queries.');

        // RBAC Security Check: Cost-blind clerk MUST receive null for ALL cost & valuation fields
        $maskedRes = $this->withToken('clerk-audit-token')->getJson("/api/products/{$productId}");
        $maskedRes->assertStatus(200);
        $masked = $maskedRes->json('data');

        $this->assertNull($masked['cost_price']);
        $this->assertNull($masked['purchase_price']);
        $this->assertNull($masked['inventory_cost_value']);
        $this->assertNull($masked['average_unit_cost']);
        $this->assertNull($masked['valuation_method']);
        foreach ($masked['variants'] as $v) {
            $this->assertNull($v['cost_price']);
            $this->assertNull($v['inventory_cost_value']);
            $this->assertNull($v['fifo_unit_cost']);
        }
    }

    public function test_update_adding_new_variation_returns_live_warehouse_stocks_and_zero_for_new_variant(): void
    {
        $createRes = $this->withToken('admin-audit-token')->postJson('/api/products', [
            'name' => 'Shirt [Update Audit]',
            'code' => 'PRD-99002',
            'sku' => 'PRD-99002',
            'category_name' => 'Apparel',
            'brand_name' => 'Basic',
            'unit_name' => 'Piece',
            'cost_price' => 5000,
            'selling_price' => 9000,
            'stock_alert' => 15,
            'has_variants' => true,
            'variants' => [
                [
                    'name' => 'Color - Red',
                    'sku' => 'VAR-99002-01',
                    'cost_price' => 5000,
                    'selling_price' => 9000,
                    'retail_prices' => [9000],
                    'attribute_values' => [
                        ['attribute_name' => 'Color', 'attribute_value' => 'Red'],
                    ],
                ],
            ],
            'opening_stocks' => [
                ['warehouse_id' => $this->wh1->id, 'variant_sku' => 'VAR-99002-01', 'quantity' => 50, 'unit_type' => 'base'],
            ],
        ]);
        $createRes->assertStatus(201);
        $created = $createRes->json('data');
        $productId = (int) $created['id'];
        $existingVar = $created['variants'][0];

        $updateRes = $this->withToken('admin-audit-token')->putJson("/api/products/{$productId}", [
            'name' => 'Shirt [Update Audit]',
            'code' => 'PRD-99002',
            'sku' => 'PRD-99002',
            'stock_alert' => 15,
            'has_variants' => true,
            'variants' => [
                [
                    'id' => $existingVar['id'],
                    'name' => $existingVar['name'],
                    'sku' => $existingVar['sku'],
                    'cost_price' => 5000,
                    'selling_price' => 9000,
                    'retail_prices' => [9000],
                    'values' => $existingVar['values'],
                ],
                [
                    'name' => 'Color - Blue',
                    'sku' => 'VAR-99002-02',
                    'cost_price' => 5200,
                    'selling_price' => 9500,
                    'retail_prices' => [9500],
                    'values' => [
                        ['attribute_name' => 'Color', 'attribute_value' => 'Blue'],
                    ],
                ],
            ],
        ]);
        $updateRes->assertStatus(200);
        $updated = $updateRes->json('data');

        $this->assertEquals(50.0, (float) $updated['stock_quantity']);
        $this->assertEquals(15.0, (float) $updated['stock_alert']);
        $this->assertEquals(250000.0, (float) $updated['inventory_cost_value']);
        $this->assertNotEmpty($updated['warehouse_stocks']);

        $bySku = collect($updated['variants'])->keyBy('sku');
        $this->assertEquals(50.0, (float) $bySku['VAR-99002-01']['stock_quantity']);
        $this->assertEquals(0.0, (float) $bySku['VAR-99002-02']['stock_quantity']);
    }
}
