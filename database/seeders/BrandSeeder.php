<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class BrandSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 1000;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('brands')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        $topBrands = [
            'Adidas', 'Nike', 'Unilever', 'Nestle', 'Coca-Cola', 'PepsiCo', 'Samsung', 'Sony',
            'Apple', 'LG', 'Nivea', 'Dove', 'Colgate', 'P&G', 'Oishi', 'Lay\'s',
            'Premier Coffee', 'Super Coffee', 'Milo', 'Ovaltine', 'Shark', 'Red Bull',
            'Royal-D', 'Sponsor', 'YumYum', 'Mama', 'Puma', 'Zara', 'Uniqlo', 'Casio',
        ];

        $existingNames = array_flip(DB::table('brands')->pluck('name')->all());
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $needed = self::TARGET_COUNT - $existing;
        $seq = 1;

        while (count($rows) < $needed) {
            if ($seq <= count($topBrands)) {
                $name = $topBrands[$seq - 1];
            } else {
                $root = $topBrands[($seq - 1) % count($topBrands)];
                $name = sprintf('%s Brand %04d', $root, $seq);
            }

            if (!isset($existingNames[$name])) {
                $existingNames[$name] = true;
                $rows[] = [
                    'name' => $name,
                    'code' => sprintf('BRD-%04d', $seq),
                    'image_url' => null,
                    'description' => "Authorized brand profile for {$name}",
                    'status' => 'Active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            $seq++;
        }

        $this->insertChunks('brands', $rows, 500);
    }
}
