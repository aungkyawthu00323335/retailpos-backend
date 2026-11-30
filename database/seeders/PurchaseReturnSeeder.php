<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PurchaseReturnSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 15000;
    public const REF_PREFIX = 'PR_';
    public const START_SEQ = 10001;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('purchase_returns')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        if (DB::table('purchases')->where('status', 'Received')->count() === 0) {
            $this->call(PurchaseSeeder::class);
        }

        $actor = $this->resolveSeedActor();
        $balanceMap = $this->loadStockBalanceMap();
        $now = now()->format('Y-m-d H:i:s');
        $nowTs = time();

        // Load Received purchases paired with their first purchase_item and matching purchase inventory_batch
        $sources = DB::table('purchases as p')
            ->join('purchase_items as pi', 'pi.purchase_id', '=', 'p.id')
            ->join('inventory_batches as ib', 'ib.purchase_item_id', '=', 'pi.id')
            ->where('p.status', 'Received')
            ->where('ib.remaining_quantity', '>=', 2)
            ->orderBy('p.id')
            ->select([
                'p.id as purchase_id',
                'p.reference_no as po_ref',
                'p.supplier_id',
                'p.supplier_name',
                'p.warehouse_id',
                'p.warehouse_name',
                'p.date as po_date',
                'pi.product_id',
                'pi.product_variant_id',
                'pi.product_code',
                'pi.product_name',
                'pi.variant_name',
                'pi.base_unit_cost',
                'pi.unit_id',
                'pi.unit_name',
                'ib.id as batch_id',
                'ib.unit_cost as batch_unit_cost',
                'ib.remaining_quantity as batch_remaining',
            ])
            ->get()
            ->all();

        if (empty($sources)) {
            return;
        }

        // Map base unit names for products
        $prodBaseUnits = DB::table('products')
            ->pluck('unit_name', 'id')
            ->all();
        $prodBaseUnitIds = DB::table('products')
            ->pluck('base_unit_id', 'id')
            ->all();

        $sourceCount = count($sources);
        $batchRemaining = [];
        foreach ($sources as $s) {
            $batchRemaining[(int) $s->batch_id] = (float) $s->batch_remaining;
        }

        $reasons = [
            'Damaged on Arrival',
            'Wrong Item Delivered',
            'Expired / Near Expiry',
            'Quality Control Rejection',
            'Excess Shipment Return',
        ];
        $refundTypes = ['Cash', 'KBZPay', 'WavePay', 'Credit Note'];

        $returnRows = [];
        $returnSpecs = [];
        $deductionsByBatchId = [];

        for ($i = 0; $i < self::TARGET_COUNT; $i++) {
            $seq = self::START_SEQ + $i;
            $refNo = self::REF_PREFIX . sprintf('%07d', $seq);
            $src = $sources[$i % $sourceCount];
            $batchId = (int) $src->batch_id;

            // Safely return 1 base unit so we never exceed purchased/batch quantity
            $retBaseQty = 1.0;
            if (($batchRemaining[$batchId] ?? 0.0) < $retBaseQty) {
                continue;
            }
            $batchRemaining[$batchId] -= $retBaseQty;
            $deductionsByBatchId[$batchId] = ($deductionsByBatchId[$batchId] ?? 0.0) + $retBaseQty;

            $poTs = strtotime((string) $src->po_date) ?: ($nowTs - 864000);
            $retTs = min($nowTs - 60, $poTs + ((1 + ($i % 7)) * 86400));
            $txDate = date('Y-m-d H:i:s', $retTs);

            $unitCost = round((float) $src->batch_unit_cost, 2);
            $lineSubtotal = round($unitCost * $retBaseQty, 2);
            $grandTotal = $lineSubtotal;

            $payType = $refundTypes[$i % count($refundTypes)];
            $isCreditNote = ($payType === 'Credit Note');

            if ($isCreditNote) {
                $paidAmount = 0.0;
                $dueAmount = $grandTotal;
                $paymentStatus = 'Unpaid';
                $paymentsPayload = null;
            } elseif ($i % 10 === 0) {
                $paidAmount = round($grandTotal * 0.5, 2);
                $dueAmount = round($grandTotal - $paidAmount, 2);
                $paymentStatus = 'Partial';
                $paymentsPayload = json_encode([[
                    'id' => 1,
                    'reference_no' => "PAY-{$refNo}-01",
                    'payment_date' => $txDate,
                    'payment_type' => $payType,
                    'amount' => $paidAmount,
                    'received_amount' => $paidAmount,
                    'change_amount' => 0.0,
                    'cash_register_id' => null,
                    'user_name' => $actor['name'],
                    'user_role' => $actor['role'],
                    'notes' => 'Partial supplier refund',
                ]]);
            } else {
                $paidAmount = $grandTotal;
                $dueAmount = 0.0;
                $paymentStatus = 'Paid';
                $paymentsPayload = json_encode([[
                    'id' => 1,
                    'reference_no' => "PAY-{$refNo}-01",
                    'payment_date' => $txDate,
                    'payment_type' => $payType,
                    'amount' => $paidAmount,
                    'received_amount' => $paidAmount,
                    'change_amount' => 0.0,
                    'cash_register_id' => null,
                    'user_name' => $actor['name'],
                    'user_role' => $actor['role'],
                    'notes' => 'Supplier return refund',
                ]]);
            }

            $baseUnitName = (string) ($prodBaseUnits[(int) $src->product_id] ?? ($src->unit_name ?: 'Piece'));
            $baseUnitId = $prodBaseUnitIds[(int) $src->product_id] ?? null;

            $itemsPayload = json_encode([[
                'product_id' => (int) $src->product_id,
                'product_variant_id' => $src->product_variant_id ? (int) $src->product_variant_id : null,
                'product_code' => (string) $src->product_code,
                'product_name' => (string) $src->product_name,
                'variant_name' => $src->variant_name ? (string) $src->variant_name : null,
                'unit_id' => $baseUnitId ? (int) $baseUnitId : null,
                'unit_name' => $baseUnitName,
                'unit_type' => 'base',
                'conversion_rate' => 1.0,
                'quantity' => $retBaseQty,
                'base_quantity' => $retBaseQty,
                'unit_cost' => $unitCost,
                'base_unit_cost' => (float) $src->batch_unit_cost,
                'subtotal' => $lineSubtotal,
            ]]);

            $reason = $reasons[$i % count($reasons)];
            $returnRows[] = [
                'reference_no' => $refNo,
                'purchase_reference_no' => (string) $src->po_ref,
                'supplier_id' => $src->supplier_id ? (int) $src->supplier_id : null,
                'supplier_name' => (string) $src->supplier_name,
                'warehouse_id' => (int) $src->warehouse_id,
                'outlet_id' => (int) $src->warehouse_id,
                'warehouse_name' => (string) $src->warehouse_name,
                'date' => $txDate,
                'status' => 'Completed',
                'grand_total' => $grandTotal,
                'paid_amount' => $paidAmount,
                'due_amount' => $dueAmount,
                'return_cost_total' => round((float) $src->batch_unit_cost * $retBaseQty, 4),
                'cost_variance' => 0.0,
                'payment_status' => $paymentStatus,
                'payment_type' => $payType,
                'cash_register_id' => null,
                'subtotal' => $lineSubtotal,
                'tax_rate' => 0.0,
                'tax_amount' => 0.0,
                'is_tax_recoverable' => 0,
                'discount' => 0.0,
                'shipping' => 0.0,
                'notes' => "Purchase return against {$src->po_ref} ({$reason})",
                'return_reason' => $reason,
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

            $returnSpecs[$refNo] = [
                'purchase_id' => (int) $src->purchase_id,
                'supplier_id' => $src->supplier_id ? (int) $src->supplier_id : null,
                'batch_id' => $batchId,
                'warehouse_id' => (int) $src->warehouse_id,
                'product_id' => (int) $src->product_id,
                'variant_id' => $src->product_variant_id ? (int) $src->product_variant_id : null,
                'base_qty' => $retBaseQty,
                'unit_cost' => (float) $src->batch_unit_cost,
                'total_cost' => round((float) $src->batch_unit_cost * $retBaseQty, 4),
                'date' => $txDate,
                'is_credit_note' => $isCreditNote,
                'grand_total' => $grandTotal,
            ];

            if (count($returnRows) >= 500) {
                $this->insertChunks('purchase_returns', $returnRows, 500);
            }
        }
        $this->insertChunks('purchase_returns', $returnRows, 500);

        // Insert purchase_return_cost_layers, purchase_return_allocations, and stock_movements
        $dbReturns = DB::table('purchase_returns')
            ->where('reference_no', 'like', self::REF_PREFIX . '%')
            ->orderBy('id')
            ->get(['id', 'reference_no']);

        $layerRows = [];
        $allocationRows = [];
        $movementRows = [];

        foreach ($dbReturns as $dr) {
            $ref = (string) $dr->reference_no;
            if (!isset($returnSpecs[$ref])) {
                continue;
            }
            $sp = $returnSpecs[$ref];
            $prId = (int) $dr->id;
            $whId = $sp['warehouse_id'];
            $prodId = $sp['product_id'];
            $varId = $sp['variant_id'];
            $varKey = $varId ?? 0;
            $balKey = "{$whId}:{$prodId}:{$varKey}";
            $balanceMap[$balKey] = round(max(0.0, ($balanceMap[$balKey] ?? 0.0) - $sp['base_qty']), 4);

            $layerRows[] = [
                'purchase_return_id' => $prId,
                'inventory_batch_id' => $sp['batch_id'],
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

            if ($sp['is_credit_note']) {
                $allocationRows[] = [
                    'purchase_return_id' => $prId,
                    'purchase_id' => $sp['purchase_id'],
                    'supplier_id' => $sp['supplier_id'],
                    'amount' => $sp['grand_total'],
                    'allocation_type' => 'credit_note_offset',
                    'released_at' => null,
                    'created_at' => $sp['date'],
                    'updated_at' => $now,
                ];
            }

            $movementRows[] = [
                'warehouse_id' => $whId,
                'product_id' => $prodId,
                'product_variant_id' => $varId,
                'movement_type' => 'purchase_return',
                'reference_type' => 'purchase_return',
                'reference_id' => (string) $prId,
                'quantity_in' => 0.0,
                'quantity_out' => $sp['base_qty'],
                'balance_after' => $balanceMap[$balKey],
                'unit_cost' => $sp['unit_cost'],
                'created_by' => $actor['id'],
                'note' => "Purchase return {$ref}",
                'created_at' => $sp['date'],
            ];

            if (count($layerRows) >= 500) {
                $this->insertChunks('purchase_return_cost_layers', $layerRows, 500);
                $this->insertChunks('stock_movements', $movementRows, 500);
            }
            if (count($allocationRows) >= 500) {
                $this->insertChunks('purchase_return_allocations', $allocationRows, 500);
            }
        }
        $this->insertChunks('purchase_return_cost_layers', $layerRows, 500);
        $this->insertChunks('purchase_return_allocations', $allocationRows, 500);
        $this->insertChunks('stock_movements', $movementRows, 500);

        $this->applyBatchDeductions($deductionsByBatchId);
        $this->syncStockBalancesAndProductTotals();
        $this->syncReferenceCounter('purchase_return', self::REF_PREFIX, self::START_SEQ + self::TARGET_COUNT - 1);
    }
}
