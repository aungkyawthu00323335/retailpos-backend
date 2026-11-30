<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TransferSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 15000;
    public const REF_PREFIX = 'TR_';
    public const START_SEQ = 10001;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('stock_transfers')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        if (DB::table('products')->whereNull('deleted_at')->count() === 0) {
            $this->call(ProductSeeder::class);
        }

        $outlets = $this->ensureEnterpriseOutlets();
        if (count($outlets) < 2) {
            return;
        }

        $actor = $this->resolveSeedActor();
        $balanceMap = $this->loadStockBalanceMap();
        $outletIds = array_column($outlets, 'id');
        $outletNameById = [];
        foreach ($outlets as $o) {
            $outletNameById[$o['id']] = $o['name'];
        }
        $outletCount = count($outlets);

        // Load active source batches with >= 25 remaining units
        $batches = DB::table('inventory_batches as ib')
            ->join('products as p', 'p.id', '=', 'ib.product_id')
            ->leftJoin('product_variants as pv', 'pv.id', '=', 'ib.product_variant_id')
            ->where('ib.status', 'active')
            ->where('ib.remaining_quantity', '>=', 25)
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

        $now = now()->format('Y-m-d H:i:s');
        $transferRows = [];
        $transferSpecs = [];
        $destBatchRows = [];
        $deductionsByBatchId = [];

        for ($i = 0; $i < self::TARGET_COUNT; $i++) {
            $seq = self::START_SEQ + $i;
            $refNo = self::REF_PREFIX . sprintf('%07d', $seq);
            $txDateTime = $this->spreadDateTime($i, self::TARGET_COUNT, 345);
            $txDate = substr($txDateTime, 0, 10);
            $txTime = substr($txDateTime, 11, 8);

            $b = $batches[($i * 11) % $batchCount];
            $sourceBatchId = (int) $b->batch_id;
            $fromWhId = (int) $b->warehouse_id;
            $fromWhName = $outletNameById[$fromWhId] ?? 'defaultwarehouse';

            // Pick a distinct destination warehouse
            $fromIdx = array_search($fromWhId, $outletIds, true);
            $toIdx = (($fromIdx === false ? 0 : $fromIdx) + 1 + ($i % ($outletCount - 1))) % $outletCount;
            $toWhId = $outlets[$toIdx]['id'];
            $toWhName = $outlets[$toIdx]['name'];

            $qty = (float) (1 + ($i % 3));
            if (($batchRem[$sourceBatchId] ?? 0.0) < $qty) {
                $qty = 1.0;
            }

            // 85% Completed, 10% Sent, 5% Pending
            $mod100 = $i % 100;
            $status = $mod100 < 85 ? 'Completed' : ($mod100 < 95 ? 'Sent' : 'Pending');

            $unitCost = (float) $b->unit_cost;
            $subtotal = round($unitCost * $qty, 2);
            $shippingCharge = ($i % 4 === 0) ? (float) (2000 + (($i % 4) * 1000)) : 0.0;

            if ($status === 'Completed' || $status === 'Sent') {
                $batchRem[$sourceBatchId] -= $qty;
                $deductionsByBatchId[$sourceBatchId] = ($deductionsByBatchId[$sourceBatchId] ?? 0.0) + $qty;
            }

            if ($status === 'Completed') {
                $destBatchRows[] = [
                    'warehouse_id' => $toWhId,
                    'product_id' => (int) $b->product_id,
                    'product_variant_id' => $b->product_variant_id ? (int) $b->product_variant_id : null,
                    'purchase_item_id' => null,
                    'batch_number' => "TRF-{$refNo}",
                    'source_type' => 'transfer',
                    'source_reference' => $refNo,
                    'received_date' => $txDateTime,
                    'unit_cost' => $unitCost,
                    'initial_quantity' => $qty,
                    'remaining_quantity' => $qty,
                    'status' => 'active',
                    'created_by' => $actor['id'],
                    'notes' => "Transferred from {$fromWhName} ({$refNo})",
                    'created_at' => $txDateTime,
                    'updated_at' => $now,
                ];
            }

            $transferRows[] = [
                'reference_no' => $refNo,
                'from_warehouse' => $fromWhName,
                'from_warehouse_id' => $fromWhId,
                'to_warehouse' => $toWhName,
                'to_warehouse_id' => $toWhId,
                'date' => $txDate,
                'transfer_time' => $txTime,
                'items_count' => 1,
                'total_quantity' => $qty,
                'shipping_charge' => $shippingCharge,
                'status' => $status,
                'notes' => "Inter-branch transfer {$fromWhName} -> {$toWhName}",
                'created_by' => $actor['name'],
                'received_by' => $status === 'Completed' ? $actor['name'] : null,
                'received_at' => $status === 'Completed' ? $txDateTime : null,
                'receiving_notes' => $status === 'Completed' ? 'Received in good condition' : null,
                'user_id' => $actor['id'],
                'user_name' => $actor['name'],
                'user_role' => $actor['role'],
                'created_at' => $txDateTime,
                'updated_at' => $now,
            ];

            $transferSpecs[$refNo] = [
                'status' => $status,
                'source_batch_id' => $sourceBatchId,
                'from_wh_id' => $fromWhId,
                'from_wh_name' => $fromWhName,
                'to_wh_id' => $toWhId,
                'to_wh_name' => $toWhName,
                'product_id' => (int) $b->product_id,
                'variant_id' => $b->product_variant_id ? (int) $b->product_variant_id : null,
                'product_code' => $b->product_variant_id ? (string) ($b->variant_sku ?: $b->product_code) : (string) $b->product_code,
                'product_name' => (string) $b->product_name,
                'variant_name' => $b->variant_name ? (string) $b->variant_name : null,
                'unit_id' => $b->base_unit_id ? (int) $b->base_unit_id : null,
                'unit_name' => (string) $b->base_unit_name,
                'qty' => $qty,
                'unit_cost' => $unitCost,
                'subtotal' => $subtotal,
                'total_cost' => round($unitCost * $qty, 4),
                'date' => $txDateTime,
            ];

            if (count($transferRows) >= 500) {
                $this->insertChunks('stock_transfers', $transferRows, 500);
            }
            if (count($destBatchRows) >= 500) {
                $this->insertChunks('inventory_batches', $destBatchRows, 500);
            }
        }
        $this->insertChunks('stock_transfers', $transferRows, 500);
        $this->insertChunks('inventory_batches', $destBatchRows, 500);

        $destBatchIdByRef = DB::table('inventory_batches')
            ->where('source_type', 'transfer')
            ->where('source_reference', 'like', self::REF_PREFIX . '%')
            ->pluck('id', 'source_reference')
            ->all();

        $dbTransfers = DB::table('stock_transfers')
            ->where('reference_no', 'like', self::REF_PREFIX . '%')
            ->orderBy('id')
            ->get(['id', 'reference_no']);

        $itemRows = [];
        $movementRows = [];
        $transferIdToRef = [];

        foreach ($dbTransfers as $dt) {
            $ref = (string) $dt->reference_no;
            if (!isset($transferSpecs[$ref])) {
                continue;
            }
            $sp = $transferSpecs[$ref];
            $trId = (int) $dt->id;
            $transferIdToRef[$trId] = $ref;

            $itemRows[] = [
                'stock_transfer_id' => $trId,
                'product_id' => $sp['product_id'],
                'product_variant_id' => $sp['variant_id'],
                'unit_id' => $sp['unit_id'],
                'unit_name' => $sp['unit_name'],
                'conversion_rate' => 1.0,
                'product_code' => $sp['product_code'],
                'product_name' => $sp['product_name'],
                'variant_name' => $sp['variant_name'],
                'quantity' => $sp['qty'],
                'base_quantity' => $sp['qty'],
                'unit_cost' => round($sp['unit_cost'], 2),
                'base_unit_cost' => $sp['unit_cost'],
                'subtotal' => $sp['subtotal'],
                'created_at' => $sp['date'],
                'updated_at' => $now,
            ];

            $prodId = $sp['product_id'];
            $varId = $sp['variant_id'];
            $varKey = $varId ?? 0;

            if ($sp['status'] === 'Completed' || $sp['status'] === 'Sent') {
                $fromKey = "{$sp['from_wh_id']}:{$prodId}:{$varKey}";
                $balanceMap[$fromKey] = round(max(0.0, ($balanceMap[$fromKey] ?? 0.0) - $sp['qty']), 4);

                $movementRows[] = [
                    'warehouse_id' => $sp['from_wh_id'],
                    'product_id' => $prodId,
                    'product_variant_id' => $varId,
                    'movement_type' => 'stock_transfer_out',
                    'reference_type' => 'stock_transfer',
                    'reference_id' => (string) $trId,
                    'quantity_in' => 0.0,
                    'quantity_out' => $sp['qty'],
                    'balance_after' => $balanceMap[$fromKey],
                    'unit_cost' => round($sp['unit_cost'], 4),
                    'created_by' => $actor['id'],
                    'note' => "Transferred to {$sp['to_wh_name']} ({$ref})",
                    'created_at' => $sp['date'],
                ];
            }

            if ($sp['status'] === 'Completed') {
                $toKey = "{$sp['to_wh_id']}:{$prodId}:{$varKey}";
                $balanceMap[$toKey] = round(($balanceMap[$toKey] ?? 0.0) + $sp['qty'], 4);

                $movementRows[] = [
                    'warehouse_id' => $sp['to_wh_id'],
                    'product_id' => $prodId,
                    'product_variant_id' => $varId,
                    'movement_type' => 'stock_transfer_in',
                    'reference_type' => 'stock_transfer',
                    'reference_id' => (string) $trId,
                    'quantity_in' => $sp['qty'],
                    'quantity_out' => 0.0,
                    'balance_after' => $balanceMap[$toKey],
                    'unit_cost' => round($sp['unit_cost'], 4),
                    'created_by' => $actor['id'],
                    'note' => "Transferred from {$sp['from_wh_name']} ({$ref})",
                    'created_at' => $sp['date'],
                ];
            }

            if (count($itemRows) >= 500) {
                $this->insertChunks('stock_transfer_items', $itemRows, 500);
            }
            if (count($movementRows) >= 500) {
                $this->insertChunks('stock_movements', $movementRows, 500);
            }
        }
        $this->insertChunks('stock_transfer_items', $itemRows, 500);
        $this->insertChunks('stock_movements', $movementRows, 500);

        // Insert stock_transfer_cost_layers for Completed & Sent transfers
        $dbTrItems = DB::table('stock_transfer_items')->orderBy('id')->get(['id', 'stock_transfer_id']);
        $layerRows = [];
        foreach ($dbTrItems as $ti) {
            $trId = (int) $ti->stock_transfer_id;
            if (!isset($transferIdToRef[$trId])) {
                continue;
            }
            $ref = $transferIdToRef[$trId];
            $sp = $transferSpecs[$ref];
            if ($sp['status'] === 'Pending') {
                continue;
            }

            $layerRows[] = [
                'stock_transfer_id' => $trId,
                'stock_transfer_item_id' => (int) $ti->id,
                'source_inventory_batch_id' => $sp['source_batch_id'],
                'destination_inventory_batch_id' => $sp['status'] === 'Completed' && isset($destBatchIdByRef[$ref])
                    ? (int) $destBatchIdByRef[$ref]
                    : null,
                'from_warehouse_id' => $sp['from_wh_id'],
                'to_warehouse_id' => $sp['to_wh_id'],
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
                $this->insertChunks('stock_transfer_cost_layers', $layerRows, 500);
            }
        }
        $this->insertChunks('stock_transfer_cost_layers', $layerRows, 500);

        $this->applyBatchDeductions($deductionsByBatchId);
        $this->syncStockBalancesAndProductTotals();
        $this->syncReferenceCounter('transfer', self::REF_PREFIX, self::START_SEQ + self::TARGET_COUNT - 1);
    }
}
