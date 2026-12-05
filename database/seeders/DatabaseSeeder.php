<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            // Core System Seeders
            WarehouseSeeder::class,
            CurrencySeeder::class,
            RoleAndUserSeeder::class,
            UserSeeder::class,
            CustomerSeeder::class,
            SupplierSeeder::class,
            PaymentMethodSeeder::class,

            // Master Data Seeders (1,000 / 1,000 / 1,000 / 1,000 / 500 / 500 / 5,000)
            ProductCategorySeeder::class,
            SubCategorySeeder::class,
            BrandSeeder::class,
            VariationSeeder::class,
            ProductUnitSeeder::class,
            SaleUnitSeeder::class,
            PurchaseUnitSeeder::class,

            // Product Catalog Seeder (15,000 Single + Variation + Multi-Variation + Multi-Unit + Retail/Wholesale)
            ProductSeeder::class,

            // Transaction Seeders (7 x 15,000 = 105,000 vouchers with FIFO stock & accounting integrity)
            PurchaseSeeder::class,
            PurchaseReturnSeeder::class,
            SaleSeeder::class,
            SaleReturnSeeder::class,
            AdjustmentSeeder::class,
            TransferSeeder::class,
            ExpenseSeeder::class,
        ]);
    }
}
