<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ProductCategorySeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 1000;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('product_categories')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        $baseNames = [
            'Beverages', 'Snacks & Confectionery', 'Dairy & Eggs', 'Groceries & Staples',
            'Personal Care', 'Apparel & Clothing', 'Footwear', 'Electronics & Gadgets',
            'Cosmetics & Beauty', 'Household Cleaning', 'Stationery & Office', 'Kitchen & Dining',
            'Sports & Fitness', 'Baby & Kids Care', 'Health & Wellness', 'Frozen Foods',
            'Bakery & Bread', 'Hardware & Tools', 'Toys & Games', 'Fashion Accessories',
            'Mobile Accessories', 'Home Decor', 'Pet Supplies', 'Coffee & Tea', 'Condiments & Sauces',
        ];

        $existingNames = array_flip(DB::table('product_categories')->pluck('name')->all());
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $needed = self::TARGET_COUNT - $existing;
        $seq = 1;

        while (count($rows) < $needed) {
            if ($seq <= count($baseNames)) {
                $name = $baseNames[$seq - 1];
            } else {
                $root = $baseNames[($seq - 1) % count($baseNames)];
                $name = sprintf('%s Category %04d', $root, $seq);
            }

            if (!isset($existingNames[$name])) {
                $existingNames[$name] = true;
                $rows[] = [
                    'name' => $name,
                    'description' => "Retail category for {$name} product lines",
                    'status' => 'Active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            $seq++;
        }

        $this->insertChunks('product_categories', $rows, 500);
    }
}
