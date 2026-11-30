<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ProductUnitSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 500;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('product_units')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        $baseUnits = [
            'Piece', 'Bottle', 'Can', 'Pack', 'Sachet', 'Cup', 'Box', 'Bag',
            'Jar', 'Tube', 'Roll', 'Bar', 'Pair', 'Set', 'Sheet', 'Plate',
            'Bowl', 'Stick', 'Pouch', 'Tin', 'Carton', 'Tray', 'Bundle', 'Kilogram',
            'Gram', 'Liter', 'Milliliter', 'Meter', 'Dozen', 'Unit',
        ];

        $existingNames = array_flip(DB::table('product_units')->pluck('name')->all());
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $needed = self::TARGET_COUNT - $existing;
        $seq = 1;

        while (count($rows) < $needed) {
            if ($seq <= count($baseUnits)) {
                $name = $baseUnits[$seq - 1];
            } else {
                $root = $baseUnits[($seq - 1) % count($baseUnits)];
                $name = sprintf('%s Base %03d', $root, $seq);
            }

            if (!isset($existingNames[$name])) {
                $existingNames[$name] = true;
                $rows[] = [
                    'name' => $name,
                    'description' => "Base measurement unit ({$name})",
                    'status' => 'Active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            $seq++;
        }

        $this->insertChunks('product_units', $rows, 500);
    }
}
