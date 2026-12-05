<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\ProductUnitLink;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseUnit;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleUnit;
use App\Models\SubCategory;
use App\Models\User;
use App\Models\Variation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class Catalog7SearchFilterAccountingTest extends TestCase
{
    use RefreshDatabase;

    private function createCatalogAdmin(): User
    {
        $role = Role::create([
            'name' => 'Catalog Accounting Admin',
            'slug' => 'catalog-acct-admin-' . Str::lower(Str::random(5)),
            'permissions' => [
                'units.view', 'units.create', 'units.update', 'units.delete',
                'product_categories.view', 'product_categories.create', 'product_categories.update', 'product_categories.delete',
                'sub_categories.view', 'sub_categories.create', 'sub_categories.update', 'sub_categories.delete',
                'variations.view', 'variations.create', 'variations.update', 'variations.delete',
                'brands.view', 'brands.create', 'brands.update', 'brands.delete',
                'products.view', 'products.create', 'products.update', 'products.delete',
            ],
        ]);

        return User::create([
            'name' => 'Senior Auditor',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'role' => 'Catalog Accounting Admin',
            'api_token' => Str::random(40),
            'is_active' => true,
        ]);
    }

    public function test_all_seven_modules_support_multi_token_wildcard_safe_search_and_status_filters(): void
    {
        $user = $this->createCatalogAdmin();
        $headers = ['Authorization' => 'Bearer ' . $user->api_token];

        // 1. Product Category
        $cat1 = ProductCategory::create(['name' => 'Pet Supplies 0673', 'description' => '100% Natural', 'status' => 'Active']);
        $cat2 = ProductCategory::create(['name' => 'Office Goods', 'description' => 'Standard items', 'status' => 'Inactive']);

        // 2. Sub Category
        $sub1 = SubCategory::create([
            'parent_category_id' => $cat1->id,
            'parent_category_name' => $cat1->name,
            'name' => 'Organic Condiments 1000',
            'description' => '50_pack special',
            'status' => 'Active',
        ]);
        SubCategory::create([
            'parent_category_id' => $cat2->id,
            'parent_category_name' => $cat2->name,
            'name' => 'Staplers',
            'description' => 'Metal',
            'status' => 'Inactive',
        ]);

        // 3. Brand
        Brand::create(['name' => 'LG Electronics 1000', 'code' => 'BRD-LG-1000', 'description' => 'Home appliances', 'status' => 'Active']);
        Brand::create(['name' => 'Sony Audio', 'code' => 'BRD-SN-200', 'description' => 'Headphones', 'status' => 'Inactive']);

        // 4. Variation
        Variation::create(['name' => 'Limited Edition 1000', 'variation_types' => ['Gold', 'Platinum'], 'status' => 'Active']);
        Variation::create(['name' => 'Size Chart', 'variation_types' => ['Small', 'Large'], 'status' => 'Inactive']);

        // 5. Base Unit
        $bu1 = ProductUnit::create(['name' => 'Piece Base 101', 'description' => 'Single piece 100%', 'status' => 'Active']);
        $bu2 = ProductUnit::create(['name' => 'Liter Base 202', 'description' => 'Volume unit', 'status' => 'Inactive']);

        // 6. Sale Unit
        SaleUnit::create(['name' => 'Retail Box 101', 'base_unit_id' => $bu1->id, 'base_unit_name' => $bu1->name, 'description' => '12 pcs pack', 'status' => 'Active']);
        SaleUnit::create(['name' => 'Bulk Tank 202', 'base_unit_id' => $bu2->id, 'base_unit_name' => $bu2->name, 'description' => '20L drum', 'status' => 'Inactive']);

        // 7. Purchase Unit
        PurchaseUnit::create(['name' => 'Master Carton 101', 'base_unit_id' => $bu1->id, 'base_unit_name' => $bu1->name, 'description' => 'Wholesale box', 'status' => 'Active']);
        PurchaseUnit::create(['name' => 'Barrel Drum 202', 'base_unit_id' => $bu2->id, 'base_unit_name' => $bu2->name, 'description' => 'Liquid import', 'status' => 'Inactive']);

        // Multi-token search (non-adjacent words & cross-column tokens)
        $this->getJson('/api/product-categories?page=1&per_page=50&search=' . urlencode('Pet 0673'), $headers)
            ->assertStatus(200)->assertJsonPath('total', 1);
        $this->getJson('/api/sub-categories?page=1&per_page=50&search=' . urlencode('Pet 1000'), $headers)
            ->assertStatus(200)->assertJsonPath('total', 1);
        $this->getJson('/api/brands?page=1&per_page=50&search=' . urlencode('BRD LG 1000'), $headers)
            ->assertStatus(200)->assertJsonPath('total', 1);
        $this->getJson('/api/variations?page=1&per_page=50&search=' . urlencode('Edition Platinum'), $headers)
            ->assertStatus(200)->assertJsonPath('total', 1);
        $this->getJson('/api/product-units?page=1&per_page=50&search=' . urlencode('Piece 101'), $headers)
            ->assertStatus(200)->assertJsonPath('total', 1);
        $this->getJson('/api/sale-units?page=1&per_page=50&search=' . urlencode('Box Piece'), $headers)
            ->assertStatus(200)->assertJsonPath('total', 1);
        $this->getJson('/api/purchase-units?page=1&per_page=50&search=' . urlencode('Carton Piece'), $headers)
            ->assertStatus(200)->assertJsonPath('total', 1);

        // SQL wildcard safety: literal '%' and '_' do NOT match arbitrary records
        $this->getJson('/api/product-categories?page=1&per_page=50&search=' . urlencode('100%'), $headers)
            ->assertStatus(200)->assertJsonPath('total', 1);
        $this->getJson('/api/sub-categories?page=1&per_page=50&search=' . urlencode('50_pack'), $headers)
            ->assertStatus(200)->assertJsonPath('total', 1);
        $this->getJson('/api/brands?page=1&per_page=50&search=' . urlencode('%'), $headers)
            ->assertStatus(200)->assertJsonPath('total', 0);

        // Status filtering across all 7 modules (case-insensitive)
        foreach ([
            'product-categories',
            'sub-categories',
            'brands',
            'variations',
            'product-units',
            'sale-units',
            'purchase-units',
        ] as $endpoint) {
            $this->getJson("/api/{$endpoint}?page=1&per_page=50&status=active", $headers)
                ->assertStatus(200)->assertJsonPath('total', 1);
            $this->getJson("/api/{$endpoint}?page=1&per_page=50&status=INACTIVE", $headers)
                ->assertStatus(200)->assertJsonPath('total', 1);
        }

        // SubCategory parent filter (by name and by ID) + compact=1
        $this->getJson('/api/sub-categories?page=1&per_page=50&parent_category=' . urlencode($cat1->name), $headers)
            ->assertStatus(200)->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $sub1->id);
        $this->getJson('/api/sub-categories?compact=1&parent_category=' . urlencode($cat1->name), $headers)
            ->assertStatus(200)->assertJsonCount(1, 'data');

        // SaleUnit & PurchaseUnit base_unit filter (by ID and by name)
        $this->getJson("/api/sale-units?page=1&per_page=50&base_unit_id={$bu1->id}", $headers)
            ->assertStatus(200)->assertJsonPath('total', 1)->assertJsonPath('data.0.name', 'Retail Box 101');
        $this->getJson('/api/sale-units?page=1&per_page=50&base_unit=' . urlencode($bu2->name), $headers)
            ->assertStatus(200)->assertJsonPath('total', 1)->assertJsonPath('data.0.name', 'Bulk Tank 202');

        $this->getJson("/api/purchase-units?page=1&per_page=50&base_unit_id={$bu1->id}", $headers)
            ->assertStatus(200)->assertJsonPath('total', 1)->assertJsonPath('data.0.name', 'Master Carton 101');
        $this->getJson('/api/purchase-units?page=1&per_page=50&base_unit=' . urlencode($bu2->name), $headers)
            ->assertStatus(200)->assertJsonPath('total', 1)->assertJsonPath('data.0.name', 'Barrel Drum 202');
    }

    public function test_senior_accounting_guards_soft_deletes_voids_parent_links_and_rename_cascades(): void
    {
        $user = $this->createCatalogAdmin();
        $headers = ['Authorization' => 'Bearer ' . $user->api_token];

        // 1. Category with child SubCategory cannot be deleted (even with 0 products)
        $cat = ProductCategory::create(['name' => 'Beverages', 'status' => 'Active']);
        $subRes = $this->postJson('/api/sub-categories', [
            'parent_category_name' => 'Beverages', // omit parent_category_id -> must auto-resolve!
            'name' => 'Soft Drinks',
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $this->assertSame($cat->id, $subRes->json('data.parent_category_id'));
        $this->assertSame('Beverages', $subRes->json('data.parent_category_name'));
        $subId = $subRes->json('data.id');

        $this->deleteJson("/api/product-categories/{$cat->id}", [], $headers)
            ->assertStatus(422);

        // Removing child sub-category unlocks category deletion
        $this->deleteJson("/api/sub-categories/{$subId}", [], $headers)->assertStatus(200);
        $this->deleteJson("/api/product-categories/{$cat->id}", [], $headers)->assertStatus(200);

        // 2. Setup units + variation + live & soft-deleted products + completed vs cancelled transactions
        $baseUnit = ProductUnit::create(['name' => 'Piece', 'status' => 'Active']);
        $saleUnit = SaleUnit::create([
            'name' => 'Pack 6',
            'base_unit_id' => $baseUnit->id,
            'base_unit_name' => $baseUnit->name,
            'status' => 'Active',
        ]);
        $purchaseUnit = PurchaseUnit::create([
            'name' => 'Case 24',
            'base_unit_id' => $baseUnit->id,
            'base_unit_name' => $baseUnit->name,
            'status' => 'Active',
        ]);
        $variationOnlyDeleted = Variation::create([
            'name' => 'Legacy Flavor',
            'variation_types' => ['Mint'],
            'status' => 'Active',
        ]);

        $liveProduct = Product::create([
            'name' => 'Live Drink',
            'code' => 'PRD-LIVE-01',
            'barcode_symbology' => 'Code 128',
            'base_unit_id' => $baseUnit->id,
            'unit_name' => $baseUnit->name,
            'sale_unit_id' => $saleUnit->id,
            'sale_unit' => $saleUnit->name,
            'purchase_unit_id' => $purchaseUnit->id,
            'purchase_unit' => $purchaseUnit->name,
            'cost_price' => 500,
            'selling_price' => 800,
            'stock_alert' => 5,
            'has_variants' => false,
            'status' => 'Active',
            'is_active' => true,
        ]);

        $deletedProduct = Product::create([
            'name' => 'Soft Deleted Drink',
            'code' => 'PRD-DEL-01',
            'barcode_symbology' => 'Code 128',
            'base_unit_id' => $baseUnit->id,
            'unit_name' => $baseUnit->name,
            'sale_unit_id' => $saleUnit->id,
            'sale_unit' => $saleUnit->name,
            'purchase_unit_id' => $purchaseUnit->id,
            'purchase_unit' => $purchaseUnit->name,
            'cost_price' => 500,
            'selling_price' => 800,
            'stock_alert' => 5,
            'has_variants' => true,
            'status' => 'Active',
            'is_active' => true,
        ]);

        // Attach variation ONLY to the soft-deleted product
        $delVariantId = DB::table('product_variants')->insertGetId([
            'product_id' => $deletedProduct->id,
            'sku' => 'PRD-DEL-01-MINT',
            'name' => 'Mint',
            'cost_price' => 500,
            'selling_price' => 800,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_variant_values')->insert([
            'product_variant_id' => $delVariantId,
            'attribute_name' => 'Legacy Flavor',
            'attribute_value' => 'Mint',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Attach unit links: active link on live product, inactive link on live product, active link on soft-deleted product
        $liveSaleLink = ProductUnitLink::create([
            'product_id' => $liveProduct->id,
            'unit_type' => 'sale',
            'unit_id' => $saleUnit->id,
            'unit_name' => $saleUnit->name,
            'conversion_rate' => 6,
            'is_default' => true,
            'is_active' => true,
        ]);
        $livePurchaseLink = ProductUnitLink::create([
            'product_id' => $liveProduct->id,
            'unit_type' => 'purchase',
            'unit_id' => $purchaseUnit->id,
            'unit_name' => $purchaseUnit->name,
            'conversion_rate' => 24,
            'is_default' => true,
            'is_active' => true,
        ]);
        ProductUnitLink::create([
            'product_id' => $deletedProduct->id,
            'unit_type' => 'sale',
            'unit_id' => $saleUnit->id,
            'unit_name' => $saleUnit->name,
            'conversion_rate' => 6,
            'is_default' => false,
            'is_active' => true,
        ]);

        // Soft-delete the second product
        $deletedProduct->delete();

        // Create 1 Completed sale + 1 Cancelled sale using saleUnit
        $completedSale = Sale::create([
            'reference_no' => 'SL-COMP-01',
            'customer_name' => 'Walk-in Customer',
            'warehouse_name' => 'Main Warehouse',
            'date' => now()->toDateString(),
            'status' => 'Completed',
            'subtotal' => 800,
            'grand_total' => 800,
            'paid_amount' => 800,
            'due_amount' => 0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        SaleItem::create([
            'sale_id' => $completedSale->id,
            'product_id' => $liveProduct->id,
            'product_name' => $liveProduct->name,
            'product_code' => $liveProduct->code,
            'unit_id' => $saleUnit->id,
            'unit_name' => $saleUnit->name,
            'quantity' => 1,
            'price' => 800,
            'subtotal' => 800,
        ]);
        $cancelledSale = Sale::create([
            'reference_no' => 'SL-VOID-01',
            'customer_name' => 'Walk-in Customer',
            'warehouse_name' => 'Main Warehouse',
            'date' => now()->toDateString(),
            'status' => 'Cancelled',
            'subtotal' => 800,
            'grand_total' => 800,
            'paid_amount' => 0,
            'due_amount' => 0,
            'payment_status' => 'Unpaid',
            'payment_type' => 'Cash',
        ]);
        SaleItem::create([
            'sale_id' => $cancelledSale->id,
            'product_id' => $liveProduct->id,
            'product_name' => $liveProduct->name,
            'product_code' => $liveProduct->code,
            'unit_id' => $saleUnit->id,
            'unit_name' => $saleUnit->name,
            'quantity' => 1,
            'price' => 800,
            'subtotal' => 800,
        ]);

        // Create 1 Received purchase + 1 Void purchase using purchaseUnit
        $receivedPurchase = Purchase::create([
            'reference_no' => 'PU-RECV-01',
            'supplier_name' => 'Test Supplier',
            'warehouse_name' => 'Main Warehouse',
            'date' => now()->toDateString(),
            'status' => 'Received',
            'grand_total' => 500,
            'paid_amount' => 500,
            'due_amount' => 0,
            'payment_status' => 'Paid',
            'payment_type' => 'Cash',
        ]);
        PurchaseItem::create([
            'purchase_id' => $receivedPurchase->id,
            'product_id' => $liveProduct->id,
            'product_name' => $liveProduct->name,
            'product_code' => $liveProduct->code,
            'unit_id' => $purchaseUnit->id,
            'unit_name' => $purchaseUnit->name,
            'quantity' => 1,
            'cost_price' => 500,
            'subtotal' => 500,
        ]);
        $voidPurchase = Purchase::create([
            'reference_no' => 'PU-VOID-01',
            'supplier_name' => 'Test Supplier',
            'warehouse_name' => 'Main Warehouse',
            'date' => now()->toDateString(),
            'status' => 'Void',
            'grand_total' => 500,
            'paid_amount' => 0,
            'due_amount' => 0,
            'payment_status' => 'Unpaid',
            'payment_type' => 'Cash',
        ]);
        PurchaseItem::create([
            'purchase_id' => $voidPurchase->id,
            'product_id' => $liveProduct->id,
            'product_name' => $liveProduct->name,
            'product_code' => $liveProduct->code,
            'unit_id' => $purchaseUnit->id,
            'unit_name' => $purchaseUnit->name,
            'quantity' => 1,
            'cost_price' => 500,
            'subtotal' => 500,
        ]);

        // Verify Variation ignores soft-deleted product (products_count = 0 and deletion succeeds!)
        $varList = $this->getJson('/api/variations?page=1&per_page=50', $headers)->assertStatus(200);
        $this->assertSame(0, $varList->json('data.0.products_count'));
        $this->deleteJson("/api/variations/{$variationOnlyDeleted->id}", [], $headers)->assertStatus(200);

        // Verify SaleUnit & PurchaseUnit exclude soft-deleted products & Cancelled/Void documents
        $suList = $this->getJson('/api/sale-units?page=1&per_page=50', $headers)->assertStatus(200);
        $this->assertSame(1, $suList->json('data.0.products_count'));
        $this->assertSame(1, $suList->json('data.0.sales_count'));

        $puList = $this->getJson('/api/purchase-units?page=1&per_page=50', $headers)->assertStatus(200);
        $this->assertSame(1, $puList->json('data.0.products_count'));
        $this->assertSame(1, $puList->json('data.0.purchases_count'));

        // Verify SaleUnit & PurchaseUnit rename cascades atomically to products & product_unit_links
        $this->putJson("/api/sale-units/{$saleUnit->id}", [
            'name' => 'Six Pack Retail',
            'base_unit_id' => $baseUnit->id,
            'status' => 'Active',
        ], $headers)->assertStatus(200)->assertJsonPath('data.products_count', 1)->assertJsonPath('data.sales_count', 1);

        $this->putJson("/api/purchase-units/{$purchaseUnit->id}", [
            'name' => 'Master Case 24',
            'base_unit_id' => $baseUnit->id,
            'status' => 'Active',
        ], $headers)->assertStatus(200)->assertJsonPath('data.products_count', 1)->assertJsonPath('data.purchases_count', 1);

        $liveProduct->refresh();
        $liveSaleLink->refresh();
        $livePurchaseLink->refresh();

        $this->assertSame('Six Pack Retail', $liveProduct->sale_unit);
        $this->assertSame('Six Pack Retail', $liveSaleLink->unit_name);
        $this->assertSame('Master Case 24', $liveProduct->purchase_unit);
        $this->assertSame('Master Case 24', $livePurchaseLink->unit_name);

        // Verify Base Unit rename cascades to sale_units, purchase_units, and products.unit_name
        $this->putJson("/api/product-units/{$baseUnit->id}", [
            'name' => 'Single Piece',
            'status' => 'Active',
        ], $headers)->assertStatus(200)->assertJsonPath('data.products_count', 1);

        $liveProduct->refresh();
        $saleUnit->refresh();
        $purchaseUnit->refresh();
        $this->assertSame('Single Piece', $liveProduct->unit_name);
        $this->assertSame('Single Piece', $saleUnit->base_unit_name);
        $this->assertSame('Single Piece', $purchaseUnit->base_unit_name);
    }
}
