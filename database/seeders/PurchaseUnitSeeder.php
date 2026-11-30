<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PurchaseUnitSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 5000;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('purchase_units')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        $baseUnits = DB::table('product_units')->orderBy('id')->get(['id', 'name'])->all();
        if (empty($baseUnits)) {
            $this->call(ProductUnitSeeder::class);
            $baseUnits = DB::table('product_units')->orderBy('id')->get(['id', 'name'])->all();
        }

        $purchasePackLabels = [
            'Inner Box', 'Wholesale Box', 'Master Carton', 'Supplier Case', 'Crate',
            'Bulk Pack', 'Distribution Carton', 'Export Case', 'Warehouse Lot', 'Pallet Layer',
            'Full Pallet', 'Shrink Wrap Pack', 'Trade Bundle', 'Factory Case', 'Stock Carton',
        ];

        $baseCount = count($baseUnits);
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $needed = self::TARGET_COUNT - $existing;

        for ($i = 1; $i <= $needed; $i++) {
            $idx = $existing + $i;
            $base = $baseUnits[($idx - 1) % $baseCount];
            $label = $purchasePackLabels[($idx - 1) % count($purchasePackLabels)];
            $name = sprintf('%s %04d (%s)', $label, $idx, $base->name);

            $rows[] = [
                'name' => $name,
                'base_unit_id' => (int) $base->id,
                'base_unit_name' => (string) $base->name,
                'description' => "Purchase unit {$name} linked to base unit {$base->name}",
                'status' => 'Active',
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($rows) >= 500) {
                $this->insertChunks('purchase_units', $rows, 500);
            }
        }

        $this->insertChunks('purchase_units', $rows, 500);
    }
}
