<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProductSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 15000;
    public const SINGLE_COUNT = 9000;
    public const SINGLE_VAR_COUNT = 3000;
    public const MULTI_VAR_2_COUNT = 1500;
    public const MULTI_VAR_3_COUNT = 1500;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('products')->whereNull('deleted_at')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        // Ensure prerequisite master data exists
        if (DB::table('product_categories')->count() === 0) {
            $this->call(ProductCategorySeeder::class);
        }
        if (DB::table('sub_categories')->count() === 0) {
            $this->call(SubCategorySeeder::class);
        }
        if (DB::table('brands')->count() === 0) {
            $this->call(BrandSeeder::class);
        }
        if (DB::table('variations')->count() === 0) {
            $this->call(VariationSeeder::class);
        }
        if (DB::table('product_units')->count() === 0) {
            $this->call(ProductUnitSeeder::class);
        }
        if (DB::table('sale_units')->count() === 0) {
            $this->call(SaleUnitSeeder::class);
        }
        if (DB::table('purchase_units')->count() === 0) {
            $this->call(PurchaseUnitSeeder::class);
        }
        if (DB::table('suppliers')->count() === 0) {
            $this->call(SupplierSeeder::class);
        }

        $outlets = $this->ensureEnterpriseOutlets();
        $actor = $this->resolveSeedActor();

        $categories = DB::table('product_categories')->orderBy('id')->get(['id', 'name'])->all();
        $subCategories = DB::table('sub_categories')->orderBy('id')->get(['id', 'name', 'parent_category_id', 'parent_category_name'])->all();
        $brands = DB::table('brands')->orderBy('id')->get(['id', 'name'])->all();
        $baseUnits = DB::table('product_units')->orderBy('id')->get(['id', 'name'])->all();
        $saleUnits = DB::table('sale_units')->orderBy('id')->get(['id', 'name', 'base_unit_id'])->all();
        $purchaseUnits = DB::table('purchase_units')->orderBy('id')->get(['id', 'name', 'base_unit_id'])->all();
        $suppliers = DB::table('suppliers')->orderBy('id')->get(['id', 'name'])->all();

        // Load core variations (first 20 named variations with rich human-readable types) + extra variations
        $variationRows = DB::table('variations')->orderBy('id')->limit(100)->get(['id', 'name', 'variation_types'])->all();
        $variations = [];
        foreach ($variationRows as $vr) {
            $decoded = json_decode((string) $vr->variation_types, true);
            if (is_array($decoded) && count($decoded) >= 2) {
                $variations[] = [
                    'id' => (int) $vr->id,
                    'name' => (string) $vr->name,
                    'types' => array_values($decoded),
                ];
            }
        }

        $productTemplates = [
            ['Premium Green Tea', 'အဆင့်မြင့် လက်ဖက်စိမ်း'],
            ['Classic Roasted Coffee', 'ကော်ဖီလှော် စစ်စစ်'],
            ['Sparkling Lemon Soda', 'သံပရာ ဆိုဒါ'],
            ['Organic Milk Biscuit', 'နို့ဘီစကစ်'],
            ['Crispy Potato Chips', 'အာလူးကြော်'],
            ['Cotton Crew T-Shirt', 'ချည်သား တီရှပ်'],
            ['Slim Fit Denim Jeans', 'ဂျင်းဘောင်းဘီ'],
            ['Running Sport Shoes', 'အားကစား ဖိနပ်'],
            ['Wireless Earbuds Pro', 'ကြိုးမဲ့ နားကြပ်'],
            ['Fast Charging Cable', 'အမြန်အားသွင်း ကြိုး'],
            ['Moisturizing Facial Wash', 'မျက်နှာသစ်ဆေး'],
            ['Herbal Hair Shampoo', 'ခေါင်းလျှော်ရည်'],
            ['Antibacterial Dish Liquid', 'ပန်းကန်ဆေးဆပ်ပြာ'],
            ['Fresh Laundry Detergent', 'အဝတ်လျှော်ဆပ်ပြာ'],
            ['Stainless Vacuum Flask', 'ဓာတ်ဘူး'],
            ['A4 Premium Copy Paper', 'စာရွက် A4'],
            ['Jasmine Fragrance Rice', 'ပေါ်ဆန်းမွှေး ဆန်'],
            ['Pure Peanut Cooking Oil', 'မြေပဲဆီ စစ်စစ်'],
            ['Instant Noodle Pack', 'ခေါက်ဆွဲခြောက်'],
            ['Vitamin C Energy Drink', 'ဗီတာမင်စီ အားဖြည့်အချိုရည်'],
            ['Polo Knit Collar Shirt', 'ပိုလို ကော်လံအင်္ကျီ'],
            ['Leather Casual Belt', 'သားရေ ခါးပတ်'],
            ['Ceramic Coffee Mug', 'ကြွေ ကော်ဖီခွက်'],
            ['Digital Kitchen Scale', 'ဒစ်ဂျစ်တယ် ချိန်ခွင်'],
            ['Aloe Vera Soothing Gel', 'ရှားစောင်းလက်ပပ် ဂျယ်'],
        ];

        $catCount = count($categories);
        $subCount = count($subCategories);
        $brandCount = count($brands);
        $baseUnitCount = count($baseUnits);
        $saleUnitCount = count($saleUnits);
        $purchaseUnitCount = count($purchaseUnits);
        $supplierCount = count($suppliers);
        $varCount = count($variations);
        $tplCount = count($productTemplates);

        $now = now()->format('Y-m-d H:i:s');
        $openingDate = date('Y-m-d H:i:s', time() - (370 * 86400));

        // 1. Insert 15,000 products in chunks of 500
        $productRows = [];
        $productMetaByCode = [];

        for ($i = 1; $i <= self::TARGET_COUNT; $i++) {
            $code = sprintf('PRD-%05d', $i);
            $barcode = sprintf('885000%07d', $i);
            $tpl = $productTemplates[($i - 1) % $tplCount];

            $sub = $subCategories[($i - 1) % $subCount];
            $catId = $sub->parent_category_id ? (int) $sub->parent_category_id : (int) $categories[($i - 1) % $catCount]->id;
            $catName = !empty($sub->parent_category_name) ? (string) $sub->parent_category_name : (string) $categories[($i - 1) % $catCount]->name;
            $brand = $brands[($i - 1) % $brandCount];
            $baseUnit = $baseUnits[($i - 1) % $baseUnitCount];
            $saleUnit = $saleUnits[($i - 1) % $saleUnitCount];
            $purchaseUnit = $purchaseUnits[($i - 1) % $purchaseUnitCount];
            $supplier = $suppliers[($i - 1) % $supplierCount];

            $hasVariants = $i > self::SINGLE_COUNT;
            $kindTag = match (true) {
                $i <= self::SINGLE_COUNT => '',
                $i <= self::SINGLE_COUNT + self::SINGLE_VAR_COUNT => ' [Var]',
                $i <= self::SINGLE_COUNT + self::SINGLE_VAR_COUNT + self::MULTI_VAR_2_COUNT => ' [2-Var]',
                default => ' [3-Var]',
            };

            // Realistic MMK pricing: cost 1,000 - 25,000 Ks
            $cost = (float) (1000 + (($i * 350) % 24000));
            $cost = round($cost / 100) * 100;
            $retail1 = round(($cost * 1.38) / 100) * 100;
            $retail2 = max($cost + 200, $retail1 - 200);
            $retail3 = max($cost + 100, $retail1 - 400);
            $ws1 = round(($cost * 1.20) / 100) * 100;
            $ws2 = max($cost + 100, $ws1 - 100);
            $ws3 = max($cost + 50, $ws1 - 200);

            $retailPrices = [$retail1, $retail2, $retail3];
            $wholesalePrices = [$ws1, $ws2, $ws3];

            $productRows[] = [
                'uuid' => (string) Str::uuid(),
                'code' => $code,
                'sku' => $code,
                'barcode' => $barcode,
                'barcode_symbology' => 'CODE128',
                'category_id' => $catId,
                'brand_id' => (int) $brand->id,
                'base_unit_id' => (int) $baseUnit->id,
                'sale_unit_id' => (int) $saleUnit->id,
                'purchase_unit_id' => (int) $purchaseUnit->id,
                'name' => sprintf('%s%s #%05d', $tpl[0], $kindTag, $i),
                'brand_name' => (string) $brand->name,
                'supplier_id' => (int) $supplier->id,
                'supplier_name' => (string) $supplier->name,
                'alternative_name' => sprintf('%s #%05d', $tpl[1], $i),
                'category_name' => $catName,
                'sub_category_name' => (string) $sub->name,
                'sub_category_id' => (int) $sub->id,
                'unit_name' => (string) $baseUnit->name,
                'purchase_unit' => (string) $purchaseUnit->name,
                'sale_unit' => (string) $saleUnit->name,
                'purchase_price' => $cost,
                'cost_price' => $cost,
                'retail_price' => $retail1,
                'retail_prices' => json_encode($retailPrices),
                'selling_price' => $retail1,
                'wholesale_price' => $ws1,
                'wholesale_prices' => json_encode($wholesalePrices),
                'stock_quantity' => 0,
                'alert_quantity' => 15,
                'stock_alert' => 15,
                'has_variants' => $hasVariants ? 1 : 0,
                'order_tax' => ($i % 5 === 0) ? 5.00 : 0.00,
                'tax_type' => 'Exclusive',
                'low_qty' => 15,
                'dine_in_price' => $retail1,
                'take_away_price' => $retail1,
                'delivery_price' => $retail1,
                'image_url' => null,
                'description' => "Enterprise retail SKU {$code} with multi-unit and retail/wholesale tiered pricing.",
                'note' => null,
                'status' => 'Active',
                'is_active' => 1,
                'created_by' => $actor['id'],
                'updated_by' => $actor['id'],
                'added_by' => $actor['name'],
                'created_at' => $openingDate,
                'updated_at' => $now,
            ];

            $productMetaByCode[$code] = [
                'seq' => $i,
                'cost' => $cost,
                'retail1' => $retail1,
                'ws1' => $ws1,
                'has_variants' => $hasVariants,
                'base_unit_id' => (int) $baseUnit->id,
                'base_unit_name' => (string) $baseUnit->name,
                'sale_unit_1' => $saleUnits[($i - 1) % $saleUnitCount],
                'sale_unit_2' => $saleUnits[($i + 7) % $saleUnitCount],
                'purchase_unit_1' => $purchaseUnits[($i - 1) % $purchaseUnitCount],
                'purchase_unit_2' => $purchaseUnits[($i + 13) % $purchaseUnitCount],
            ];

            if (count($productRows) >= 500) {
                $this->insertChunks('products', $productRows, 500);
            }
        }
        $this->insertChunks('products', $productRows, 500);

        // Fetch inserted product IDs keyed by code
        $dbProducts = DB::table('products')
            ->where('code', 'like', 'PRD-%')
            ->orderBy('id')
            ->get(['id', 'code']);

        // 2. Build & insert product_unit_links (5 multi-unit links per product = 75,000 rows)
        //    AND build product_variants (21,000 variants across 6,000 variable products)
        $unitLinkRows = [];
        $variantRows = [];
        $variantAttrSpecs = []; // keyed by variant sku => list of [variation_id, attr_name, attr_val]
        $singleProductEntries = []; // list of [product_id, cost]

        $barcodeSeq = 1;
        foreach ($dbProducts as $p) {
            $code = (string) $p->code;
            if (!isset($productMetaByCode[$code])) {
                continue;
            }
            $meta = $productMetaByCode[$code];
            $pid = (int) $p->id;
            $seq = $meta['seq'];

            // Multi-unit links: 3 sale units (1x base, 6x/10x pack, 12x/24x box) + 2 purchase units (12x/24x box, 48x/60x carton)
            $midSaleRate = ($seq % 2 === 0) ? 6.0 : 10.0;
            $bulkSaleRate = ($seq % 2 === 0) ? 12.0 : 24.0;
            $purchBoxRate = ($seq % 2 === 0) ? 12.0 : 24.0;
            $purchCartonRate = ($seq % 2 === 0) ? 48.0 : 60.0;

            $unitLinkRows[] = [
                'product_id' => $pid,
                'product_variant_id' => null,
                'unit_type' => 'sale',
                'unit_id' => $meta['base_unit_id'],
                'unit_name' => $meta['base_unit_name'],
                'conversion_rate' => 1.0,
                'is_default' => 1,
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $unitLinkRows[] = [
                'product_id' => $pid,
                'product_variant_id' => null,
                'unit_type' => 'sale',
                'unit_id' => (int) $meta['sale_unit_1']->id,
                'unit_name' => (string) $meta['sale_unit_1']->name,
                'conversion_rate' => $midSaleRate,
                'is_default' => 0,
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $unitLinkRows[] = [
                'product_id' => $pid,
                'product_variant_id' => null,
                'unit_type' => 'sale',
                'unit_id' => (int) $meta['sale_unit_2']->id,
                'unit_name' => (string) $meta['sale_unit_2']->name,
                'conversion_rate' => $bulkSaleRate,
                'is_default' => 0,
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $unitLinkRows[] = [
                'product_id' => $pid,
                'product_variant_id' => null,
                'unit_type' => 'purchase',
                'unit_id' => (int) $meta['purchase_unit_1']->id,
                'unit_name' => (string) $meta['purchase_unit_1']->name,
                'conversion_rate' => $purchBoxRate,
                'is_default' => 1,
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $unitLinkRows[] = [
                'product_id' => $pid,
                'product_variant_id' => null,
                'unit_type' => 'purchase',
                'unit_id' => (int) $meta['purchase_unit_2']->id,
                'unit_name' => (string) $meta['purchase_unit_2']->name,
                'conversion_rate' => $purchCartonRate,
                'is_default' => 0,
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($unitLinkRows) >= 1000) {
                $this->insertChunks('product_unit_links', $unitLinkRows, 1000);
            }

            if (!$meta['has_variants']) {
                $singleProductEntries[] = [
                    'product_id' => $pid,
                    'variant_id' => null,
                    'cost' => $meta['cost'],
                ];
                continue;
            }

            // Build variation combinations:
            // - Single variation type (9,001..12,000): 3 variants
            // - 2 variation types (12,001..13,500): 4 variants (2 x 2)
            // - 3 variation types (13,501..15,000): 4 variants (3 attributes per variant)
            $combos = [];
            $primaryPoolSize = min(20, $varCount);

            if ($seq <= self::SINGLE_COUNT + self::SINGLE_VAR_COUNT) {
                $v1 = $variations[($seq - 1) % $primaryPoolSize];
                $t1 = $v1['types'];
                for ($c = 0; $c < 3; $c++) {
                    $val = $t1[$c % count($t1)];
                    $combos[] = [
                        'label' => $val,
                        'attrs' => [[$v1['id'], $v1['name'], $val]],
                    ];
                }
            } elseif ($seq <= self::SINGLE_COUNT + self::SINGLE_VAR_COUNT + self::MULTI_VAR_2_COUNT) {
                $idx1 = ($seq - 1) % $primaryPoolSize;
                $idx2 = ($idx1 + 1) % $primaryPoolSize;
                $v1 = $variations[$idx1];
                $v2 = $variations[$idx2];
                for ($a = 0; $a < 2; $a++) {
                    for ($b = 0; $b < 2; $b++) {
                        $val1 = $v1['types'][$a % count($v1['types'])];
                        $val2 = $v2['types'][$b % count($v2['types'])];
                        $combos[] = [
                            'label' => "{$val1} / {$val2}",
                            'attrs' => [
                                [$v1['id'], $v1['name'], $val1],
                                [$v2['id'], $v2['name'], $val2],
                            ],
                        ];
                    }
                }
            } else {
                $idx1 = ($seq - 1) % $primaryPoolSize;
                $idx2 = ($idx1 + 1) % $primaryPoolSize;
                $idx3 = ($idx1 + 2) % $primaryPoolSize;
                $v1 = $variations[$idx1];
                $v2 = $variations[$idx2];
                $v3 = $variations[$idx3];
                $triples = [[0, 0, 0], [0, 1, 1], [1, 0, 1], [1, 1, 0]];
                foreach ($triples as [$a, $b, $c]) {
                    $val1 = $v1['types'][$a % count($v1['types'])];
                    $val2 = $v2['types'][$b % count($v2['types'])];
                    $val3 = $v3['types'][$c % count($v3['types'])];
                    $combos[] = [
                        'label' => "{$val1} / {$val2} / {$val3}",
                        'attrs' => [
                            [$v1['id'], $v1['name'], $val1],
                            [$v2['id'], $v2['name'], $val2],
                            [$v3['id'], $v3['name'], $val3],
                        ],
                    ];
                }
            }

            foreach ($combos as $vOrder => $combo) {
                $vSku = sprintf('VAR-%05d-%02d', $seq, $vOrder + 1);
                $vBarcode = sprintf('885100%07d', $barcodeSeq++);
                $vCost = $meta['cost'] + ($vOrder * 200);
                $vRetail1 = round(($vCost * 1.38) / 100) * 100;
                $vRetail2 = max($vCost + 200, $vRetail1 - 200);
                $vRetail3 = max($vCost + 100, $vRetail1 - 400);
                $vWs1 = round(($vCost * 1.20) / 100) * 100;
                $vWs2 = max($vCost + 100, $vWs1 - 100);

                $variantRows[] = [
                    'product_id' => $pid,
                    'name' => $combo['label'],
                    'sku' => $vSku,
                    'barcode' => $vBarcode,
                    'image_url' => null,
                    'cost_price' => $vCost,
                    'selling_price' => $vRetail1,
                    'retail_prices' => json_encode([$vRetail1, $vRetail2, $vRetail3]),
                    'wholesale_price' => $vWs1,
                    'wholesale_prices' => json_encode([$vWs1, $vWs2]),
                    'is_active' => 1,
                    'sort_order' => $vOrder,
                    'created_at' => $openingDate,
                    'updated_at' => $now,
                ];

                $variantAttrSpecs[$vSku] = $combo['attrs'];

                if (count($variantRows) >= 500) {
                    $this->insertChunks('product_variants', $variantRows, 500);
                }
            }
        }
        $this->insertChunks('product_unit_links', $unitLinkRows, 1000);
        $this->insertChunks('product_variants', $variantRows, 500);
        unset($productMetaByCode, $dbProducts);

        // 3. Insert product_variant_values & collect all variant SKU entries for opening stock
        $dbVariants = DB::table('product_variants')
            ->where('sku', 'like', 'VAR-%')
            ->orderBy('id')
            ->get(['id', 'product_id', 'sku', 'cost_price']);

        $variantValueRows = [];
        $allSkuEntries = $singleProductEntries;
        unset($singleProductEntries);

        foreach ($dbVariants as $v) {
            $vid = (int) $v->id;
            $sku = (string) $v->sku;
            $allSkuEntries[] = [
                'product_id' => (int) $v->product_id,
                'variant_id' => $vid,
                'cost' => (float) $v->cost_price,
            ];

            if (isset($variantAttrSpecs[$sku])) {
                foreach ($variantAttrSpecs[$sku] as [$attrId, $attrName, $attrVal]) {
                    $variantValueRows[] = [
                        'product_variant_id' => $vid,
                        'variation_attribute_id' => $attrId,
                        'variation_value_id' => null,
                        'attribute_name' => $attrName,
                        'attribute_value' => $attrVal,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                if (count($variantValueRows) >= 1000) {
                    $this->insertChunks('product_variant_values', $variantValueRows, 1000);
                }
            }
        }
        $this->insertChunks('product_variant_values', $variantValueRows, 1000);
        unset($variantAttrSpecs, $dbVariants);

        // 4. Seed Opening Stock (inventory_batches + stock_balances + stock_movements) across 4 outlets
        //    All 30,000 SKUs get opening stock in Outlet 0 (300) & Outlet 1 (180),
        //    and first 15,000 SKUs also get opening stock in Outlet 2 (120) & Outlet 3 (100).
        $batchRows = [];
        $movementRows = [];
        $outletCount = count($outlets);

        foreach ($allSkuEntries as $idx => $entry) {
            $warehousesForSku = [
                [$outlets[0]['id'], 300.0],
            ];
            if ($outletCount > 1) {
                $warehousesForSku[] = [$outlets[1]['id'], 180.0];
            }
            if ($idx < 15000 && $outletCount > 2) {
                $warehousesForSku[] = [$outlets[2]['id'], 120.0];
            }
            if ($idx < 15000 && $outletCount > 3) {
                $warehousesForSku[] = [$outlets[3]['id'], 100.0];
            }

            foreach ($warehousesForSku as [$whId, $openQty]) {
                $batchNo = sprintf('INIT-W%d-P%d-V%d', $whId, $entry['product_id'], $entry['variant_id'] ?? 0);
                $batchRows[] = [
                    'warehouse_id' => $whId,
                    'product_id' => $entry['product_id'],
                    'product_variant_id' => $entry['variant_id'],
                    'purchase_item_id' => null,
                    'batch_number' => $batchNo,
                    'source_type' => 'initial_stock',
                    'source_reference' => 'OPENING-STOCK',
                    'received_date' => $openingDate,
                    'unit_cost' => $entry['cost'],
                    'initial_quantity' => $openQty,
                    'remaining_quantity' => $openQty,
                    'status' => 'active',
                    'created_by' => $actor['id'],
                    'notes' => 'Initial enterprise opening stock',
                    'created_at' => $openingDate,
                    'updated_at' => $now,
                ];

                $movementRows[] = [
                    'warehouse_id' => $whId,
                    'product_id' => $entry['product_id'],
                    'product_variant_id' => $entry['variant_id'],
                    'movement_type' => 'opening_stock',
                    'reference_type' => 'initial_seed',
                    'reference_id' => $batchNo,
                    'quantity_in' => $openQty,
                    'quantity_out' => 0.0,
                    'balance_after' => $openQty,
                    'unit_cost' => $entry['cost'],
                    'created_by' => $actor['id'],
                    'note' => 'Opening stock seed',
                    'created_at' => $openingDate,
                ];

                if (count($batchRows) >= 500) {
                    $this->insertChunks('inventory_batches', $batchRows, 500);
                    $this->insertChunks('stock_movements', $movementRows, 500);
                }
            }
        }
        $this->insertChunks('inventory_batches', $batchRows, 500);
        $this->insertChunks('stock_movements', $movementRows, 500);
        unset($allSkuEntries);

        // 5. Reconcile stock_balances & products.stock_quantity from inventory_batches
        $this->syncStockBalancesAndProductTotals();
    }
}
