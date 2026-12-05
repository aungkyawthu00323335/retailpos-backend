<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductSyncCatalogReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function createMinimalProduct(string $code, string $name): Product
    {
        return Product::create([
            'code' => $code,
            'sku' => $code,
            'barcode' => $code,
            'name' => $name,
            'cost_price' => 1000,
            'selling_price' => 1500,
            'stock_quantity' => 10,
            'status' => 'Active',
            'is_active' => true,
        ]);
    }

    public function test_sync_stats_only_and_ids_only_exclude_soft_and_hard_deleted_products(): void
    {
        $p1 = $this->createMinimalProduct('PRD-SYNC-01', 'Active Tea');
        $p2 = $this->createMinimalProduct('PRD-SYNC-02', 'Soft Deleted Coffee');
        $p3 = $this->createMinimalProduct('PRD-SYNC-03', 'Active Biscuit');
        $p4 = $this->createMinimalProduct('PRD-SYNC-04', 'Hard Deleted Ghost');

        $p2->delete(); // soft delete
        DB::table('products')->where('id', $p4->id)->delete(); // hard delete (simulates DB reseed/truncate)

        $expectedIds = [$p1->id, $p3->id];
        sort($expectedIds);
        $expectedStats = [
            'active_count' => 2,
            'min_id' => min($expectedIds),
            'max_id' => max($expectedIds),
            'sum_id' => array_sum($expectedIds),
        ];

        // 1. stats_only=1 returns compact catalog_stats without loading products
        $statsResp = $this->getJson('/api/products/sync?stats_only=1');
        $statsResp->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('catalog_stats', $expectedStats)
            ->assertJsonMissingPath('products');

        // 2. ids_only=1 returns authoritative active_ids + catalog_stats
        $idsResp = $this->getJson('/api/products/sync?ids_only=1');
        $idsResp->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('catalog_stats', $expectedStats)
            ->assertJsonPath('active_ids', $expectedIds);

        // 3. Normal sync page 1 includes catalog_stats alongside products & deleted_ids
        $syncResp = $this->getJson('/api/products/sync?limit=50');
        $syncResp->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('catalog_stats', $expectedStats)
            ->assertJsonCount(2, 'products');
    }

    public function test_delta_sync_includes_products_whose_stock_balances_changed_without_touching_product_timestamp(): void
    {
        $outletId = DB::table('outlets')->insertGetId([
            'name' => 'Main Sync Outlet',
            'is_active' => true,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);

        $unchanged = $this->createMinimalProduct('PRD-SYNC-OLD-1', 'Unchanged Old Product');
        $stockMoved = $this->createMinimalProduct('PRD-SYNC-OLD-2', 'Stock Moved Product');

        // Backdate both products well before the delta sync watermark
        $oldTs = now()->subHours(5);
        DB::table('products')
            ->whereIn('id', [$unchanged->id, $stockMoved->id])
            ->update(['updated_at' => $oldTs]);

        $sinceWatermark = now()->subMinutes(5)->toIso8601String();

        // Update stock_balances ONLY for $stockMoved after the watermark (products.updated_at stays old)
        DB::table('stock_balances')->insert([
            'warehouse_id' => $outletId,
            'product_id' => $stockMoved->id,
            'product_variant_id' => null,
            'quantity' => 42.5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $deltaResp = $this->getJson('/api/products/sync?updated_since=' . urlencode($sinceWatermark));
        $deltaResp->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.id', $stockMoved->id);
    }
}
