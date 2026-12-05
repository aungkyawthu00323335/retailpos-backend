<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SaleReturnSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 15000;
    public const REF_PREFIX = 'SR_';
    public const START_SEQ = 10001;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('sale_returns')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        if (DB::table('sales')->where('status', 'Completed')->count() === 0) {
            $this->call(SaleSeeder::class);
        }

        $actor = $this->resolveSeedActor();
        $balanceMap = $this->loadStockBalanceMap();
        $now = now()->format('Y-m-d H:i:s');
        $nowTs = time();

        // Load Completed sales with their sale_item & FIFO cost layer
        $sources = DB::table('sales as s')
            ->join('sale_items as si', 'si.sale_id', '=', 's.id')
            ->leftJoin('sale_item_cost_layers as cl', 'cl.sale_item_id', '=', 'si.id')
            ->where('s.status', 'Completed')
            ->orderBy('s.id')
            ->limit(self::TARGET_COUNT)
            ->select([
                's.id as sale_id',
                's.reference_no as sale_ref',
                's.customer_id',
                's.customer_name',
                's.warehouse_id',
                's.warehouse_name',
                's.date as sale_date',
                'si.product_id',
                'si.product_variant_id',
                'si.product_code',
                'si.product_name',
                'si.variant_name',
                'si.base_unit_price',
                'si.base_unit_cost',
                'si.base_quantity as sold_base_qty',
                'cl.inventory_batch_id as source_batch_id',
            ])
            ->get()
            ->all();

        if (empty($sources)) {
            return;
        }

        $prodBaseUnits = DB::table('products')->pluck('unit_name', 'id')->all();
        $prodBaseUnitIds = DB::table('products')->pluck('base_unit_id', 'id')->all();

        $reasons = [
            'Customer Changed Mind',
            'Size / Color Exchange',
            'Defective Item',
            'Damaged Packaging',
            'Wrong Item Purchased',
        ];
        $refundTypes = ['Cash', 'KBZPay', 'WavePay'];

        $sourceCount = count($sources);
        $returnRows = [];
        $returnSpecs = [];
        $restockBatchRows = [];

        for ($i = 0; $i < self::TARGET_COUNT; $i++) {
            $seq = self::START_SEQ + $i;
            $refNo = self::REF_PREFIX . sprintf('%07d', $seq);
            $src = $sources[$i % $sourceCount];

            $saleTs = strtotime((string) $src->sale_date) ?: ($nowTs - 864000);
            $retTs = min($nowTs - 60, $saleTs + ((1 + ($i % 5)) * 86400));
            $txDate = date('Y-m-d H:i:s', $retTs);

            // Return 1 base unit (guaranteed <= sold_base_qty)
            $retQty = 1.0;
            $unitPrice = round((float) $src->base_unit_price, 2);
            $unitCost = (float) $src->base_unit_cost;
            $lineSubtotal = round($unitPrice * $retQty, 2);
            $grandTotal = $lineSubtotal;
            $returnCostTotal = round($unitCost * $retQty, 4);

            $payType = $refundTypes[$i % count($refundTypes)];
            if ($i % 10 === 0) {
                $paidAmount = 0.0;
                $dueAmount = $grandTotal;
                $paymentStatus = 'Unpaid';
                $paymentsPayload = json_encode([]);
            } elseif ($i % 10 === 1) {
                $paidAmount = round($grandTotal * 0.5, 2);
                $dueAmount = round($grandTotal - $paidAmount, 2);
                $paymentStatus = 'Partial';
                $paymentsPayload = json_encode([[
                    'id' => 1,
                    'reference_no' => "REFUND-{$refNo}-01",
                    'payment_date' => $txDate,
                    'payment_type' => $payType,
                    'amount' => $paidAmount,
                    'received_amount' => $paidAmount,
                    'change_amount' => 0.0,
                    'cash_register_id' => null,
                    'user_name' => $actor['name'],
                    'user_role' => $actor['role'],
                    'notes' => 'Partial sale return refund',
                ]]);
            } else {
                $paidAmount = $grandTotal;
                $dueAmount = 0.0;
                $paymentStatus = 'Paid';
                $paymentsPayload = json_encode([[
                    'id' => 1,
                    'reference_no' => "REFUND-{$refNo}-01",
                    'payment_date' => $txDate,
                    'payment_type' => $payType,
                    'amount' => $paidAmount,
                    'received_amount' => $paidAmount,
                    'change_amount' => 0.0,
                    'cash_register_id' => null,
                    'user_name' => $actor['name'],
                    'user_role' => $actor['role'],
                    'notes' => 'Sale return refund',
                ]]);
            }

            $baseUnitName = (string) ($prodBaseUnits[(int) $src->product_id] ?? 'Piece');
            $baseUnitId = $prodBaseUnitIds[(int) $src->product_id] ?? null;

            $itemsPayload = json_encode([[
                'product_id' => (int) $src->product_id,
                'product_variant_id' => $src->product_variant_id ? (int) $src->product_variant_id : null,
                'variant_name' => $src->variant_name ? (string) $src->variant_name : null,
                'product_code' => (string) $src->product_code,
                'product_name' => (string) $src->product_name,
                'unit_id' => $baseUnitId ? (int) $baseUnitId : null,
                'unit_name' => $baseUnitName,
                'conversion_rate' => 1.0,
                'quantity' => $retQty,
                'base_quantity' => $retQty,
                'sold_quantity' => (float) $src->sold_base_qty,
                'unit_price' => $unitPrice,
                'base_unit_price' => $unitPrice,
                'discount' => 0.0,
                'tax' => 0.0,
                'subtotal' => $lineSubtotal,
            ]]);

            $reason = $reasons[$i % count($reasons)];
            $batchNo = "SRB-{$refNo}";

            $returnRows[] = [
                'reference_no' => $refNo,
                'sale_id' => (int) $src->sale_id,
                'sale_reference_no' => (string) $src->sale_ref,
                'customer_id' => $src->customer_id ? (int) $src->customer_id : null,
                'customer_name' => (string) $src->customer_name,
                'warehouse_id' => (int) $src->warehouse_id,
                'warehouse_name' => (string) $src->warehouse_name,
                'date' => $txDate,
                'status' => 'Completed',
                'tax_rate' => 0.0,
                'tax_amount' => 0.0,
                'line_tax_total' => 0.0,
                'discount' => 0.0,
                'shipping' => 0.0,
                'subtotal' => $lineSubtotal,
                'grand_total' => $grandTotal,
                'paid_amount' => $paidAmount,
                'due_amount' => $dueAmount,
                'applied_credit_amount' => 0.0,
                'return_cost_total' => $returnCostTotal,
                'cost_variance' => 0.0,
                'payment_status' => $paymentStatus,
                'payment_type' => $payType,
                'cash_register_id' => null,
                'notes' => "Customer return against {$src->sale_ref} ({$reason})",
                'void_reason' => null,
                'voided_by' => null,
                'voided_at' => null,
                'return_reason' => $reason,
                'refund_tender' => $payType,
                'items_payload' => $itemsPayload,
                'payments_payload' => $paymentsPayload,
                'created_by' => $actor['name'],
                'user_id' => $actor['id'],
                'user_name' => $actor['name'],
                'user_role' => $actor['role'],
                'has_register_split' => 0,
                'created_at' => $txDate,
                'updated_at' => $now,
            ];

            $restockBatchRows[] = [
                'warehouse_id' => (int) $src->warehouse_id,
                'product_id' => (int) $src->product_id,
                'product_variant_id' => $src->product_variant_id ? (int) $src->product_variant_id : null,
                'purchase_item_id' => null,
                'batch_number' => $batchNo,
                'source_type' => 'sale_return',
                'source_reference' => $refNo,
                'received_date' => $txDate,
                'unit_cost' => $unitCost,
                'initial_quantity' => $retQty,
                'remaining_quantity' => $retQty,
                'status' => 'active',
                'created_by' => $actor['id'],
                'notes' => "Restocked from {$refNo}",
                'created_at' => $txDate,
                'updated_at' => $now,
            ];

            $returnSpecs[$refNo] = [
                'source_batch_id' => $src->source_batch_id ? (int) $src->source_batch_id : null,
                'warehouse_id' => (int) $src->warehouse_id,
                'product_id' => (int) $src->product_id,
                'variant_id' => $src->product_variant_id ? (int) $src->product_variant_id : null,
                'base_qty' => $retQty,
                'unit_cost' => $unitCost,
                'total_cost' => $returnCostTotal,
                'date' => $txDate,
            ];

            if (count($returnRows) >= 500) {
                $this->insertChunks('sale_returns', $returnRows, 500);
                $this->insertChunks('inventory_batches', $restockBatchRows, 500);
            }
        }
        $this->insertChunks('sale_returns', $returnRows, 500);
        $this->insertChunks('inventory_batches', $restockBatchRows, 500);

        // Map restocked batch IDs by source_reference (SR_...)
        $batchIdByRef = DB::table('inventory_batches')
            ->where('source_type', 'sale_return')
            ->where('source_reference', 'like', self::REF_PREFIX . '%')
            ->pluck('id', 'source_reference')
            ->all();

        $dbReturns = DB::table('sale_returns')
            ->where('reference_no', 'like', self::REF_PREFIX . '%')
            ->orderBy('id')
            ->get(['id', 'reference_no']);

        $layerRows = [];
        $movementRows = [];

        foreach ($dbReturns as $dr) {
            $ref = (string) $dr->reference_no;
            if (!isset($returnSpecs[$ref])) {
                continue;
            }
            $sp = $returnSpecs[$ref];
            $srId = (int) $dr->id;
            $whId = $sp['warehouse_id'];
            $prodId = $sp['product_id'];
            $varId = $sp['variant_id'];
            $varKey = $varId ?? 0;
            $balKey = "{$whId}:{$prodId}:{$varKey}";
            $balanceMap[$balKey] = round(($balanceMap[$balKey] ?? 0.0) + $sp['base_qty'], 4);

            $layerRows[] = [
                'sale_return_id' => $srId,
                'inventory_batch_id' => isset($batchIdByRef[$ref]) ? (int) $batchIdByRef[$ref] : null,
                'source_batch_id' => $sp['source_batch_id'],
                'warehouse_id' => $whId,
                'product_id' => $prodId,
                'product_variant_id' => $varId,
                'base_quantity' => $sp['base_qty'],
                'unit_cost' => $sp['unit_cost'],
                'total_cost' => $sp['total_cost'],
                'is_fallback_layer' => 0,
                'created_at' => $sp['date'],
                'updated_at' => $now,
            ];

            $movementRows[] = [
                'warehouse_id' => $whId,
                'product_id' => $prodId,
                'product_variant_id' => $varId,
                'movement_type' => 'sale_return',
                'reference_type' => 'sale_return',
                'reference_id' => (string) $srId,
                'quantity_in' => $sp['base_qty'],
                'quantity_out' => 0.0,
                'balance_after' => $balanceMap[$balKey],
                'unit_cost' => $sp['unit_cost'],
                'created_by' => $actor['id'],
                'note' => "Sale return {$ref}",
                'created_at' => $sp['date'],
            ];

            if (count($layerRows) >= 500) {
                $this->insertChunks('sale_return_cost_layers', $layerRows, 500);
                $this->insertChunks('stock_movements', $movementRows, 500);
            }
        }
        $this->insertChunks('sale_return_cost_layers', $layerRows, 500);
        $this->insertChunks('stock_movements', $movementRows, 500);

        $this->syncStockBalancesAndProductTotals();
        $this->syncReferenceCounter('sale_return', self::REF_PREFIX, self::START_SEQ + self::TARGET_COUNT - 1);
    }
}
