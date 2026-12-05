<?php

namespace Database\Seeders;

use App\Models\Supplier;
use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PurchaseSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 15000;
    public const REF_PREFIX = 'PO_';
    public const START_SEQ = 10001;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('purchases')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        if (DB::table('products')->whereNull('deleted_at')->count() === 0) {
            $this->call(ProductSeeder::class);
        }

        $outlets = $this->ensureEnterpriseOutlets();
        $suppliers = $this->ensureEnterpriseSuppliers();
        $actor = $this->resolveSeedActor();

        // Build SKU pool combining single products + variants + their multi-unit purchase links
        $skuPool = $this->buildPurchaseSkuPool();
        if (empty($skuPool)) {
            return;
        }

        $balanceMap = $this->loadStockBalanceMap();
        $now = now()->format('Y-m-d H:i:s');
        $outletCount = count($outlets);
        $supplierCount = count($suppliers);
        $skuCount = count($skuPool);
        $payTypes = ['Cash', 'KBZPay', 'WavePay', 'Split Payment'];

        $purchaseRows = [];
        $purchaseSpecs = []; // ref => spec for items/batches/movements

        for ($i = 0; $i < self::TARGET_COUNT; $i++) {
            $seq = self::START_SEQ + $i;
            $refNo = self::REF_PREFIX . sprintf('%07d', $seq);
            $txDate = $this->spreadDateTime($i, self::TARGET_COUNT, 360);

            $outlet = $outlets[$i % $outletCount];
            $supplier = $suppliers[$i % $supplierCount];
            $sku = $skuPool[($i * 7) % $skuCount];

            // 60% use multi-unit purchase pack (12x/24x), 40% use base unit (qty 10..20)
            $usePack = ($i % 5 !== 0 && $i % 5 !== 1) && $sku['purch_conv'] > 1.0;
            $convRate = $usePack ? $sku['purch_conv'] : 1.0;
            $unitId = $usePack ? $sku['purch_unit_id'] : $sku['base_unit_id'];
            $unitName = $usePack ? $sku['purch_unit_name'] : $sku['base_unit_name'];
            $qty = $usePack ? (float) (1 + ($i % 2)) : (float) (10 + ($i % 11));
            $baseQty = round($qty * $convRate, 4);
            $baseUnitCost = $sku['cost'];
            $unitCost = round($baseUnitCost * $convRate, 2);
            $lineSubtotal = round($unitCost * $qty, 2);

            $taxRate = ($i % 4 === 0) ? 5.0 : 0.0;
            $taxAmount = round($lineSubtotal * ($taxRate / 100.0), 2);
            $discount = ($i % 6 === 0) ? round(min($lineSubtotal * 0.05, 5000.0), 2) : 0.0;
            $shipping = ($i % 3 === 0) ? (float) (1000 + (($i % 5) * 500)) : 0.0;
            $grandTotal = round(max(0.0, $lineSubtotal + $taxAmount - $discount + $shipping), 2);

            // 95% Received, 3% Ordered, 2% Pending
            $mod100 = $i % 100;
            $status = $mod100 < 95 ? 'Received' : ($mod100 < 98 ? 'Ordered' : 'Pending');

            // 70% Paid, 18% Partial, 12% Unpaid
            $payMod = $i % 100;
            if ($payMod < 70) {
                $paymentStatus = 'Paid';
                $paidAmount = $grandTotal;
            } elseif ($payMod < 88) {
                $paymentStatus = 'Partial';
                $paidAmount = round($grandTotal * 0.5, 2);
            } else {
                $paymentStatus = 'Unpaid';
                $paidAmount = 0.0;
            }
            $dueAmount = round(max(0.0, $grandTotal - $paidAmount), 2);
            $paymentType = $paidAmount <= 0 ? 'Cash' : $payTypes[$i % count($payTypes)];

            $paymentsPayload = null;
            if ($paidAmount > 0.001) {
                if ($paymentType === 'Split Payment') {
                    $leg1 = round($paidAmount * 0.6, 2);
                    $leg2 = round($paidAmount - $leg1, 2);
                    $paymentsPayload = json_encode([
                        [
                            'id' => 1,
                            'reference_no' => "PAY-{$refNo}-01",
                            'payment_date' => $txDate,
                            'payment_type' => 'Cash',
                            'amount' => $leg1,
                            'received_amount' => $leg1,
                            'change_amount' => 0.0,
                            'cash_register_id' => null,
                            'user_name' => $actor['name'],
                            'user_role' => $actor['role'],
                            'notes' => 'Split payment leg 1',
                        ],
                        [
                            'id' => 2,
                            'reference_no' => "PAY-{$refNo}-02",
                            'payment_date' => $txDate,
                            'payment_type' => 'KBZPay',
                            'amount' => $leg2,
                            'received_amount' => $leg2,
                            'change_amount' => 0.0,
                            'cash_register_id' => null,
                            'user_name' => $actor['name'],
                            'user_role' => $actor['role'],
                            'notes' => 'Split payment leg 2',
                        ],
                    ]);
                } else {
                    $paymentsPayload = json_encode([
                        [
                            'id' => 1,
                            'reference_no' => "PAY-{$refNo}-01",
                            'payment_date' => $txDate,
                            'payment_type' => $paymentType,
                            'amount' => $paidAmount,
                            'received_amount' => $paidAmount,
                            'change_amount' => 0.0,
                            'cash_register_id' => null,
                            'user_name' => $actor['name'],
                            'user_role' => $actor['role'],
                            'notes' => 'Purchase payment',
                        ],
                    ]);
                }
            }

            $purchaseRows[] = [
                'reference_no' => $refNo,
                'supplier_id' => $supplier['id'],
                'supplier_name' => $supplier['name'],
                'warehouse_id' => $outlet['id'],
                'warehouse_name' => $outlet['name'],
                'date' => $txDate,
                'status' => $status,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'is_tax_recoverable' => $taxRate > 0 ? 1 : 0,
                'discount' => $discount,
                'shipping' => $shipping,
                'grand_total' => $grandTotal,
                'paid_amount' => $paidAmount,
                'due_amount' => $dueAmount,
                'returned_credit_amount' => 0.0,
                'payment_status' => $paymentStatus,
                'payment_type' => $paymentType,
                'cash_register_id' => null,
                'payments_payload' => $paymentsPayload,
                'notes' => "Enterprise procurement voucher {$refNo}",
                'created_by' => $actor['name'],
                'user_id' => $actor['id'],
                'user_name' => $actor['name'],
                'user_role' => $actor['role'],
                'has_register_split' => 0,
                'created_at' => $txDate,
                'updated_at' => $now,
            ];

            $purchaseSpecs[$refNo] = [
                'warehouse_id' => $outlet['id'],
                'date' => $txDate,
                'status' => $status,
                'product_id' => $sku['product_id'],
                'variant_id' => $sku['variant_id'],
                'unit_id' => $unitId,
                'unit_name' => $unitName,
                'conv_rate' => $convRate,
                'product_code' => $sku['code'],
                'product_name' => $sku['name'],
                'variant_name' => $sku['variant_name'],
                'unit_cost' => $unitCost,
                'base_unit_cost' => $baseUnitCost,
                'qty' => $qty,
                'base_qty' => $baseQty,
                // Order-level tax & discount are already recorded on `purchases` header;
                // line subtotal is ex-tax/ex-discount so item tax/discount must remain 0.0.
                'tax' => 0.0,
                'discount' => 0.0,
                'subtotal' => $lineSubtotal,
            ];

            if (count($purchaseRows) >= 500) {
                $this->insertChunks('purchases', $purchaseRows, 500);
            }
        }
        $this->insertChunks('purchases', $purchaseRows, 500);

        // Fetch inserted purchase IDs and bulk insert purchase_items
        $dbPurchases = DB::table('purchases')
            ->where('reference_no', 'like', self::REF_PREFIX . '%')
            ->orderBy('id')
            ->get(['id', 'reference_no']);

        $itemRows = [];
        $purchaseIdToRef = [];
        foreach ($dbPurchases as $dp) {
            $ref = (string) $dp->reference_no;
            if (!isset($purchaseSpecs[$ref])) {
                continue;
            }
            $spec = $purchaseSpecs[$ref];
            $pid = (int) $dp->id;
            $purchaseIdToRef[$pid] = $ref;

            $itemRows[] = [
                'purchase_id' => $pid,
                'product_id' => $spec['product_id'],
                'product_variant_id' => $spec['variant_id'],
                'unit_id' => $spec['unit_id'],
                'unit_name' => $spec['unit_name'],
                'conversion_rate' => $spec['conv_rate'],
                'product_code' => $spec['product_code'],
                'product_name' => $spec['product_name'],
                'variant_name' => $spec['variant_name'],
                'unit_cost' => $spec['unit_cost'],
                'base_unit_cost' => $spec['base_unit_cost'],
                'quantity' => $spec['qty'],
                'base_quantity' => $spec['base_qty'],
                'tax' => $spec['tax'],
                'discount' => $spec['discount'],
                'subtotal' => $spec['subtotal'],
                'created_at' => $spec['date'],
                'updated_at' => $now,
            ];

            if (count($itemRows) >= 500) {
                $this->insertChunks('purchase_items', $itemRows, 500);
            }
        }
        $this->insertChunks('purchase_items', $itemRows, 500);

        // Fetch inserted purchase_items to create FIFO inventory_batches + stock_movements for Received purchases
        $dbItems = DB::table('purchase_items')
            ->orderBy('id')
            ->get(['id', 'purchase_id']);

        $batchRows = [];
        $movementRows = [];
        foreach ($dbItems as $item) {
            $pId = (int) $item->purchase_id;
            if (!isset($purchaseIdToRef[$pId])) {
                continue;
            }
            $ref = $purchaseIdToRef[$pId];
            $spec = $purchaseSpecs[$ref];
            if ($spec['status'] !== 'Received') {
                continue;
            }

            $whId = $spec['warehouse_id'];
            $prodId = $spec['product_id'];
            $varId = $spec['variant_id'];
            $varKey = $varId ?? 0;
            $balKey = "{$whId}:{$prodId}:{$varKey}";
            $balanceMap[$balKey] = round(($balanceMap[$balKey] ?? 0.0) + $spec['base_qty'], 4);

            $batchRows[] = [
                'warehouse_id' => $whId,
                'product_id' => $prodId,
                'product_variant_id' => $varId,
                'purchase_item_id' => (int) $item->id,
                'batch_number' => "BCH-{$ref}",
                'source_type' => 'purchase',
                'source_reference' => $ref,
                'received_date' => $spec['date'],
                'unit_cost' => $spec['base_unit_cost'],
                'initial_quantity' => $spec['base_qty'],
                'remaining_quantity' => $spec['base_qty'],
                'status' => 'active',
                'created_by' => $actor['id'],
                'notes' => "Received via {$ref}",
                'created_at' => $spec['date'],
                'updated_at' => $now,
            ];

            $movementRows[] = [
                'warehouse_id' => $whId,
                'product_id' => $prodId,
                'product_variant_id' => $varId,
                'movement_type' => 'purchase',
                'reference_type' => 'purchase',
                'reference_id' => (string) $pId,
                'quantity_in' => $spec['base_qty'],
                'quantity_out' => 0.0,
                'balance_after' => $balanceMap[$balKey],
                'unit_cost' => $spec['base_unit_cost'],
                'created_by' => $actor['id'],
                'note' => "Purchase receipt {$ref}",
                'created_at' => $spec['date'],
            ];

            if (count($batchRows) >= 500) {
                $this->insertChunks('inventory_batches', $batchRows, 500);
                $this->insertChunks('stock_movements', $movementRows, 500);
            }
        }
        $this->insertChunks('inventory_batches', $batchRows, 500);
        $this->insertChunks('stock_movements', $movementRows, 500);

        $this->syncStockBalancesAndProductTotals();
        $this->syncReferenceCounter('purchase', self::REF_PREFIX, self::START_SEQ + self::TARGET_COUNT - 1);
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private function ensureEnterpriseSuppliers(): array
    {
        if (DB::table('suppliers')->count() === 0) {
            $this->call(SupplierSeeder::class);
        }

        $extraNames = [
            'Apex Global Logistics & Wholesale',
            'Golden Myanmar FMCG Distributors',
            'Shwe Taung Consumer Supply Co.',
            'Yangon Premier Trading Group',
            'Mandalay Apparel & Textile Hub',
            'Asia Pacific Beverage Imports',
            'Ayarwady Agro & Grain Co.',
            'Evergreen Electronics Distribution',
            'Diamond Star Household Wholesale',
        ];

        foreach ($extraNames as $idx => $name) {
            Supplier::firstOrCreate(
                ['name' => $name],
                [
                    'contact_person' => "Manager " . ($idx + 1),
                    'phone' => sprintf('0979000%04d', $idx + 101),
                    'email' => sprintf('supplier%02d@retailpos.com', $idx + 1),
                    'category' => 'General',
                    'country' => 'Myanmar',
                    'city' => ($idx % 2 === 0) ? 'Yangon' : 'Mandalay',
                    'address' => 'Industrial Zone, Myanmar',
                    'balance_due' => 0.0,
                    'payment_terms' => 'Net 30',
                    'status' => 'Active',
                    'notes' => 'Enterprise wholesale supplier',
                ]
            );
        }

        return DB::table('suppliers')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'name' => (string) $s->name])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildPurchaseSkuPool(): array
    {
        $purchLinks = [];
        $links = DB::table('product_unit_links')
            ->where('unit_type', 'purchase')
            ->where('is_default', 1)
            ->get(['product_id', 'unit_id', 'unit_name', 'conversion_rate']);
        foreach ($links as $l) {
            $purchLinks[(int) $l->product_id] = [
                'unit_id' => $l->unit_id ? (int) $l->unit_id : null,
                'unit_name' => (string) $l->unit_name,
                'conv' => (float) $l->conversion_rate,
            ];
        }

        $products = DB::table('products')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'cost_price', 'has_variants', 'base_unit_id', 'unit_name'])
            ->keyBy('id');

        $pool = [];
        foreach ($products as $p) {
            if (!$p->has_variants) {
                $pl = $purchLinks[(int) $p->id] ?? null;
                $pool[] = [
                    'product_id' => (int) $p->id,
                    'variant_id' => null,
                    'code' => (string) $p->code,
                    'name' => (string) $p->name,
                    'variant_name' => null,
                    'cost' => max(100.0, (float) $p->cost_price),
                    'base_unit_id' => $p->base_unit_id ? (int) $p->base_unit_id : null,
                    'base_unit_name' => (string) $p->unit_name,
                    'purch_unit_id' => $pl ? $pl['unit_id'] : ($p->base_unit_id ? (int) $p->base_unit_id : null),
                    'purch_unit_name' => $pl ? $pl['unit_name'] : (string) $p->unit_name,
                    'purch_conv' => $pl ? $pl['conv'] : 1.0,
                ];
            }
        }

        $variants = DB::table('product_variants')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->limit(6000)
            ->get(['id', 'product_id', 'name', 'sku', 'cost_price']);
        foreach ($variants as $v) {
            $p = $products->get((int) $v->product_id);
            if (!$p) {
                continue;
            }
            $pl = $purchLinks[(int) $p->id] ?? null;
            $pool[] = [
                'product_id' => (int) $p->id,
                'variant_id' => (int) $v->id,
                'code' => (string) $v->sku,
                'name' => (string) $p->name,
                'variant_name' => (string) $v->name,
                'cost' => max(100.0, (float) $v->cost_price),
                'base_unit_id' => $p->base_unit_id ? (int) $p->base_unit_id : null,
                'base_unit_name' => (string) $p->unit_name,
                'purch_unit_id' => $pl ? $pl['unit_id'] : ($p->base_unit_id ? (int) $p->base_unit_id : null),
                'purch_unit_name' => $pl ? $pl['unit_name'] : (string) $p->unit_name,
                'purch_conv' => $pl ? $pl['conv'] : 1.0,
            ];
        }

        return $pool;
    }
}
