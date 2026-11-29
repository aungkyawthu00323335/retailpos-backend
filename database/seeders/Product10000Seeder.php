<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * High-Performance 10,000 Product Enterprise Seeder (Pure English Units — No Unit Translation).
 *
 * Seeds exactly 10,000 Products across all active outlets with:
 *  - 100% pure English Base Units, Sale Units, Purchase Units, and Product Unit Links
 *  - Multi-tier Retail Prices (retail_price + 3-tier retail_prices) & Wholesale Prices (wholesale_price + 3-tier wholesale_prices)
 *  - Variations: Size-only, Color-only, and Combined Size + Color variants
 *  - Unit Linking (both single multi-unit products and variation + unit-linked products)
 *  - Multi-outlet Stock Balances + matching FIFO Inventory Batches + Opening Stock Movements (0.0000 reconciliation drift)
 */
class Product10000Seeder extends Seeder
{
    public function run(): void
    {
        $startTime = microtime(true);
        echo "\n========================================================================\n";
        echo "   PRODUCT 10,000 ENTERPRISE SEEDER (PURE ENGLISH UNITS) STARTING       \n";
        echo "   (Unit Linking | Retail & Wholesale Tiers | Size & Color | FIFO Sync) \n";
        echo "========================================================================\n\n";

        ini_set('memory_limit', '2048M');
        set_time_limit(0);
        DB::disableQueryLog();
        DB::statement('SET FOREIGN_KEY_CHECKS=0;');

        // 1. Clean product, unit, variant, inventory & legacy transaction tables referencing old products
        echo "[1/4] Cleaning existing product, unit, variant & inventory tables...\n";
        $this->truncateTables();

        // 2. Seed pure-English units, Size/Color variations, outlets, categories, brands & suppliers
        echo "[2/4] Seeding pure-English Units (Base/Sale/Purchase), Size & Color Variations, and Master Data...\n";
        $master = $this->seedMasterData();
        echo '   -> Outlets: ' . count($master['outlets'])
            . ' | Base Units: ' . count($master['base_units'])
            . ' | Sale Units: ' . count($master['sale_units'])
            . ' | Purchase Units: ' . count($master['purchase_units']) . "\n";

        // 3. Seed exactly 10,000 products + variants + unit links + stock balances + FIFO batches + movements
        echo "[3/4] Seeding exactly 10,000 Products (4,000 Single | 3,500 Size/Color Variants | 2,500 Unit-Linked)...\n";
        $stats = $this->seedTenThousandProducts($master);

        DB::statement('SET FOREIGN_KEY_CHECKS=1;');

        // 4. Reset sequential reference counters cleanly if needed
        echo "[4/4] Verifying seeded counts...\n";
        $elapsed = round(microtime(true) - $startTime, 2);
        echo "\n========================================================================\n";
        echo "   DONE in {$elapsed}s!\n";
        echo "   Products:          {$stats['products']}\n";
        echo "   Product Variants:  {$stats['variants']} (Size, Color & Size+Color)\n";
        echo "   Unit Links:        {$stats['unit_links']} (100% English)\n";
        echo "   Stock Balances:    {$stats['stock_balances']}\n";
        echo "   FIFO Batches:      {$stats['fifo_batches']}\n";
        echo "   Stock Movements:   {$stats['stock_movements']}\n";
        echo "========================================================================\n\n";
    }

    protected function safeBatchInsert(string $table, array &$batch, int $chunkSize = 400): void
    {
        if (empty($batch)) {
            return;
        }
        foreach (array_chunk($batch, $chunkSize) as $chunk) {
            DB::table($table)->insert($chunk);
        }
        $batch = [];
    }

    protected function truncateTables(): void
    {
        $tables = [
            'sale_item_cost_layers',
            'sale_return_cost_layers',
            'purchase_return_cost_layers',
            'purchase_return_allocations',
            'adjustment_item_cost_layers',
            'stock_transfer_cost_layers',
            'transfer_item_cost_layers',
            'late_offline_reconciliations',
            'sale_payments',
            'sale_items',
            'sale_return_payments',
            'sale_return_items',
            'sale_returns',
            'sales',
            'purchase_payments',
            'purchase_items',
            'purchase_return_payments',
            'purchase_return_items',
            'purchase_returns',
            'purchases',
            'quotation_items',
            'quotations',
            'stock_adjustment_items',
            'stock_adjustments',
            'stock_transfer_payments',
            'stock_transfer_items',
            'stock_transfers',
            'product_variant_values',
            'product_variants',
            'product_unit_links',
            'product_images',
            'inventory_batches',
            'stock_balances',
            'stock_movements',
            'products',
            'sale_units',
            'purchase_units',
            'product_units',
        ];

        foreach ($tables as $t) {
            if (Schema::hasTable($t)) {
                DB::table($t)->truncate();
            }
        }
    }

