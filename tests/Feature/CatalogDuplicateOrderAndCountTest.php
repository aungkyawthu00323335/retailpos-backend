<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\PurchaseUnit;
use App\Models\Role;
use App\Models\SaleUnit;
use App\Models\SubCategory;
use App\Models\User;
use App\Models\Variation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogDuplicateOrderAndCountTest extends TestCase
{
    use RefreshDatabase;

    private function createCatalogAdmin(): User
    {
        $role = Role::create([
            'name' => 'Catalog Admin',
            'slug' => 'catalog-admin-' . Str::lower(Str::random(5)),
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
            'name' => 'Catalog Admin User',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'role' => 'Catalog Admin',
            'api_token' => Str::random(40),
            'is_active' => true,
        ]);
    }

    public function test_all_seven_catalog_endpoints_block_case_and_whitespace_duplicate_names_and_allow_self_update(): void
    {
        $user = $this->createCatalogAdmin();
        $headers = ['Authorization' => 'Bearer ' . $user->api_token];

        // 1. Base Unit (product-units)
        $u1 = $this->postJson('/api/product-units', [
            'name' => '  Pack   Base  ',
            'description' => 'Initial base unit',
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $baseUnitId = $u1->json('data.id');
        $this->assertSame('Pack Base', $u1->json('data.name'));

        $this->postJson('/api/product-units', [
            'name' => 'pack base',
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        $this->postJson('/api/product-units', [
            'name' => '  PACK    BASE ',
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        // Self-update with recasing succeeds
        $this->putJson("/api/product-units/{$baseUnitId}", [
            'name' => 'Pack Base',
            'description' => 'Updated desc',
            'status' => 'Active',
        ], $headers)->assertStatus(200)->assertJsonPath('data.name', 'Pack Base');

        $u2 = $this->postJson('/api/product-units', [
            'name' => 'Bottle Base',
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $secondUnitId = $u2->json('data.id');

        // Updating another record into an existing name is rejected with 422
        $this->putJson("/api/product-units/{$secondUnitId}", [
            'name' => '  pack   base ',
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        // 2. Sale Unit (sale-units)
        $su1 = $this->postJson('/api/sale-units', [
            'name' => 'Retail   Carton',
            'base_unit_id' => $baseUnitId,
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $saleUnitId = $su1->json('data.id');
        $this->assertSame('Retail Carton', $su1->json('data.name'));

        $this->postJson('/api/sale-units', [
            'name' => '  retail carton ',
            'base_unit_id' => $secondUnitId,
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        $this->putJson("/api/sale-units/{$saleUnitId}", [
            'name' => 'RETAIL CARTON',
            'base_unit_id' => $baseUnitId,
            'status' => 'Active',
        ], $headers)->assertStatus(200)->assertJsonPath('data.name', 'RETAIL CARTON');

        // 3. Purchase Unit (purchase-units)
        $pu1 = $this->postJson('/api/purchase-units', [
            'name' => 'Master   Pallet',
            'base_unit_id' => $baseUnitId,
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $purchaseUnitId = $pu1->json('data.id');
        $this->assertSame('Master Pallet', $pu1->json('data.name'));

        $this->postJson('/api/purchase-units', [
            'name' => 'master pallet',
            'base_unit_id' => $baseUnitId,
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        $this->putJson("/api/purchase-units/{$purchaseUnitId}", [
            'name' => 'Master Pallet',
            'base_unit_id' => $baseUnitId,
            'status' => 'Active',
        ], $headers)->assertStatus(200);

        // 4. Product Category (product-categories)
        $cat1 = $this->postJson('/api/product-categories', [
            'name' => 'Dairy   Goods',
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $catId = $cat1->json('data.id');
        $this->assertSame('Dairy Goods', $cat1->json('data.name'));

        $this->postJson('/api/product-categories', [
            'name' => '  dairy goods ',
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        $this->putJson("/api/product-categories/{$catId}", [
            'name' => 'Dairy Goods',
            'status' => 'Active',
        ], $headers)->assertStatus(200);

        // 5. Sub Category (sub-categories)
        $sub1 = $this->postJson('/api/sub-categories', [
            'name' => 'Organic   Milk',
            'parent_category_id' => $catId,
            'parent_category_name' => 'Dairy Goods',
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $subId = $sub1->json('data.id');
        $this->assertSame('Organic Milk', $sub1->json('data.name'));

        $this->postJson('/api/sub-categories', [
            'name' => 'organic milk',
            'parent_category_id' => $catId,
            'parent_category_name' => 'Dairy Goods',
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        $this->putJson("/api/sub-categories/{$subId}", [
            'name' => 'Organic Milk',
            'parent_category_id' => $catId,
            'parent_category_name' => 'Dairy Goods',
            'status' => 'Active',
        ], $headers)->assertStatus(200);

        // 6. Variation (variations) + case-insensitive option value deduplication
        $var1 = $this->postJson('/api/variations', [
            'name' => 'Bottle   Size',
            'variation_types' => ['Small', '  small ', 'Large', 'LARGE', 'Medium'],
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $varId = $var1->json('data.id');
        $this->assertSame('Bottle Size', $var1->json('data.name'));
        $this->assertSame(['Small', 'Large', 'Medium'], $var1->json('data.variation_types'));

        $this->postJson('/api/variations', [
            'name' => 'bottle size',
            'variation_types' => ['XL'],
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        $this->putJson("/api/variations/{$varId}", [
            'name' => 'Bottle Size',
            'variation_types' => ['Small', 'Medium', 'Large'],
            'status' => 'Active',
        ], $headers)->assertStatus(200);

        // 7. Brand (brands)
        $br1 = $this->postJson('/api/brands', [
            'name' => 'Golden   Star',
            'status' => 'Active',
        ], $headers)->assertStatus(201);
        $brandId = $br1->json('data.id');
        $this->assertSame('Golden Star', $br1->json('data.name'));

        $this->postJson('/api/brands', [
            'name' => '  GOLDEN   STAR ',
            'status' => 'Active',
        ], $headers)->assertStatus(422)->assertJsonPath('code', 'DUPLICATE_NAME');

        $this->putJson("/api/brands/{$brandId}", [
            'name' => 'Golden Star',
            'status' => 'Active',
        ], $headers)->assertStatus(200);
    }

    public function test_newest_created_item_appears_at_top_by_default_and_counts_update_live(): void
    {
        $user = $this->createCatalogAdmin();
        $headers = ['Authorization' => 'Bearer ' . $user->api_token];

        // Create two sequential records in each of the 7 modules (alphabetically out of order so 'Zeta' is older and 'Alpha' is newer, AND vice versa)
        $uFirst = ProductUnit::create(['name' => 'Alpha Unit', 'status' => 'Active']);
        $uNewest = ProductUnit::create(['name' => 'Zeta Newest Unit', 'status' => 'Active']);

        $suFirst = SaleUnit::create(['name' => 'Alpha Sale Unit', 'base_unit_id' => $uFirst->id, 'base_unit_name' => $uFirst->name, 'status' => 'Active']);
        $suNewest = SaleUnit::create(['name' => 'Zeta Newest Sale Unit', 'base_unit_id' => $uNewest->id, 'base_unit_name' => $uNewest->name, 'status' => 'Active']);

        $puFirst = PurchaseUnit::create(['name' => 'Alpha Purchase Unit', 'base_unit_id' => $uFirst->id, 'base_unit_name' => $uFirst->name, 'status' => 'Active']);
        $puNewest = PurchaseUnit::create(['name' => 'Zeta Newest Purchase Unit', 'base_unit_id' => $uNewest->id, 'base_unit_name' => $uNewest->name, 'status' => 'Active']);

        $catFirst = ProductCategory::create(['name' => 'Alpha Category', 'code' => 'CAT-01', 'status' => 'Active']);
        $catNewest = ProductCategory::create(['name' => 'Zeta Newest Category', 'code' => 'CAT-02', 'status' => 'Active']);

        $subFirst = SubCategory::create(['name' => 'Alpha Sub', 'parent_category_id' => $catFirst->id, 'parent_category_name' => $catFirst->name, 'status' => 'Active']);
        $subNewest = SubCategory::create(['name' => 'Zeta Newest Sub', 'parent_category_id' => $catNewest->id, 'parent_category_name' => $catNewest->name, 'status' => 'Active']);

        $varFirst = Variation::create(['name' => 'Alpha Var', 'variation_types' => ['S'], 'status' => 'Active']);
        $varNewest = Variation::create(['name' => 'Zeta Newest Var', 'variation_types' => ['L'], 'status' => 'Active']);

        $brFirst = Brand::create(['name' => 'Alpha Brand', 'code' => 'BR-01', 'status' => 'Active']);
        $brNewest = Brand::create(['name' => 'Zeta Newest Brand', 'code' => 'BR-02', 'status' => 'Active']);

        $expectations = [
            'product-units' => [$uNewest->id, $uFirst->id],
            'sale-units' => [$suNewest->id, $suFirst->id],
            'purchase-units' => [$puNewest->id, $puFirst->id],
            'product-categories' => [$catNewest->id, $catFirst->id],
            'sub-categories' => [$subNewest->id, $subFirst->id],
            'variations' => [$varNewest->id, $varFirst->id],
            'brands' => [$brNewest->id, $brFirst->id],
        ];

        foreach ($expectations as $endpoint => [$newestId, $olderId]) {
            // Paginated default GET (no sort_by passed -> defaults to id DESC)
            $paginated = $this->getJson("/api/{$endpoint}?page=1&per_page=50", $headers)
                ->assertStatus(200)
                ->assertJsonPath('total', 2);
            $this->assertSame($newestId, $paginated->json('data.0.id'), "Expected newest item first on paginated {$endpoint}");
            $this->assertSame($olderId, $paginated->json('data.1.id'));

            // Unpaginated compact/full GET (used by dropdowns) also returns newest first
            $compact = $this->getJson("/api/{$endpoint}?compact=1", $headers)->assertStatus(200);
            $this->assertSame($newestId, $compact->json('data.0.id'), "Expected newest item first on compact {$endpoint}");
        }

        // Link a product + variant attribute to uNewest, suNewest, puNewest, catNewest, subNewest, varNewest, brNewest
        $product = Product::create([
            'name' => 'Linked Demo Product',
            'code' => 'PRD-LINK-001',
            'barcode_symbology' => 'Code 128',
            'category_id' => $catNewest->id,
            'category_name' => $catNewest->name,
            'sub_category_id' => $subNewest->id,
            'sub_category_name' => $subNewest->name,
            'brand_id' => $brNewest->id,
            'brand_name' => $brNewest->name,
            'base_unit_id' => $uNewest->id,
            'unit_name' => $uNewest->name,
            'sale_unit_id' => $suNewest->id,
            'sale_unit' => $suNewest->name,
            'purchase_unit_id' => $puNewest->id,
            'purchase_unit' => $puNewest->name,
            'cost_price' => 1000,
            'selling_price' => 1500,
            'stock_alert' => 5,
            'has_variants' => true,
            'status' => 'Active',
            'is_active' => true,
        ]);

        $variantId = \Illuminate\Support\Facades\DB::table('product_variants')->insertGetId([
            'product_id' => $product->id,
            'sku' => 'PRD-LINK-001-L',
            'name' => 'L',
            'cost_price' => 1000,
            'selling_price' => 1500,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        \Illuminate\Support\Facades\DB::table('product_variant_values')->insert([
            'product_variant_id' => $variantId,
            'attribute_name' => $varNewest->name,
            'attribute_value' => 'L',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Verify PUT update responses preserve live products_count / sale_units_count / purchase_units_count instead of resetting to 0
        $updatedUnit = $this->putJson("/api/product-units/{$uNewest->id}", [
            'name' => 'Zeta Newest Unit Renamed',
            'status' => 'Active',
        ], $headers)->assertStatus(200);
        $this->assertSame(1, $updatedUnit->json('data.products_count'));
        $this->assertSame(1, $updatedUnit->json('data.sale_units_count'));
        $this->assertSame(1, $updatedUnit->json('data.purchase_units_count'));

        $updatedCat = $this->putJson("/api/product-categories/{$catNewest->id}", [
            'name' => 'Zeta Newest Category Renamed',
            'status' => 'Active',
        ], $headers)->assertStatus(200);
        $this->assertSame(1, $updatedCat->json('data.products_count'));

        $updatedSub = $this->putJson("/api/sub-categories/{$subNewest->id}", [
            'name' => 'Zeta Newest Sub Renamed',
            'parent_category_id' => $catNewest->id,
            'parent_category_name' => 'Zeta Newest Category Renamed',
            'status' => 'Active',
        ], $headers)->assertStatus(200);
        $this->assertSame(1, $updatedSub->json('data.products_count'));

        $updatedBrand = $this->putJson("/api/brands/{$brNewest->id}", [
            'name' => 'Zeta Newest Brand Renamed',
            'status' => 'Active',
        ], $headers)->assertStatus(200);
        $this->assertSame(1, $updatedBrand->json('data.products_count'));

        $updatedVar = $this->putJson("/api/variations/{$varNewest->id}", [
            'name' => 'Zeta Newest Var Renamed',
            'variation_types' => ['L'],
            'status' => 'Active',
        ], $headers)->assertStatus(200);
        $this->assertSame(1, $updatedVar->json('data.products_count'));
    }
}
