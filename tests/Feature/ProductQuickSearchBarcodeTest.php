<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductQuickSearchBarcodeTest extends TestCase
{
    use RefreshDatabase;

    private User $barcodeUser;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create([
            'name' => 'Barcode Clerk',
            'slug' => 'barcode_clerk',
            'status' => 'Active',
            'permissions' => ['barcode.view', 'barcode.create'],
        ]);

        $this->barcodeUser = User::create([
            'user_id' => 'USR-BC-01',
            'name' => 'Barcode Clerk',
            'email' => 'barcode@retailpos.test',
            'role_id' => $role->id,
            'role' => 'Barcode Clerk',
            'status' => 'Active',
            'password' => bcrypt('password123'),
            'api_token' => Str::random(60),
        ]);
    }

    public function test_quick_search_prioritizes_exact_code_over_numeric_id_and_supports_myanmar_multi_token_and_partial_variant_barcode(): void
    {
        // Create decoy product whose numeric ID matches the code suffix of the second product
        $decoy = Product::create([
            'name' => 'Ceramic Mug Decoy',
            'code' => 'PRD-00099',
            'sku' => 'PRD-00099',
            'barcode' => '8850000000099',
            'cost_price' => 1000,
            'retail_price' => 2000,
            'selling_price' => 2000,
            'status' => 'Active',
            'is_active' => true,
        ]);

        $targetCode = 'PRD-' . $decoy->id;
        $flask = Product::create([
            'name' => 'Stainless Vacuum Flask [3-Var] #14965',
            'alternative_name' => 'ဓာတ်ဘူး #14965',
            'code' => $targetCode,
            'sku' => $targetCode,
            'barcode' => '8850000014965',
            'cost_price' => 10000,
            'retail_price' => 18500,
            'selling_price' => 18500,
            'status' => 'Active',
            'is_active' => true,
        ]);

        $varParent = Product::create([
            'name' => 'Aloe Vera Soothing Gel #15000',
            'code' => 'PRD-15000',
            'sku' => 'PRD-15000',
            'barcode' => '8850000015000',
            'has_variants' => true,
            'cost_price' => 6000,
            'retail_price' => 9500,
            'selling_price' => 9500,
            'status' => 'Active',
            'is_active' => true,
        ]);

        ProductVariant::create([
            'product_id' => $varParent->id,
            'name' => '2026 / Blue / XS',
            'sku' => 'VAR-15000-04',
            'barcode' => '8851000021000',
            'cost_price' => 6000,
            'selling_price' => 9800,
            'is_active' => true,
        ]);

        // 1. Searching exact code PRD-<decoy.id> MUST return $flask FIRST, NOT $decoy
        $exactRes = $this->withToken($this->barcodeUser->api_token)
            ->getJson("/api/products/quick-search?q={$targetCode}&compact_list=1")
            ->assertStatus(200);
        $this->assertSame($flask->id, $exactRes->json('data.0.id'));
        // Cost-blind barcode clerk MUST NOT see cost_price
        $this->assertNull($exactRes->json('data.0.cost_price'));

        // 2. Multi-token Myanmar alternative_name + number ("ဓာတ်ဘူး 14965") MUST find $flask
        $myanmarRes = $this->withToken($this->barcodeUser->api_token)
            ->getJson('/api/products/quick-search?q=' . urlencode('ဓာတ်ဘူး 14965') . '&compact_list=1')
            ->assertStatus(200);
        $this->assertSame($flask->id, $myanmarRes->json('data.0.id'));

        // 3. Partial trailing variant barcode ("021000") MUST find $varParent
        $partialVarRes = $this->withToken($this->barcodeUser->api_token)
            ->getJson('/api/products/quick-search?q=021000&compact_list=1')
            ->assertStatus(200);
        $this->assertSame($varParent->id, $partialVarRes->json('data.0.id'));

        // 4. Cross product+variant multi-token ("Aloe Blue") MUST find $varParent
        $crossRes = $this->withToken($this->barcodeUser->api_token)
            ->getJson('/api/products/quick-search?q=' . urlencode('Aloe Blue') . '&compact_list=1')
            ->assertStatus(200);
        $this->assertSame($varParent->id, $crossRes->json('data.0.id'));
    }
}
