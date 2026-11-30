<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SubCategorySeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 1000;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('sub_categories')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        $categories = DB::table('product_categories')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->all();

        if (empty($categories)) {
            $this->call(ProductCategorySeeder::class);
            $categories = DB::table('product_categories')->orderBy('id')->get(['id', 'name'])->all();
        }

        $subTypes = [
            'Premium Line', 'Everyday Value', 'Organic Selection', 'Imported Series',
            'Family Pack', 'Travel Size', 'Classic Edition', 'Seasonal Special',
            'Wholesale Bulk', 'Express Ready', 'Professional Grade', 'Eco Friendly',
            'Compact Series', 'Deluxe Edition', 'Kids Line', 'Local Favorite',
        ];

        $catCount = count($categories);
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $needed = self::TARGET_COUNT - $existing;

        for ($i = 1; $i <= $needed; $i++) {
            $idx = $existing + $i;
            $parent = $categories[($idx - 1) % $catCount];
            $subLabel = $subTypes[($idx - 1) % count($subTypes)];
            $name = sprintf('%s %04d', $subLabel, $idx);

            $rows[] = [
                'parent_category_id' => (int) $parent->id,
                'parent_category_name' => (string) $parent->name,
                'name' => $name,
                'description' => "Sub-category {$name} under {$parent->name}",
                'status' => 'Active',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $this->insertChunks('sub_categories', $rows, 500);
    }
}
