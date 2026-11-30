<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SaleUnitSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 500;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('sale_units')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        $baseUnits = DB::table('product_units')->orderBy('id')->get(['id', 'name'])->all();
        if (empty($baseUnits)) {
            $this->call(ProductUnitSeeder::class);
            $baseUnits = DB::table('product_units')->orderBy('id')->get(['id', 'name'])->all();
        }

        $salePackLabels = [
            'Single', 'Twin Pack', 'Pack of 3', 'Pack of 4', 'Pack of 6',
            'Half Dozen', 'Pack of 10', 'Dozen', 'Small Box', 'Tray',
            'Display Box', 'Retail Carton', 'Bundle', 'Family Pack', 'Promo Pack',
        ];

        $baseCount = count($baseUnits);
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $needed = self::TARGET_COUNT - $existing;

        for ($i = 1; $i <= $needed; $i++) {
            $idx = $existing + $i;
            $base = $baseUnits[($idx - 1) % $baseCount];
            $label = $salePackLabels[($idx - 1) % count($salePackLabels)];
            $name = $idx <= count($salePackLabels)
                ? "{$label} ({$base->name})"
                : sprintf('%s %03d', $label, $idx);

            $rows[] = [
                'name' => $name,
                'base_unit_id' => (int) $base->id,
                'base_unit_name' => (string) $base->name,
                'description' => "Sale unit {$name} based on {$base->name}",
                'status' => 'Active',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $this->insertChunks('sale_units', $rows, 500);
    }
}