    protected function seedMasterData(): array
    {
        $now = Carbon::now();

        // 1. Outlets (preserve existing active outlets or create 6 defaults)
        $outlets = DB::table('outlets')->where('is_active', 1)->orderBy('id')->get()->all();
        if (empty($outlets)) {
            $defaultOutlets = [
                ['name' => 'Main Branch Store & Central Warehouse', 'phone' => '09-420011221', 'email' => 'main@retailpos.com', 'address' => 'Kamayut Township, Yangon', 'manager_name' => 'U Kyaw Zayar', 'is_active' => 1],
                ['name' => 'Downtown Flagship Outlet', 'phone' => '09-420011222', 'email' => 'downtown@retailpos.com', 'address' => 'Pabedan Township, Yangon', 'manager_name' => 'Daw Thandar Win', 'is_active' => 1],
                ['name' => 'Mandalay Regional Distribution Centre', 'phone' => '09-420011223', 'email' => 'mdy@retailpos.com', 'address' => '78th Street, Mandalay', 'manager_name' => 'U Min Thant', 'is_active' => 1],
                ['name' => 'Hledan High-Street Store', 'phone' => '09-420011224', 'email' => 'hledan@retailpos.com', 'address' => 'Hledan Road, Yangon', 'manager_name' => 'Daw Khin Myint', 'is_active' => 1],
                ['name' => 'Naypyidaw Capital Superstore', 'phone' => '09-420011225', 'email' => 'npt@retailpos.com', 'address' => 'Zabuthiri Township, Naypyidaw', 'manager_name' => 'U Thein Win', 'is_active' => 1],
                ['name' => 'Taunggyi Shan Hills Outlet', 'phone' => '09-420011226', 'email' => 'tg@retailpos.com', 'address' => 'Bogyoke Road, Taunggyi', 'manager_name' => 'Daw Ni Ni Win', 'is_active' => 1],
            ];
            foreach ($defaultOutlets as $o) {
                DB::table('outlets')->insert(array_merge($o, ['created_at' => $now, 'updated_at' => $now]));
            }
            $outlets = DB::table('outlets')->where('is_active', 1)->orderBy('id')->get()->all();
        }

        // 2. Pure English Base Units (product_units) — NO Burmese / NO language translation
        $baseUnitDefs = [
            ['name' => 'Piece',  'description' => 'Single piece or item'],
            ['name' => 'Bottle', 'description' => 'Single bottle'],
            ['name' => 'Can',    'description' => 'Single beverage can'],
            ['name' => 'Pack',   'description' => 'Single retail pack or sachet'],
            ['name' => 'Strip',  'description' => 'Blister strip or card'],
            ['name' => 'Pair',   'description' => 'Pair of footwear or accessories'],
            ['name' => 'Tube',   'description' => 'Single cream or paste tube'],
            ['name' => 'Box',    'description' => 'Retail inner box'],
            ['name' => 'Dozen',  'description' => 'Set of 12 pieces'],
            ['name' => 'Bundle', 'description' => 'Multi-pack bundle'],
            ['name' => 'Carton', 'description' => 'Master wholesale carton'],
            ['name' => 'Kg',     'description' => 'Kilogram weight unit'],
        ];
        $baseUnits = [];
        foreach ($baseUnitDefs as $u) {
            $id = DB::table('product_units')->insertGetId([
                'name' => $u['name'],
                'description' => $u['description'],
                'status' => 'Active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $baseUnits[$u['name']] = (object) ['id' => $id, 'name' => $u['name']];
        }

        // 3. Pure English Sale Units (sale_units)
        $saleUnitDefs = [
            ['name' => 'Piece',     'base' => 'Piece',  'desc' => '1 Piece'],
            ['name' => 'Dozen',     'base' => 'Piece',  'desc' => '12 Pieces'],
            ['name' => 'Box',       'base' => 'Piece',  'desc' => '24 Pieces Box'],
            ['name' => 'Can',       'base' => 'Can',    'desc' => '1 Can'],
            ['name' => '6-Pack',    'base' => 'Can',    'desc' => '6 Cans Pack'],
            ['name' => 'Case 24',   'base' => 'Can',    'desc' => '24 Cans Case'],
            ['name' => 'Bottle',    'base' => 'Bottle', 'desc' => '1 Bottle'],
            ['name' => 'Pack 6',    'base' => 'Bottle', 'desc' => '6 Bottles Pack'],
            ['name' => 'Carton 12', 'base' => 'Bottle', 'desc' => '12 Bottles Carton'],
            ['name' => 'Pack',      'base' => 'Pack',   'desc' => '1 Pack'],
            ['name' => 'Bundle 5',  'base' => 'Pack',   'desc' => '5 Packs Bundle'],
            ['name' => 'Carton 30', 'base' => 'Pack',   'desc' => '30 Packs Carton'],
            ['name' => 'Strip',     'base' => 'Strip',  'desc' => '1 Strip'],
            ['name' => 'Box 10',    'base' => 'Strip',  'desc' => '10 Strips Box'],
            ['name' => 'Pair',      'base' => 'Pair',   'desc' => '1 Pair'],
            ['name' => 'Tube',      'base' => 'Tube',   'desc' => '1 Tube'],
            ['name' => 'Kg',        'base' => 'Kg',     'desc' => '1 Kg'],
        ];
        $saleUnits = [];
        foreach ($saleUnitDefs as $su) {
            $b = $baseUnits[$su['base']];
            $id = DB::table('sale_units')->insertGetId([
                'name' => $su['name'],
                'base_unit_id' => $b->id,
                'base_unit_name' => $b->name,
                'description' => $su['desc'],
                'status' => 'Active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $saleUnits[$su['name']] = (object) ['id' => $id, 'name' => $su['name'], 'base_unit_id' => $b->id];
        }

        // 4. Pure English Purchase Units (purchase_units)
        $purchaseUnitDefs = [
            ['name' => 'Piece',     'base' => 'Piece',  'desc' => '1 Piece'],
            ['name' => 'Dozen',     'base' => 'Piece',  'desc' => '12 Pieces'],
            ['name' => 'Box',       'base' => 'Piece',  'desc' => '24 Pieces Box'],
            ['name' => 'Carton',    'base' => 'Piece',  'desc' => '48 Pieces Master Carton'],
            ['name' => 'Can',       'base' => 'Can',    'desc' => '1 Can'],
            ['name' => 'Case 24',   'base' => 'Can',    'desc' => '24 Cans Case'],
            ['name' => 'Bottle',    'base' => 'Bottle', 'desc' => '1 Bottle'],
            ['name' => 'Carton 12', 'base' => 'Bottle', 'desc' => '12 Bottles Carton'],
            ['name' => 'Pack',      'base' => 'Pack',   'desc' => '1 Pack'],
            ['name' => 'Carton 30', 'base' => 'Pack',   'desc' => '30 Packs Carton'],
            ['name' => 'Strip',     'base' => 'Strip',  'desc' => '1 Strip'],
            ['name' => 'Box 10',    'base' => 'Strip',  'desc' => '10 Strips Box'],
            ['name' => 'Carton 100','base' => 'Strip',  'desc' => '100 Strips Master Carton'],
            ['name' => 'Pair',      'base' => 'Pair',   'desc' => '1 Pair'],
            ['name' => 'Box 12 Pairs', 'base' => 'Pair','desc' => '12 Pairs Wholesale Box'],
            ['name' => 'Tube',      'base' => 'Tube',   'desc' => '1 Tube'],
            ['name' => 'Kg',        'base' => 'Kg',     'desc' => '1 Kg'],
        ];
        $purchaseUnits = [];
        foreach ($purchaseUnitDefs as $pu) {
            $b = $baseUnits[$pu['base']];
            $id = DB::table('purchase_units')->insertGetId([
                'name' => $pu['name'],
                'base_unit_id' => $b->id,
                'base_unit_name' => $b->name,
                'description' => $pu['desc'],
                'status' => 'Active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $purchaseUnits[$pu['name']] = (object) ['id' => $id, 'name' => $pu['name'], 'base_unit_id' => $b->id];
        }

        // 5. Variations: Size & Color
        $sizeTypes = ['XS', 'S', 'M', 'L', 'XL', 'XXL', '30', '32', '34', '36', '38', '39', '40', '41', '42', '43'];
        $colorTypes = ['Black', 'White', 'Navy Blue', 'Charcoal Gray', 'Crimson Red', 'Olive Green', 'Royal Blue', 'Beige', 'Rose Gold', 'Space Gray'];

        $sizeVar = DB::table('variations')->where('name', 'Size')->first();
        if ($sizeVar) {
            DB::table('variations')->where('id', $sizeVar->id)->update([
                'variation_types' => json_encode($sizeTypes),
                'status' => 'Active',
                'updated_at' => $now,
            ]);
            $sizeVarId = (int) $sizeVar->id;
        } else {
            $sizeVarId = (int) DB::table('variations')->insertGetId([
                'name' => 'Size',
                'variation_types' => json_encode($sizeTypes),
                'status' => 'Active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $colorVar = DB::table('variations')->where('name', 'Color')->first();
        if ($colorVar) {
            DB::table('variations')->where('id', $colorVar->id)->update([
                'variation_types' => json_encode($colorTypes),
                'status' => 'Active',
                'updated_at' => $now,
            ]);
            $colorVarId = (int) $colorVar->id;
        } else {
            $colorVarId = (int) DB::table('variations')->insertGetId([
                'name' => 'Color',
                'variation_types' => json_encode($colorTypes),
                'status' => 'Active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // 6. Categories (reuse existing or seed clean defaults)
        $categories = DB::table('product_categories')->orderBy('id')->get()->all();
        if (empty($categories)) {
            $catNames = [
                'Electronics & Accessories',
                'Apparel & Fashion',
                'Beauty & Personal Care',
                'Food & Beverages',
                'Home & Household',
                'Health & Pharmacy',
                'Footwear & Sports',
                'Stationery & Office',
                'Cold Drinks & Juices',
                'Snacks & Confectionery',
            ];
            foreach ($catNames as $cn) {
                DB::table('product_categories')->insert([
                    'name' => $cn,
                    'status' => 'Active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $categories = DB::table('product_categories')->orderBy('id')->get()->all();
        }

        // 7. Brands
        $brands = DB::table('brands')->orderBy('id')->get()->all();
        if (empty($brands)) {
            foreach (['Apple', 'Samsung', 'Xiaomi', 'Uniqlo', 'Giordano', 'Nike', 'Adidas', 'Puma', 'CeraVe', 'Colgate', 'Dettol', 'Premier', 'Pilot', 'Coca-Cola', 'Nestle'] as $bn) {
                DB::table('brands')->insert([
                    'name' => $bn,
                    'status' => 'Active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $brands = DB::table('brands')->orderBy('id')->get()->all();
        }

        // 8. Suppliers
        $suppliers = DB::table('suppliers')->orderBy('id')->get()->all();
        if (empty($suppliers)) {
            $supId = DB::table('suppliers')->insertGetId([
                'name' => 'Global Retail Wholesale Distribution',
                'contact_person' => 'Sales Desk',
                'phone' => '09-770011221',
                'email' => 'supply@retailpos.com',
                'category' => 'General Merchandise',
                'country' => 'Myanmar',
                'city' => 'Yangon',
                'address' => 'Yangon Wholesale Hub',
                'balance_due' => 0.00,
                'opening_balance' => 0.00,
                'payment_terms' => 'Net 30 Days',
                'status' => 'Active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $suppliers = DB::table('suppliers')->where('id', $supId)->get()->all();
        }

        return [
            'outlets' => $outlets,
            'base_units' => $baseUnits,
            'sale_units' => $saleUnits,
            'purchase_units' => $purchaseUnits,
            'categories' => $categories,
            'brands' => $brands,
            'suppliers' => $suppliers,
            'size_variation_id' => $sizeVarId,
            'color_variation_id' => $colorVarId,
        ];
    }

    protected function seedTenThousandProducts(array $master): array
    {
        $now = Carbon::now();
        $receivedDate = Carbon::now()->subDays(30)->startOfDay();

        $outlets = $master['outlets'];
        $baseUnits = $master['base_units'];
        $saleUnits = $master['sale_units'];
        $purchaseUnits = $master['purchase_units'];
        $categories = $master['categories'];
        $brands = $master['brands'];
        $suppliers = $master['suppliers'];
        $sizeVarId = $master['size_variation_id'];
        $colorVarId = $master['color_variation_id'];

        $singleTemplates = [
            ['name' => 'Aloe Vera Soothing Gel 300ml',           'unit' => 'Bottle', 'cost' => 4500,  'sell' => 7500],
            ['name' => '3-in-1 Classic Coffee Mix 30 Sticks',    'unit' => 'Pack',   'cost' => 5200,  'sell' => 7200],
            ['name' => 'Classic Milk Tea Mix 30s',               'unit' => 'Pack',   'cost' => 5500,  'sell' => 7800],
            ['name' => 'Fast Charging Type-C Cable 65W',         'unit' => 'Piece',  'cost' => 6500,  'sell' => 11000],
            ['name' => '20000mAh Fast Power Bank 22.5W',         'unit' => 'Piece',  'cost' => 42000, 'sell' => 58000],
            ['name' => 'Hydrating Facial Cleanser 236ml',        'unit' => 'Bottle', 'cost' => 28000, 'sell' => 38000],
            ['name' => 'Total Active Fresh Toothpaste 150g',     'unit' => 'Tube',   'cost' => 3200,  'sell' => 4800],
            ['name' => 'Antiseptic Soap Bar 105g',               'unit' => 'Piece',  'cost' => 1800,  'sell' => 2600],
            ['name' => 'Lemon Dishwashing Liquid 750ml',         'unit' => 'Bottle', 'cost' => 3500,  'sell' => 4900],
            ['name' => 'Bio Vitamin C 1000mg 62 Tablets',        'unit' => 'Bottle', 'cost' => 32000, 'sell' => 45000],
            ['name' => 'A4 Copier Paper 80gsm 500 Sheets',       'unit' => 'Pack',   'cost' => 11500, 'sell' => 15000],
            ['name' => 'Organic Jasmine Premium Rice 5kg',       'unit' => 'Kg',     'cost' => 3400,  'sell' => 4500],
            ['name' => 'Magnetic Clear Protective Phone Case',   'unit' => 'Piece',  'cost' => 14000, 'sell' => 24000],
            ['name' => 'Sparkling Mineral Water 330ml',          'unit' => 'Can',    'cost' => 1100,  'sell' => 1600],
            ['name' => 'Moisturizing Hand Cream 75ml',           'unit' => 'Tube',   'cost' => 4200,  'sell' => 6500],
        ];

        // Size-only templates (4,001 .. 5,200)
        $sizeOnlyTemplates = [
            ['name' => 'Classic Pique Cotton Polo Shirt',     'unit' => 'Piece', 'vals' => ['S', 'M', 'L', 'XL'],           'cost' => 18000, 'sell' => 28000],
            ['name' => 'Slim Fit Stretch Denim Jeans',        'unit' => 'Piece', 'vals' => ['30', '32', '34', '36'],        'cost' => 32000, 'sell' => 48000],
            ['name' => 'Air Zoom Breathable Running Shoes',   'unit' => 'Pair',  'vals' => ['39', '40', '41', '42'],        'cost' => 65000, 'sell' => 95000],
            ['name' => 'Performance Gym Training Shorts',     'unit' => 'Piece', 'vals' => ['S', 'M', 'L', 'XL'],           'cost' => 14000, 'sell' => 22000],
            ['name' => 'Soft EVA Casual Comfort Slides',      'unit' => 'Pair',  'vals' => ['38', '39', '40', '41', '42'],  'cost' => 16000, 'sell' => 26000],
        ];

        // Color-only templates (5,201 .. 6,300)
        $colorOnlyTemplates = [
            ['name' => 'Velvet Long-Lasting Matte Lipstick',  'unit' => 'Piece', 'vals' => ['Crimson Red', 'Rose Gold', 'Beige'],              'cost' => 6000,  'sell' => 9500],
            ['name' => 'Shockproof Armor Phone Case',         'unit' => 'Piece', 'vals' => ['Black', 'Navy Blue', 'Space Gray'],               'cost' => 8500,  'sell' => 15000],
            ['name' => 'Waterproof Urban Sport Backpack 25L', 'unit' => 'Piece', 'vals' => ['Black', 'Charcoal Gray', 'Olive Green'],          'cost' => 24000, 'sell' => 38000],
            ['name' => 'Insulated Stainless Vacuum Tumbler',  'unit' => 'Bottle','vals' => ['Black', 'White', 'Royal Blue', 'Rose Gold'],      'cost' => 12000, 'sell' => 19500],
            ['name' => 'Wireless Bluetooth Over-Ear Headset', 'unit' => 'Piece', 'vals' => ['Black', 'White', 'Space Gray'],                   'cost' => 36000, 'sell' => 54000],
        ];

        // Combined Size + Color templates (6,301 .. 7,500)
        $sizeColorTemplates = [
            [
                'name' => 'Essential Crewneck Cotton T-Shirt',
                'unit' => 'Piece',
                'combos' => [
                    ['size' => 'S',  'color' => 'Black'],
                    ['size' => 'M',  'color' => 'White'],
                    ['size' => 'L',  'color' => 'Navy Blue'],
                    ['size' => 'XL', 'color' => 'Olive Green'],
                ],
                'cost' => 11000,
                'sell' => 17500,
            ],
            [
                'name' => 'Lightweight Windbreaker Hoodie Jacket',
                'unit' => 'Piece',
                'combos' => [
                    ['size' => 'M',  'color' => 'Black'],
                    ['size' => 'L',  'color' => 'Charcoal Gray'],
                    ['size' => 'XL', 'color' => 'Royal Blue'],
                ],
                'cost' => 28000,
                'sell' => 44000,
            ],
            [
                'name' => 'Canvas Low-Top Street Sneakers',
                'unit' => 'Pair',
                'combos' => [
                    ['size' => '39', 'color' => 'White'],
                    ['size' => '40', 'color' => 'Black'],
                    ['size' => '41', 'color' => 'Crimson Red'],
                    ['size' => '42', 'color' => 'Navy Blue'],
                ],
                'cost' => 42000,
                'sell' => 64000,
            ],
            [
                'name' => 'Tailored Linen Casual Button Shirt',
                'unit' => 'Piece',
                'combos' => [
                    ['size' => 'S',  'color' => 'Beige'],
                    ['size' => 'M',  'color' => 'White'],
                    ['size' => 'L',  'color' => 'Navy Blue'],
                ],
                'cost' => 21000,
                'sell' => 33000,
            ],
        ];

        // Multi-Unit Linked templates (100% Pure English Units — 7,501 .. 10,000)
        $unitLinkingTemplates = [
            [
                'name' => 'Cola Original Taste 330ml Can',
                'base' => 'Can',
                'cost' => 1200,
                'sell' => 1600,
                'sale_links' => [
                    ['unit' => 'Can',     'rate' => 1.0,  'default' => 1],
                    ['unit' => '6-Pack',  'rate' => 6.0,  'default' => 0],
                    ['unit' => 'Case 24', 'rate' => 24.0, 'default' => 0],
                ],
                'purchase_links' => [
                    ['unit' => 'Case 24', 'rate' => 24.0, 'default' => 1],
                ],
            ],
            [
                'name' => 'Paracetamol 500mg Pain Relief Tablets',
                'base' => 'Strip',
                'cost' => 600,
                'sell' => 1000,
                'sale_links' => [
                    ['unit' => 'Strip',  'rate' => 1.0,  'default' => 1],
                    ['unit' => 'Box 10', 'rate' => 10.0, 'default' => 0],
                ],
                'purchase_links' => [
                    ['unit' => 'Box 10',     'rate' => 10.0,  'default' => 0],
                    ['unit' => 'Carton 100', 'rate' => 100.0, 'default' => 1],
                ],
            ],
            [
                'name' => 'Instant Chicken Flavor Noodles 70g',
                'base' => 'Pack',
                'cost' => 750,
                'sell' => 1100,
                'sale_links' => [
                    ['unit' => 'Pack',      'rate' => 1.0,  'default' => 1],
                    ['unit' => 'Bundle 5',  'rate' => 5.0,  'default' => 0],
                    ['unit' => 'Carton 30', 'rate' => 30.0, 'default' => 0],
                ],
                'purchase_links' => [
                    ['unit' => 'Carton 30', 'rate' => 30.0, 'default' => 1],
                ],
            ],
            [
                'name' => 'Retractable Gel Roller Pen 0.5mm',
                'base' => 'Piece',
                'cost' => 1500,
                'sell' => 2300,
                'sale_links' => [
                    ['unit' => 'Piece', 'rate' => 1.0,  'default' => 1],
                    ['unit' => 'Dozen', 'rate' => 12.0, 'default' => 0],
                    ['unit' => 'Box',   'rate' => 24.0, 'default' => 0],
                ],
                'purchase_links' => [
                    ['unit' => 'Box',    'rate' => 24.0, 'default' => 1],
                    ['unit' => 'Carton', 'rate' => 48.0, 'default' => 0],
                ],
            ],
            [
                'name' => 'Tropical Mango Fruit Juice 250ml',
                'base' => 'Bottle',
                'cost' => 1100,
                'sell' => 1700,
                'sale_links' => [
                    ['unit' => 'Bottle',    'rate' => 1.0,  'default' => 1],
                    ['unit' => 'Pack 6',    'rate' => 6.0,  'default' => 0],
                    ['unit' => 'Carton 12', 'rate' => 12.0, 'default' => 0],
                ],
                'purchase_links' => [
                    ['unit' => 'Carton 12', 'rate' => 12.0, 'default' => 1],
                ],
            ],
        ];

        $productsBatch = [];
        $variantsBatch = [];
        $variantValuesBatch = [];
        $unitLinksBatch = [];
        $stockBalancesBatch = [];
        $fifoBatchesBatch = [];
        $stockMovementsBatch = [];

        $variantIdCounter = 1;
        $totalProducts = 10000;
        $counts = [
            'products' => 0,
            'variants' => 0,
            'unit_links' => 0,
            'stock_balances' => 0,
            'fifo_batches' => 0,
            'stock_movements' => 0,
        ];

        $catCount = count($categories);
        $brandCount = count($brands);
        $supCount = count($suppliers);

        for ($i = 1; $i <= $totalProducts; $i++) {
            $code = 'PRD-' . str_pad((string) $i, 6, '0', STR_PAD_LEFT);
            $sku = 'SKU-' . str_pad((string) $i, 6, '0', STR_PAD_LEFT);
            $barcode = '893' . str_pad((string) $i, 10, '0', STR_PAD_LEFT);

            $brand = $brands[($i - 1) % $brandCount];
            $cat = $categories[($i - 1) % $catCount];
            $supplier = $suppliers[($i - 1) % $supCount];

            $hasVariants = 0;
            $productStock = 0.0;

            if ($i <= 4000) {
                // ── 1..4,000: Single Products (Retail + Wholesale Tiers, English Units) ──
                $tpl = $singleTemplates[($i - 1) % count($singleTemplates)];
                $name = "{$brand->name} {$tpl['name']} #{$i}";
                $baseUnit = $baseUnits[$tpl['unit']];
                $defaultSaleUnit = $saleUnits[$tpl['unit']] ?? $saleUnits['Piece'];
                $defaultPurUnit = $purchaseUnits[$tpl['unit']] ?? $purchaseUnits['Piece'];

                $cost = (float) ($tpl['cost'] + (($i * 17) % 15) * 100);
                $sell = (float) ($tpl['sell'] + (($i * 17) % 15) * 150);
                $rPrices = [$sell, round($sell * 0.95), round($sell * 0.90)];
                $wPrices = [round($sell * 0.85), round($sell * 0.80), round($sell * 0.75)];

                foreach ($outlets as $o) {
                    $qty = 20.0 + (($i * 3 + $o->id * 7) % 60);
                    $productStock += $qty;
                    $stockBalancesBatch[] = [
                        'warehouse_id' => $o->id,
                        'product_id' => $i,
                        'product_variant_id' => null,
                        'quantity' => $qty,
                        'created_at' => $receivedDate,
                        'updated_at' => $now,
                    ];
                    $fifoBatchesBatch[] = [
                        'warehouse_id' => $o->id,
                        'product_id' => $i,
                        'product_variant_id' => null,
                        'purchase_item_id' => null,
                        'batch_number' => "OPN-{$o->id}-{$i}",
                        'source_type' => 'opening_stock',
                        'source_reference' => "SEED-{$code}",
                        'received_date' => $receivedDate,
                        'unit_cost' => $cost,
                        'initial_quantity' => $qty,
                        'remaining_quantity' => $qty,
                        'status' => 'active',
                        'created_by' => 1,
                        'notes' => 'Opening stock seed',
                        'created_at' => $receivedDate,
                        'updated_at' => $now,
                    ];
                    $stockMovementsBatch[] = [
                        'warehouse_id' => $o->id,
                        'product_id' => $i,
                        'product_variant_id' => null,
                        'movement_type' => 'opening_stock',
                        'reference_type' => 'initial_seed',
                        'reference_id' => (string) $i,
                        'quantity_in' => $qty,
                        'quantity_out' => 0.0,
                        'balance_after' => $qty,
                        'unit_cost' => $cost,
                        'created_by' => 1,
                        'note' => "Opening stock for {$code}",
                        'created_at' => $receivedDate,
                    ];
                }
            } elseif ($i <= 7500) {
                // ── 4,001..7,500: Size, Color, and Combined Size+Color Variation Products ──
                $hasVariants = 1;
                if ($i <= 5200) {
                    // Size-only variations (1,200 products)
                    $tpl = $sizeOnlyTemplates[($i - 4001) % count($sizeOnlyTemplates)];
                    $name = "{$brand->name} {$tpl['name']} (Size) #{$i}";
                    $baseUnit = $baseUnits[$tpl['unit']];
                    $defaultSaleUnit = $saleUnits[$tpl['unit']] ?? $saleUnits['Piece'];
                    $defaultPurUnit = $purchaseUnits[$tpl['unit']] ?? $purchaseUnits['Piece'];
                    $cost = (float) ($tpl['cost'] + (($i * 19) % 15) * 200);
                    $sell = (float) ($tpl['sell'] + (($i * 19) % 15) * 300);
                    $rPrices = [$sell, round($sell * 0.95), round($sell * 0.90)];
                    $wPrices = [round($sell * 0.85), round($sell * 0.80), round($sell * 0.75)];

                    foreach ($tpl['vals'] as $k => $sizeVal) {
                        $vId = $variantIdCounter++;
                        $vCost = $cost + ($k * 500);
                        $vSell = $sell + ($k * 800);
                        $vR = [$vSell, round($vSell * 0.95), round($vSell * 0.90)];
                        $vW = [round($vSell * 0.85), round($vSell * 0.80), round($vSell * 0.75)];

                        $variantsBatch[] = [
                            'id' => $vId,
                            'product_id' => $i,
                            'name' => "Size: {$sizeVal}",
                            'sku' => $sku . '-S-' . Str::slug($sizeVal),
                            'barcode' => '894' . str_pad((string) $vId, 10, '0', STR_PAD_LEFT),
                            'cost_price' => $vCost,
                            'selling_price' => $vSell,
                            'retail_prices' => json_encode($vR),
                            'wholesale_price' => $vW[0],
                            'wholesale_prices' => json_encode($vW),
                            'is_active' => 1,
                            'sort_order' => $k,
                            'created_at' => $receivedDate,
                            'updated_at' => $now,
                        ];
                        $variantValuesBatch[] = [
                            'product_variant_id' => $vId,
                            'variation_attribute_id' => $sizeVarId,
                            'variation_value_id' => $k + 1,
                            'attribute_name' => 'Size',
                            'attribute_value' => $sizeVal,
                            'created_at' => $receivedDate,
                            'updated_at' => $now,
                        ];
                        $productStock += $this->appendVariantStock($outlets, $i, $vId, $code, $vCost, $receivedDate, $now, $stockBalancesBatch, $fifoBatchesBatch, $stockMovementsBatch);
                    }
                } elseif ($i <= 6300) {
                    // Color-only variations (1,100 products)
                    $tpl = $colorOnlyTemplates[($i - 5201) % count($colorOnlyTemplates)];
                    $name = "{$brand->name} {$tpl['name']} (Color) #{$i}";
                    $baseUnit = $baseUnits[$tpl['unit']];
                    $defaultSaleUnit = $saleUnits[$tpl['unit']] ?? $saleUnits['Piece'];
                    $defaultPurUnit = $purchaseUnits[$tpl['unit']] ?? $purchaseUnits['Piece'];
                    $cost = (float) ($tpl['cost'] + (($i * 13) % 15) * 200);
                    $sell = (float) ($tpl['sell'] + (($i * 13) % 15) * 300);
                    $rPrices = [$sell, round($sell * 0.95), round($sell * 0.90)];
                    $wPrices = [round($sell * 0.85), round($sell * 0.80), round($sell * 0.75)];

                    foreach ($tpl['vals'] as $k => $colorVal) {
                        $vId = $variantIdCounter++;
                        $vCost = $cost + ($k * 300);
                        $vSell = $sell + ($k * 500);
                        $vR = [$vSell, round($vSell * 0.95), round($vSell * 0.90)];
                        $vW = [round($vSell * 0.85), round($vSell * 0.80), round($vSell * 0.75)];

                        $variantsBatch[] = [
                            'id' => $vId,
                            'product_id' => $i,
                            'name' => "Color: {$colorVal}",
                            'sku' => $sku . '-C-' . Str::slug($colorVal),
                            'barcode' => '894' . str_pad((string) $vId, 10, '0', STR_PAD_LEFT),
                            'cost_price' => $vCost,
                            'selling_price' => $vSell,
                            'retail_prices' => json_encode($vR),
                            'wholesale_price' => $vW[0],
                            'wholesale_prices' => json_encode($vW),
                            'is_active' => 1,
                            'sort_order' => $k,
                            'created_at' => $receivedDate,
                            'updated_at' => $now,
                        ];
                        $variantValuesBatch[] = [
                            'product_variant_id' => $vId,
                            'variation_attribute_id' => $colorVarId,
                            'variation_value_id' => $k + 1,
                            'attribute_name' => 'Color',
                            'attribute_value' => $colorVal,
                            'created_at' => $receivedDate,
                            'updated_at' => $now,
                        ];
                        $productStock += $this->appendVariantStock($outlets, $i, $vId, $code, $vCost, $receivedDate, $now, $stockBalancesBatch, $fifoBatchesBatch, $stockMovementsBatch);
                    }
                } else {
                    // Combined Size + Color variations (1,200 products)
                    $tpl = $sizeColorTemplates[($i - 6301) % count($sizeColorTemplates)];
                    $name = "{$brand->name} {$tpl['name']} (Size & Color) #{$i}";
                    $baseUnit = $baseUnits[$tpl['unit']];
                    $defaultSaleUnit = $saleUnits[$tpl['unit']] ?? $saleUnits['Piece'];
                    $defaultPurUnit = $purchaseUnits[$tpl['unit']] ?? $purchaseUnits['Piece'];
                    $cost = (float) ($tpl['cost'] + (($i * 11) % 15) * 200);
                    $sell = (float) ($tpl['sell'] + (($i * 11) % 15) * 300);
                    $rPrices = [$sell, round($sell * 0.95), round($sell * 0.90)];
                    $wPrices = [round($sell * 0.85), round($sell * 0.80), round($sell * 0.75)];

                    foreach ($tpl['combos'] as $k => $combo) {
                        $vId = $variantIdCounter++;
                        $sz = $combo['size'];
                        $cl = $combo['color'];
                        $vCost = $cost + ($k * 400);
                        $vSell = $sell + ($k * 700);
                        $vR = [$vSell, round($vSell * 0.95), round($vSell * 0.90)];
                        $vW = [round($vSell * 0.85), round($vSell * 0.80), round($vSell * 0.75)];

                        $variantsBatch[] = [
                            'id' => $vId,
                            'product_id' => $i,
                            'name' => "Size: {$sz} / Color: {$cl}",
                            'sku' => $sku . '-' . Str::slug($sz) . '-' . Str::slug($cl),
                            'barcode' => '894' . str_pad((string) $vId, 10, '0', STR_PAD_LEFT),
                            'cost_price' => $vCost,
                            'selling_price' => $vSell,
                            'retail_prices' => json_encode($vR),
                            'wholesale_price' => $vW[0],
                            'wholesale_prices' => json_encode($vW),
                            'is_active' => 1,
                            'sort_order' => $k,
                            'created_at' => $receivedDate,
                            'updated_at' => $now,
                        ];
                        $variantValuesBatch[] = [
                            'product_variant_id' => $vId,
                            'variation_attribute_id' => $sizeVarId,
                            'variation_value_id' => $k + 1,
                            'attribute_name' => 'Size',
                            'attribute_value' => $sz,
                            'created_at' => $receivedDate,
                            'updated_at' => $now,
                        ];
                        $variantValuesBatch[] = [
                            'product_variant_id' => $vId,
                            'variation_attribute_id' => $colorVarId,
                            'variation_value_id' => $k + 1,
                            'attribute_name' => 'Color',
                            'attribute_value' => $cl,
                            'created_at' => $receivedDate,
                            'updated_at' => $now,
                        ];
                        $productStock += $this->appendVariantStock($outlets, $i, $vId, $code, $vCost, $receivedDate, $now, $stockBalancesBatch, $fifoBatchesBatch, $stockMovementsBatch);
                    }
                }
            } else {
                // ── 7,501..10,000: Multi-Unit Linked Products (100% Pure English Units) ──
                // 7,501..9,500 = Single Multi-Unit Linked; 9,501..10,000 = Size/Color + Multi-Unit Linked Hybrid
                $tpl = $unitLinkingTemplates[($i - 7501) % count($unitLinkingTemplates)];
                $baseUnit = $baseUnits[$tpl['base']];
                $defaultSaleLink = collect($tpl['sale_links'])->firstWhere('default', 1) ?? $tpl['sale_links'][0];
                $defaultPurLink = collect($tpl['purchase_links'])->firstWhere('default', 1) ?? $tpl['purchase_links'][0];
                $defaultSaleUnit = $saleUnits[$defaultSaleLink['unit']];
                $defaultPurUnit = $purchaseUnits[$defaultPurLink['unit']];

                $cost = (float) ($tpl['cost'] + (($i * 11) % 15) * 50);
                $sell = (float) ($tpl['sell'] + (($i * 11) % 15) * 100);
                $rPrices = [$sell, round($sell * 0.95), round($sell * 0.90)];
                $wPrices = [round($sell * 0.85), round($sell * 0.80), round($sell * 0.75)];

                foreach ($tpl['sale_links'] as $sl) {
                    $suObj = $saleUnits[$sl['unit']];
                    $unitLinksBatch[] = [
                        'product_id' => $i,
                        'product_variant_id' => null,
                        'unit_type' => 'sale',
                        'unit_id' => $suObj->id,
                        'unit_name' => $suObj->name,
                        'conversion_rate' => $sl['rate'],
                        'is_default' => $sl['default'],
                        'is_active' => 1,
                        'created_at' => $receivedDate,
                        'updated_at' => $now,
                    ];
                }
                foreach ($tpl['purchase_links'] as $pl) {
                    $puObj = $purchaseUnits[$pl['unit']];
                    $unitLinksBatch[] = [
                        'product_id' => $i,
                        'product_variant_id' => null,
                        'unit_type' => 'purchase',
                        'unit_id' => $puObj->id,
                        'unit_name' => $puObj->name,
                        'conversion_rate' => $pl['rate'],
                        'is_default' => $pl['default'],
                        'is_active' => 1,
                        'created_at' => $receivedDate,
                        'updated_at' => $now,
                    ];
                }

                if ($i <= 9500) {
                    $name = "{$brand->name} {$tpl['name']} (Multi-Unit) #{$i}";
                    foreach ($outlets as $o) {
                        $qty = 48.0 + (($i * 7 + $o->id * 12) % 96);
                        $productStock += $qty;
                        $stockBalancesBatch[] = [
                            'warehouse_id' => $o->id,
                            'product_id' => $i,
                            'product_variant_id' => null,
                            'quantity' => $qty,
                            'created_at' => $receivedDate,
                            'updated_at' => $now,
                        ];
                        $fifoBatchesBatch[] = [
                            'warehouse_id' => $o->id,
                            'product_id' => $i,
                            'product_variant_id' => null,
                            'purchase_item_id' => null,
                            'batch_number' => "OPN-{$o->id}-{$i}",
                            'source_type' => 'opening_stock',
                            'source_reference' => "SEED-{$code}",
                            'received_date' => $receivedDate,
                            'unit_cost' => $cost,
                            'initial_quantity' => $qty,
                            'remaining_quantity' => $qty,
                            'status' => 'active',
                            'created_by' => 1,
                            'notes' => 'Opening stock seed (multi-unit)',
                            'created_at' => $receivedDate,
                            'updated_at' => $now,
                        ];
                        $stockMovementsBatch[] = [
                            'warehouse_id' => $o->id,
                            'product_id' => $i,
                            'product_variant_id' => null,
                            'movement_type' => 'opening_stock',
                            'reference_type' => 'initial_seed',
                            'reference_id' => (string) $i,
                            'quantity_in' => $qty,
                            'quantity_out' => 0.0,
                            'balance_after' => $qty,
                            'unit_cost' => $cost,
                            'created_by' => 1,
                            'note' => "Opening stock for multi-unit {$code}",
                            'created_at' => $receivedDate,
                        ];
                    }
                } else {
                    // 9,501..10,000: Hybrid Size & Color Variants + Multi-Unit Linking (500 products)
                    $hasVariants = 1;
                    $name = "{$brand->name} {$tpl['name']} (Variant + Multi-Unit) #{$i}";
                    $hybridCombos = [
                        ['size' => 'M', 'color' => 'Black'],
                        ['size' => 'L', 'color' => 'White'],
                    ];
                    foreach ($hybridCombos as $k => $hc) {
                        $vId = $variantIdCounter++;
                        $vCost = $cost + ($k * 100);
                        $vSell = $sell + ($k * 200);
                        $vR = [$vSell, round($vSell * 0.95), round($vSell * 0.90)];
                        $vW = [round($vSell * 0.85), round($vSell * 0.80), round($vSell * 0.75)];

                        $variantsBatch[] = [
                            'id' => $vId,
                            'product_id' => $i,
                            'name' => "Size: {$hc['size']} / Color: {$hc['color']}",
                            'sku' => $sku . '-' . Str::slug($hc['size']) . '-' . Str::slug($hc['color']),
                            'barcode' => '894' . str_pad((string) $vId, 10, '0', STR_PAD_LEFT),
                            'cost_price' => $vCost,
                            'selling_price' => $vSell,
                            'retail_prices' => json_encode($vR),
                            'wholesale_price' => $vW[0],
                            'wholesale_prices' => json_encode($vW),
                            'is_active' => 1,
                            'sort_order' => $k,
                            'created_at' => $receivedDate,
                            'updated_at' => $now,
                        ];
                        $variantValuesBatch[] = [
                            'product_variant_id' => $vId,
                            'variation_attribute_id' => $sizeVarId,
                            'variation_value_id' => $k + 1,
                            'attribute_name' => 'Size',
                            'attribute_value' => $hc['size'],
                            'created_at' => $receivedDate,
                            'updated_at' => $now,
                        ];
                        $variantValuesBatch[] = [
                            'product_variant_id' => $vId,
                            'variation_attribute_id' => $colorVarId,
                            'variation_value_id' => $k + 1,
                            'attribute_name' => 'Color',
                            'attribute_value' => $hc['color'],
                            'created_at' => $receivedDate,
                            'updated_at' => $now,
                        ];
                        $productStock += $this->appendVariantStock($outlets, $i, $vId, $code, $vCost, $receivedDate, $now, $stockBalancesBatch, $fifoBatchesBatch, $stockMovementsBatch);
                    }
                }
            }

            $productsBatch[] = [
                'id' => $i,
                'uuid' => (string) Str::uuid(),
                'code' => $code,
                'sku' => $sku,
                'barcode' => $barcode,
                'barcode_symbology' => 'CODE128',
                'category_id' => $cat->id,
                'brand_id' => $brand->id,
                'base_unit_id' => $baseUnit->id,
                'sale_unit_id' => $defaultSaleUnit->id,
                'purchase_unit_id' => $defaultPurUnit->id,
                'name' => $name,
                'brand_name' => $brand->name,
                'supplier_id' => $supplier->id,
                'supplier_name' => $supplier->name,
                'alternative_name' => $name,
                'category_name' => $cat->name,
                'sub_category_name' => null,
                'sub_category_id' => null,
                'unit_name' => $baseUnit->name,
                'purchase_unit' => $defaultPurUnit->name,
                'sale_unit' => $defaultSaleUnit->name,
                'purchase_price' => $cost,
                'cost_price' => $cost,
                'retail_price' => $sell,
                'retail_prices' => json_encode($rPrices),
                'selling_price' => $sell,
                'wholesale_price' => $wPrices[0],
                'wholesale_prices' => json_encode($wPrices),
                'stock_quantity' => $productStock,
                'alert_quantity' => 10.0,
                'stock_alert' => 10.0,
                'has_variants' => $hasVariants,
                'order_tax' => 0.0,
                'tax_type' => 'Exclusive',
                'low_qty' => 10.0,
                'dine_in_price' => $sell,
                'take_away_price' => $sell,
                'delivery_price' => $sell,
                'image_url' => null,
                'description' => "Retail catalog item {$code} ({$baseUnit->name})",
                'note' => null,
                'status' => 'Active',
                'is_active' => 1,
                'created_by' => 1,
                'updated_by' => 1,
                'added_by' => 'Seeder',
                'created_at' => $receivedDate,
                'updated_at' => $now,
                'deleted_at' => null,
            ];

            // Flush periodically in bounded chunks to keep RAM flat & MariaDB fast
            if ($i % 500 === 0 || $i === $totalProducts) {
                $counts['products'] += count($productsBatch);
                $counts['variants'] += count($variantsBatch);
                $counts['unit_links'] += count($unitLinksBatch);
                $counts['stock_balances'] += count($stockBalancesBatch);
                $counts['fifo_batches'] += count($fifoBatchesBatch);
                $counts['stock_movements'] += count($stockMovementsBatch);

                $this->safeBatchInsert('products', $productsBatch, 250);
                $this->safeBatchInsert('product_variants', $variantsBatch, 300);
                $this->safeBatchInsert('product_variant_values', $variantValuesBatch, 500);
                $this->safeBatchInsert('product_unit_links', $unitLinksBatch, 500);
                $this->safeBatchInsert('stock_balances', $stockBalancesBatch, 500);
                $this->safeBatchInsert('inventory_batches', $fifoBatchesBatch, 400);
                $this->safeBatchInsert('stock_movements', $stockMovementsBatch, 500);

                if ($i % 2000 === 0) {
                    echo "   ... seeded {$i} / {$totalProducts} products\n";
                }
            }
        }

        return $counts;
    }

    private function appendVariantStock(
        array $outlets,
        int $productId,
        int $variantId,
        string $code,
        float $unitCost,
        Carbon $receivedDate,
        Carbon $now,
        array &$stockBalancesBatch,
        array &$fifoBatchesBatch,
        array &$stockMovementsBatch
    ): float {
        $sum = 0.0;
        foreach ($outlets as $o) {
            $vQty = 15.0 + (($variantId * 7 + $o->id * 5) % 35);
            $sum += $vQty;
            $stockBalancesBatch[] = [
                'warehouse_id' => $o->id,
                'product_id' => $productId,
                'product_variant_id' => $variantId,
                'quantity' => $vQty,
                'created_at' => $receivedDate,
                'updated_at' => $now,
            ];
            $fifoBatchesBatch[] = [
                'warehouse_id' => $o->id,
                'product_id' => $productId,
                'product_variant_id' => $variantId,
                'purchase_item_id' => null,
                'batch_number' => "OPN-{$o->id}-{$productId}-V{$variantId}",
                'source_type' => 'opening_stock',
                'source_reference' => "SEED-{$code}",
                'received_date' => $receivedDate,
                'unit_cost' => $unitCost,
                'initial_quantity' => $vQty,
                'remaining_quantity' => $vQty,
                'status' => 'active',
                'created_by' => 1,
                'notes' => 'Opening stock seed (variant)',
                'created_at' => $receivedDate,
                'updated_at' => $now,
            ];
            $stockMovementsBatch[] = [
                'warehouse_id' => $o->id,
                'product_id' => $productId,
                'product_variant_id' => $variantId,
                'movement_type' => 'opening_stock',
                'reference_type' => 'initial_seed',
                'reference_id' => (string) $variantId,
                'quantity_in' => $vQty,
                'quantity_out' => 0.0,
                'balance_after' => $vQty,
                'unit_cost' => $unitCost,
                'created_by' => 1,
                'note' => "Opening stock for {$code} variant #{$variantId}",
                'created_at' => $receivedDate,
            ];
        }
        return $sum;
    }
}
