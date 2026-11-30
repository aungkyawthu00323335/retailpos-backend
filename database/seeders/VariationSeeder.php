<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class VariationSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 1000;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('variations')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        $coreVariations = [
            'Color' => ['Red', 'Blue', 'Black', 'White', 'Green', 'Navy', 'Gray', 'Cyan'],
            'Size' => ['XS', 'S', 'M', 'L', 'XL', 'XXL'],
            'Material' => ['Cotton', 'Polyester', 'Linen', 'Denim', 'Leather', 'Silk'],
            'Flavor' => ['Original', 'Strawberry', 'Chocolate', 'Vanilla', 'Matcha', 'Mango'],
            'Pack Size' => ['Mini', 'Regular', 'Family', 'Jumbo', 'Value'],
            'Storage' => ['64GB', '128GB', '256GB', '512GB', '1TB'],
            'Weight' => ['100g', '250g', '500g', '1kg', '2kg'],
            'Volume' => ['250ml', '330ml', '500ml', '1L', '1.5L'],
            'Shoe Size' => ['38', '39', '40', '41', '42', '43', '44'],
            'Style' => ['Classic', 'Slim Fit', 'Oversized', 'Athletic', 'Casual'],
            'Finish' => ['Matte', 'Glossy', 'Metallic', 'Satin', 'Textured'],
            'Scent' => ['Fresh', 'Lavender', 'Citrus', 'Rose', 'Unscented'],
            'Grade' => ['Standard', 'Premium', 'Pro', 'Ultra', 'Enterprise'],
            'Voltage' => ['110V', '220V', 'USB-C', '12V', '24V'],
            'Origin' => ['Myanmar', 'Thailand', 'Japan', 'Korea', 'Singapore'],
            'Temperature' => ['Hot', 'Iced', 'Chilled', 'Room Temp'],
            'Sugar Level' => ['0% No Sugar', '25% Less', '50% Half', '100% Normal'],
            'Pattern' => ['Solid', 'Striped', 'Checkered', 'Floral', 'Camo'],
            'Fit Type' => ['Regular', 'Relaxed', 'Tailored', 'Stretch'],
            'Edition' => ['2025', '2026', 'Limited', 'Special', 'Classic'],
        ];

        $existingNames = array_flip(DB::table('variations')->pluck('name')->all());
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $needed = self::TARGET_COUNT - $existing;

        foreach ($coreVariations as $varName => $types) {
            if (count($rows) >= $needed) {
                break;
            }
            if (!isset($existingNames[$varName])) {
                $existingNames[$varName] = true;
                $rows[] = [
                    'name' => $varName,
                    'variation_types' => json_encode($types),
                    'status' => 'Active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        $rootKeys = array_keys($coreVariations);
        $rootValues = array_values($coreVariations);
        $rootCount = count($rootKeys);
        $seq = count($coreVariations) + 1;

        while (count($rows) < $needed) {
            $rootIdx = ($seq - 1) % $rootCount;
            $baseName = $rootKeys[$rootIdx];
            $baseTypes = $rootValues[$rootIdx];
            $name = sprintf('%s Group %04d', $baseName, $seq);

            if (!isset($existingNames[$name])) {
                $existingNames[$name] = true;
                $types = array_map(
                    fn ($t, $i) => sprintf('%s-%02d', $t, ($seq % 99) + 1 + $i),
                    array_slice($baseTypes, 0, 4),
                    [0, 1, 2, 3]
                );
                $rows[] = [
                    'name' => $name,
                    'variation_types' => json_encode(array_values(array_unique($types))),
                    'status' => 'Active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            $seq++;
        }

        $this->insertChunks('variations', $rows, 500);
    }
}
