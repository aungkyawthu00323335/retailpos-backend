<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AdjustmentSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 15000;
    public const REF_PREFIX = 'AD_';
    public const START_SEQ = 10001;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('stock_adjustments')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        if (DB::table('products')->whereNull('deleted_at')->count() === 0) {
            $this->call(ProductSeeder::class);
        }

        $outlets = $this->ensureEnterpriseOutlets();
        $actor = $this->resolveSeedActor();
        $balanceMap = $this->loadStockBalanceMap();

        $outletNameById = [];
        foreach ($outlets as $o) {
            $outletNameById[$o['id']] = $o['name'];
        }

        $batches = DB::table('inventory_batches as ib')
            ->join('products as p', 'p.id', '=', 'ib.product_id')
            ->leftJoin('product_variants as pv', 'pv.id', '=', 'ib.product_variant_id')
            ->where('ib.status', 'active')
            ->where('ib.remaining_quantity', '>=', 20)
            ->whereNull('p.deleted_at')
            ->orderBy('ib.id')
            ->limit(25000)
            ->select([
                'ib.id as batch_id',
                'ib.warehouse_id',
                'ib.product_id',
                'ib.product_variant_id',
                'ib.unit_cost',
                'ib.remaining_quantity',
                'p.code as product_code',
                'p.name as product_name',
                'p.base_unit_id',
                'p.unit_name as base_unit_name',
                'pv.sku as variant_sku',
                'pv.name as variant_name',
            ])
            ->get()
            ->all();

        if (empty($batches)) {
            return;
        }

        $batchCount = count($batches);
        $batchRem = [];
        foreach ($batches as $b) {
            $batchRem[(int) $b->batch_id] = (float) $b->remaining_quantity;
        }

        $additionReasons = [
            ['Stocktake Surplus', 'cycle_count_variance', 1],
            ['Found / Unrecorded Return', 'inventory_recovery_gain', 1],
            ['Opening Stock', 'equity_opening_stock', 0],
            ['Capital Contribution', 'equity_capital_in', 0],
        ];
        $subtractionReasons = [
            ['Damaged', 'inventory_shrinkage_loss', 1],
            ['Expired', 'inventory_expiry_loss', 1],
            ['Theft / Missing', 'inventory_shrinkage_loss', 1],
            ['Stocktake Deficit', 'cycle_count_variance', 1],
            ['Internal Use / Sample', 'internal_consumption', 1],
        ];

        $now = now()->format('Y-m-d H:i:s');
        $adjRows = [];
        $adjSpecs = [];
        $addBatchRows = [];
        $deductionsByBatchId = [];

        for ($i = 0; $i < self::TARGET_COUNT; $i++) {
            $seq = self::START_SEQ + $i;
            $refNo = self::REF_PREFIX . sprintf('%07d', $seq);
            $txDate = $this->spreadDateTime($i, self::TARGET_COUNT, 350);

            $b = $batches[($i * 5) % $batchCount];
            $batchId = (int) $b->batch_id;

            // 55% Addition, 45% Subtraction (guaranteed safe against batch remaining stock)
            $isAddition = ($i % 20 < 11);
            $qty = $isAddition ? (float) (2 + ($i % 4)) : (float) (1 + ($i % 2));
            if (!$isAddition && ($batchRem[$batchId] ?? 0.0) < $qty) {
                $isAddition = true;
                $qty = 2.0;
            }

            $type = $isAddition ? 'Addition' : 'Subtraction';
            $reasonMeta = $isAddition
                ? $additionReasons[$i % count($additionReasons)]
                : $subtractionReasons[$i % count($subtractionReasons)];

            $unitCost = (float) $b->unit_cost;
            $totalValue = round($unitCost * $qty, 2);
            $netQty = $isAddition ? $qty : -$qty;
            $whId = (int) $b->warehouse_id;
            $whName = $outletNameById[$whId] ?? 'defaultwarehouse';

            if ($isAddition) {
                $addBatchRows[] = [
                    'warehouse_id' => $whId,
                    'product_id' => (int) $b->product_id,
                    'product_variant_id' => $b->product_variant_id ? (int) $b->product_variant_id : null,
                    'purchase_item_id' => null,
                    'batch_number' => "ADJ-{$refNo}",
                    'source_type' => 'adjustment_addition',
                    'source_reference' => $refNo,
                    'received_date' => $txDate,
                    'unit_cost' => $unitCost,
                    'initial_quantity' => $qty,
                    'remaining_quantity' => $qty,
                    'status' => 'active',
                    'created_by' => $actor['id'],
                    'notes' => "Adjustment addition {$refNo} ({$reasonMeta[0]})",
                    'created_at' => $txDate,
                    'updated_at' => $now,
                ];
            } else {
                $batchRem[$batchId] -= $qty;
                $deductionsByBatchId[$batchId] = ($deductionsByBatchId[$batchId] ?? 0.0) + $qty;
            }

            $adjRows[] = [
                'reference_no' => $refNo,
                'warehouse_id' => $whId,
                'warehouse_name' => $whName,
                'date' => substr($txDate, 0, 10),
                'total_products' => 1,
                'total_quantity' => $qty,
                'net_quantity' => $netQty,
                'gross_quantity' => $qty,
                'total_value' => $totalValue,
                'type' => $type,
                'reason_code' => $reasonMeta[0],
                'accounting_category' => $reasonMeta[1],
                'affects_pnl' => $reasonMeta[2],
                'notes' => "Stock {$type} - {$reasonMeta[0]} ({$refNo})",
                'user_id' => $actor['id'],
                'created_by' => $actor['name'],
                'user_name' => $actor['name'],
                'user_role' => $actor['role'],
                'created_at' => $txDate,
                'updated_at' => $now,
            ];

            $adjSpecs[$refNo] = [
                'is_addition' => $isAddition,
                'source_batch_id' => $batchId,
                'warehouse_id' => $whId,
                'product_id' => (int) $b->product_id,
                'variant_id' => $b->product_variant_id ? (int) $b->product_variant_id : null,
                'product_code' => $b->product_variant_id ? (string) ($b->variant_sku ?: $b->product_code) : (string) $b->product_code,
                'product_name' => (string) $b->product_name,
                'variant_name' => $b->variant_name ? (string) $b->variant_name : null,
                'unit_id' => $b->base_unit_id ? (int) $b->base_unit_id : null,
                'unit_name' => (string) $b->base_unit_name,
                'qty' => $qty,
                'type' => $type,
                'unit_cost' => $unitCost,
                'total_cost' => round($unitCost * $qty, 4),
                'date' => $txDate,
                'reason' => $reasonMeta[0],
            ];

            if (count($adjRows) >= 500) {
                $this->insertChunks('stock_adjustments', $adjRows, 500);
            }
            if (count($addBatchRows) >= 500) {
                $this->insertChunks('inventory_batches', $addBatchRows, 500);
            }
        }
        $this->insertChunks('stock_adjustments', $adjRows, 500);
        $this->insertChunks('inventory_batches', $addBatchRows, 500);

        $addBatchIdByRef = DB::table('inventory_batches')
            ->where('source_type', 'adjustment_addition')
            ->where('source_reference', 'like', self::REF_PREFIX . '%')
            ->pluck('id', 'source_reference')
            ->all();

        $dbAdjs = DB::table('stock_adjustments')
            ->where('reference_no', 'like', self::REF_PREFIX . '%')
            ->orderBy('id')
            ->get(['id', 'reference_no']);

        $itemRows = [];
        $movementRows = [];
        $adjIdToRef = [];

        foreach ($dbAdjs as $da) {
            $ref = (string) $da->reference_no;
            if (!isset($adjSpecs[$ref])) {
                continue;
            }
            $sp = $adjSpecs[$ref];
            $adjId = (int) $da->id;
            $adjIdToRef[$adjId] = $ref;

            $itemRows[] = [
                'stock_adjustment_id' => $adjId,
                'product_id' => $sp['product_id'],
                'product_variant_id' => $sp['variant_id'],
                'product_code' => $sp['product_code'],
                'product_name' => $sp['product_name'],
                'variant_name' => $sp['variant_name'],
                'unit_id' => $sp['unit_id'],
                'unit_name' => $sp['unit_name'],
                'conversion_rate' => 1.0,
                'quantity' => $sp['qty'],
                'base_quantity' => $sp['qty'],
                'type' => $sp['type'],
                'unit_cost' => round($sp['unit_cost'], 2),
                'subtotal' => $sp['total_cost'],
                'base_unit_cost' => $sp['unit_cost'],
                'created_at' => $sp['date'],
                'updated_at' => $now,
            ];

            $whId = $sp['warehouse_id'];
            $prodId = $sp['product_id'];
            $varId = $sp['variant_id'];
            $varKey = $varId ?? 0;
            $balKey = "{$whId}:{$prodId}:{$varKey}";
            if ($sp['is_addition']) {
                $balanceMap[$balKey] = round(($balanceMap[$balKey] ?? 0.0) + $sp['qty'], 4);
            } else {
                $balanceMap[$balKey] = round(max(0.0, ($balanceMap[$balKey] ?? 0.0) - $sp['qty']), 4);
            }

            $movementRows[] = [
                'warehouse_id' => $whId,
                'product_id' => $prodId,
                'product_variant_id' => $varId,
                'movement_type' => 'adjustment',
                'reference_type' => 'stock_adjustment',
                'reference_id' => (string) $adjId,
                'quantity_in' => $sp['is_addition'] ? $sp['qty'] : 0.0,
                'quantity_out' => $sp['is_addition'] ? 0.0 : $sp['qty'],
                'balance_after' => $balanceMap[$balKey],
                'unit_cost' => round($sp['unit_cost'], 4),
                'created_by' => $actor['id'],
                'note' => "Adjustment {$sp['type']} ({$sp['reason']}) {$ref}",
                'created_at' => $sp['date'],
            ];

            if (count($itemRows) >= 500) {
                $this->insertChunks('stock_adjustment_items', $itemRows, 500);
                $this->insertChunks('stock_movements', $movementRows, 500);
            }
        }
        $this->insertChunks('stock_adjustment_items', $itemRows, 500);
        $this->insertChunks('stock_movements', $movementRows, 500);

        // Insert adjustment_item_cost_layers
        $dbAdjItems = DB::table('stock_adjustment_items')->orderBy('id')->get(['id', 'stock_adjustment_id']);
        $layerRows = [];
        foreach ($dbAdjItems as $ai) {
            $adjId = (int) $ai->stock_adjustment_id;
            if (!isset($adjIdToRef[$adjId])) {
                continue;
            }
            $ref = $adjIdToRef[$adjId];
            $sp = $adjSpecs[$ref];
            $layerBatchId = $sp['is_addition']
                ? (isset($addBatchIdByRef[$ref]) ? (int) $addBatchIdByRef[$ref] : null)
                : $sp['source_batch_id'];

            $layerRows[] = [
                'stock_adjustment_id' => $adjId,
                'stock_adjustment_item_id' => (int) $ai->id,
                'inventory_batch_id' => $layerBatchId,
                'warehouse_id' => $sp['warehouse_id'],
                'product_id' => $sp['product_id'],
                'product_variant_id' => $sp['variant_id'],
                'base_quantity' => $sp['qty'],
                'unit_cost' => $sp['unit_cost'],
                'total_cost' => $sp['total_cost'],
                'is_fallback_layer' => 0,
                'created_at' => $sp['date'],
                'updated_at' => $now,
            ];

            if (count($layerRows) >= 500) {
                $this->insertChunks('adjustment_item_cost_layers', $layerRows, 500);
            }
        }
        $this->insertChunks('adjustment_item_cost_layers', $layerRows, 500);

        $this->applyBatchDeductions($deductionsByBatchId);
        $this->syncStockBalancesAndProductTotals();
        $this->syncReferenceCounter('adjustment', self::REF_PREFIX, self::START_SEQ + self::TARGET_COUNT - 1);
    }
}
