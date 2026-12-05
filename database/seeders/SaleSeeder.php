<?php

namespace Database\Seeders;

use App\Models\Customer;
use Database\Seeders\Concerns\BulkSeederHelpers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SaleSeeder extends Seeder
{
    use BulkSeederHelpers;

    public const TARGET_COUNT = 15000;
    public const REF_PREFIX = 'SA_';
    public const START_SEQ = 10001;

    public function run(): void
    {
        $this->prepareForBulkSeeding();

        $existing = (int) DB::table('sales')->count();
        if ($existing >= self::TARGET_COUNT) {
            return;
        }

        if (DB::table('products')->whereNull('deleted_at')->count() === 0) {
            $this->call(ProductSeeder::class);
        }

        $outlets = $this->ensureEnterpriseOutlets();
        $customers = $this->ensureEnterpriseCustomers();
        $actor = $this->resolveSeedActor();
        $balanceMap = $this->loadStockBalanceMap();

        $outletNameById = [];
        foreach ($outlets as $o) {
            $outletNameById[$o['id']] = $o['name'];
        }

        // Load sellable active batches with plenty of remaining stock (>= 40) across outlets
        $batches = DB::table('inventory_batches as ib')
            ->join('products as p', 'p.id', '=', 'ib.product_id')
            ->leftJoin('product_variants as pv', 'pv.id', '=', 'ib.product_variant_id')
            ->where('ib.status', 'active')
            ->where('ib.remaining_quantity', '>=', 40)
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
                'p.retail_price',
                'p.wholesale_price',
                'pv.sku as variant_sku',
                'pv.name as variant_name',
                'pv.selling_price as variant_retail_price',
                'pv.wholesale_price as variant_wholesale_price',
            ])
            ->get()
            ->all();

        if (empty($batches)) {
            return;
        }

        // Map multi-unit sale links (mid pack 6x/10x) by product_id
        $salePackLinks = [];
        $links = DB::table('product_unit_links')
            ->where('unit_type', 'sale')
            ->where('conversion_rate', '>', 1)
            ->orderBy('conversion_rate')
            ->get(['product_id', 'unit_id', 'unit_name', 'conversion_rate']);
        foreach ($links as $l) {
            $pid = (int) $l->product_id;
            if (!isset($salePackLinks[$pid])) {
                $salePackLinks[$pid] = [
                    'unit_id' => $l->unit_id ? (int) $l->unit_id : null,
                    'unit_name' => (string) $l->unit_name,
                    'conv' => (float) $l->conversion_rate,
                ];
            }
        }

        $batchCount = count($batches);
        $batchRem = [];
        foreach ($batches as $b) {
            $batchRem[(int) $b->batch_id] = (float) $b->remaining_quantity;
        }

        $customerCount = count($customers);
        $payTypes = ['Cash', 'KBZPay', 'WavePay', 'Split Payment'];
        $now = now()->format('Y-m-d H:i:s');

        $saleRows = [];
        $saleSpecs = [];
        $deductionsByBatchId = [];

        for ($i = 0; $i < self::TARGET_COUNT; $i++) {
            $seq = self::START_SEQ + $i;
            $refNo = self::REF_PREFIX . sprintf('%07d', $seq);
            $txDate = $this->spreadDateTime($i, self::TARGET_COUNT, 355);

            // Pick a batch with enough remaining stock
            $slot = ($i * 3) % $batchCount;
            $b = $batches[$slot];
            $batchId = (int) $b->batch_id;

            // 25% multi-unit sale pack (6x/10x), 75% base unit (qty 1..3)
            $pl = $salePackLinks[(int) $b->product_id] ?? null;
            $useMultiUnit = ($i % 4 === 0) && $pl !== null && ($batchRem[$batchId] ?? 0) >= $pl['conv'];
            $convRate = $useMultiUnit ? $pl['conv'] : 1.0;
            $unitId = $useMultiUnit ? $pl['unit_id'] : ($b->base_unit_id ? (int) $b->base_unit_id : null);
            $unitName = $useMultiUnit ? $pl['unit_name'] : (string) $b->base_unit_name;
            $qty = $useMultiUnit ? 1.0 : (float) (1 + ($i % 3));
            $baseQty = round($qty * $convRate, 4);

            if (($batchRem[$batchId] ?? 0.0) < $baseQty) {
                // Fallback to 1 base unit on any available batch
                $useMultiUnit = false;
                $convRate = 1.0;
                $qty = 1.0;
                $baseQty = 1.0;
                $unitId = $b->base_unit_id ? (int) $b->base_unit_id : null;
                $unitName = (string) $b->base_unit_name;
            }

            $batchRem[$batchId] -= $baseQty;
            $deductionsByBatchId[$batchId] = ($deductionsByBatchId[$batchId] ?? 0.0) + $baseQty;

            $isWholesale = ($i % 10 >= 7); // 30% wholesale, 70% retail
            $baseRetail = $b->product_variant_id
                ? (float) ($b->variant_retail_price ?: $b->retail_price)
                : (float) $b->retail_price;
            $baseWholesale = $b->product_variant_id
                ? (float) ($b->variant_wholesale_price ?: $b->wholesale_price)
                : (float) $b->wholesale_price;
            $baseUnitPrice = $isWholesale ? max($baseWholesale, (float) $b->unit_cost) : max($baseRetail, (float) $b->unit_cost);
            $unitPrice = round($baseUnitPrice * $convRate, 2);
            $lineSubtotal = round($unitPrice * $qty, 2);

            $baseUnitCost = (float) $b->unit_cost;
            $totalCogs = round($baseUnitCost * $baseQty, 4);

            $taxRate = ($i % 5 === 0) ? 5.0 : 0.0;
            $taxAmount = round($lineSubtotal * ($taxRate / 100.0), 2);
            $discount = ($i % 7 === 0) ? round(min($lineSubtotal * 0.05, 3000.0), 2) : 0.0;
            $shipping = ($i % 8 === 0) ? 1500.0 : 0.0;
            $grandTotal = round(max(0.0, $lineSubtotal + $taxAmount - $discount + $shipping), 2);

            $payMod = $i % 100;
            if ($payMod < 75) {
                $paymentStatus = 'Paid';
                $paidAmount = $grandTotal;
            } elseif ($payMod < 90) {
                $paymentStatus = 'Partial';
                $paidAmount = round($grandTotal * 0.5, 2);
            } else {
                $paymentStatus = 'Unpaid';
                $paidAmount = 0.0;
            }
            $dueAmount = round(max(0.0, $grandTotal - $paidAmount), 2);
            $paymentType = $paidAmount <= 0 ? 'Cash' : $payTypes[$i % count($payTypes)];

            $customer = $customers[$i % $customerCount];
            $whId = (int) $b->warehouse_id;
            $whName = $outletNameById[$whId] ?? 'defaultwarehouse';

            $saleRows[] = [
                'reference_no' => $refNo,
                'idempotency_key' => null,
                'customer_id' => $customer['id'],
                'quotation_id' => null,
                'customer_name' => $customer['name'],
                'warehouse_id' => $whId,
                'warehouse_name' => $whName,
                'date' => $txDate,
                'status' => 'Completed',
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'discount' => $discount,
                'redeemed_points' => 0,
                'points_discount' => 0.0,
                'shipping' => $shipping,
                'subtotal' => $lineSubtotal,
                'grand_total' => $grandTotal,
                'total_cogs' => $totalCogs,
                'paid_amount' => $paidAmount,
                'due_amount' => $dueAmount,
                'returned_credit_amount' => 0.0,
                'change_amount' => 0.0,
                'payment_status' => $paymentStatus,
                'payment_type' => $paymentType,
                'notes' => $isWholesale ? "Wholesale order {$refNo}" : "Retail sale {$refNo}",
                'void_reason' => null,
                'voided_by' => null,
                'voided_at' => null,
                'pos_flag' => ($i % 5 < 3) ? 1 : 0,
                'is_offline_sync' => 0,
                'offline_synced_at' => null,
                'late_offline_reconciliation' => 0,
                'cash_register_id' => null,
                'created_by' => $actor['name'],
                'user_id' => $actor['id'],
                'user_name' => $actor['name'],
                'user_role' => $actor['role'],
                'created_at' => $txDate,
                'updated_at' => $now,
            ];

            $saleSpecs[$refNo] = [
                'batch_id' => $batchId,
                'warehouse_id' => $whId,
                'product_id' => (int) $b->product_id,
                'variant_id' => $b->product_variant_id ? (int) $b->product_variant_id : null,
                'unit_id' => $unitId,
                'unit_name' => $unitName,
                'conv_rate' => $convRate,
                'product_code' => $b->product_variant_id ? (string) ($b->variant_sku ?: $b->product_code) : (string) $b->product_code,
                'product_name' => (string) $b->product_name,
                'variant_name' => $b->variant_name ? (string) $b->variant_name : null,
                'unit_price' => $unitPrice,
                'base_unit_price' => $baseUnitPrice,
                'base_unit_cost' => $baseUnitCost,
                'qty' => $qty,
                'base_qty' => $baseQty,
                // Order-level tax & discount are already recorded on `sales` header;
                // line subtotal is ex-tax/ex-discount so item tax/discount must remain 0.0.
                'tax' => 0.0,
                'discount' => 0.0,
                'subtotal' => $lineSubtotal,
                'total_cogs' => $totalCogs,
                'paid_amount' => $paidAmount,
                'payment_type' => $paymentType,
                'date' => $txDate,
            ];

            if (count($saleRows) >= 500) {
                $this->insertChunks('sales', $saleRows, 500);
            }
        }
        $this->insertChunks('sales', $saleRows, 500);

        // Fetch inserted sales -> insert sale_items + sale_payments + stock_movements
        $dbSales = DB::table('sales')
            ->where('reference_no', 'like', self::REF_PREFIX . '%')
            ->orderBy('id')
            ->get(['id', 'reference_no']);

        $saleItemRows = [];
        $paymentRows = [];
        $movementRows = [];
        $saleIdToRef = [];

        foreach ($dbSales as $ds) {
            $ref = (string) $ds->reference_no;
            if (!isset($saleSpecs[$ref])) {
                continue;
            }
            $sp = $saleSpecs[$ref];
            $saleId = (int) $ds->id;
            $saleIdToRef[$saleId] = $ref;

            $saleItemRows[] = [
                'sale_id' => $saleId,
                'product_id' => $sp['product_id'],
                'product_variant_id' => $sp['variant_id'],
                'unit_id' => $sp['unit_id'],
                'unit_name' => $sp['unit_name'],
                'conversion_rate' => $sp['conv_rate'],
                'product_code' => $sp['product_code'],
                'product_name' => $sp['product_name'],
                'variant_name' => $sp['variant_name'],
                'unit_price' => $sp['unit_price'],
                'base_unit_price' => $sp['base_unit_price'],
                'base_unit_cost' => $sp['base_unit_cost'],
                'quantity' => $sp['qty'],
                'base_quantity' => $sp['base_qty'],
                'tax' => $sp['tax'],
                'discount' => $sp['discount'],
                'subtotal' => $sp['subtotal'],
                'total_cogs' => $sp['total_cogs'],
                'created_at' => $sp['date'],
                'updated_at' => $now,
            ];

            if ($sp['paid_amount'] > 0.001) {
                if ($sp['payment_type'] === 'Split Payment') {
                    $leg1 = round($sp['paid_amount'] * 0.6, 2);
                    $leg2 = round($sp['paid_amount'] - $leg1, 2);
                    $paymentRows[] = [
                        'sale_id' => $saleId,
                        'reference_no' => "PAY-{$ref}-01",
                        'payment_date' => $sp['date'],
                        'payment_type' => 'Cash',
                        'cash_register_id' => null,
                        'amount' => $leg1,
                        'received_amount' => $leg1,
                        'change_amount' => 0.0,
                        'notes' => 'Split sale payment leg 1',
                        'created_by' => $actor['name'],
                        'user_id' => $actor['id'],
                        'user_name' => $actor['name'],
                        'user_role' => $actor['role'],
                        'preserved_on_void' => 0,
                        'created_at' => $sp['date'],
                        'updated_at' => $now,
                    ];
                    $paymentRows[] = [
                        'sale_id' => $saleId,
                        'reference_no' => "PAY-{$ref}-02",
                        'payment_date' => $sp['date'],
                        'payment_type' => 'KBZPay',
                        'cash_register_id' => null,
                        'amount' => $leg2,
                        'received_amount' => $leg2,
                        'change_amount' => 0.0,
                        'notes' => 'Split sale payment leg 2',
                        'created_by' => $actor['name'],
                        'user_id' => $actor['id'],
                        'user_name' => $actor['name'],
                        'user_role' => $actor['role'],
                        'preserved_on_void' => 0,
                        'created_at' => $sp['date'],
                        'updated_at' => $now,
                    ];
                } else {
                    $paymentRows[] = [
                        'sale_id' => $saleId,
                        'reference_no' => "PAY-{$ref}-01",
                        'payment_date' => $sp['date'],
                        'payment_type' => $sp['payment_type'],
                        'cash_register_id' => null,
                        'amount' => $sp['paid_amount'],
                        'received_amount' => $sp['paid_amount'],
                        'change_amount' => 0.0,
                        'notes' => 'Sale payment',
                        'created_by' => $actor['name'],
                        'user_id' => $actor['id'],
                        'user_name' => $actor['name'],
                        'user_role' => $actor['role'],
                        'preserved_on_void' => 0,
                        'created_at' => $sp['date'],
                        'updated_at' => $now,
                    ];
                }
            }

            $whId = $sp['warehouse_id'];
            $prodId = $sp['product_id'];
            $varId = $sp['variant_id'];
            $varKey = $varId ?? 0;
            $balKey = "{$whId}:{$prodId}:{$varKey}";
            $balanceMap[$balKey] = round(max(0.0, ($balanceMap[$balKey] ?? 0.0) - $sp['base_qty']), 4);

            $movementRows[] = [
                'warehouse_id' => $whId,
                'product_id' => $prodId,
                'product_variant_id' => $varId,
                'movement_type' => 'sale',
                'reference_type' => 'sale',
                'reference_id' => (string) $saleId,
                'quantity_in' => 0.0,
                'quantity_out' => $sp['base_qty'],
                'balance_after' => $balanceMap[$balKey],
                'unit_cost' => $sp['base_unit_cost'],
                'created_by' => $actor['id'],
                'note' => "Sale voucher {$ref}",
                'created_at' => $sp['date'],
            ];

            if (count($saleItemRows) >= 500) {
                $this->insertChunks('sale_items', $saleItemRows, 500);
                $this->insertChunks('stock_movements', $movementRows, 500);
            }
            if (count($paymentRows) >= 500) {
                $this->insertChunks('sale_payments', $paymentRows, 500);
            }
        }
        $this->insertChunks('sale_items', $saleItemRows, 500);
        $this->insertChunks('sale_payments', $paymentRows, 500);
        $this->insertChunks('stock_movements', $movementRows, 500);

        // Insert FIFO sale_item_cost_layers
        $dbSaleItems = DB::table('sale_items')->orderBy('id')->get(['id', 'sale_id']);
        $layerRows = [];
        foreach ($dbSaleItems as $si) {
            $saleId = (int) $si->sale_id;
            if (!isset($saleIdToRef[$saleId])) {
                continue;
            }
            $sp = $saleSpecs[$saleIdToRef[$saleId]];
            $layerRows[] = [
                'sale_id' => $saleId,
                'sale_item_id' => (int) $si->id,
                'inventory_batch_id' => $sp['batch_id'],
                'base_quantity' => $sp['base_qty'],
                'unit_cost' => $sp['base_unit_cost'],
                'total_cost' => $sp['total_cogs'],
                'date' => $sp['date'],
                'created_at' => $sp['date'],
            ];

            if (count($layerRows) >= 500) {
                $this->insertChunks('sale_item_cost_layers', $layerRows, 500);
            }
        }
        $this->insertChunks('sale_item_cost_layers', $layerRows, 500);

        $this->applyBatchDeductions($deductionsByBatchId);
        $this->syncStockBalancesAndProductTotals();
        $this->syncReferenceCounter('sale', self::REF_PREFIX, self::START_SEQ + self::TARGET_COUNT - 1);

        // Sync customer aggregates for customer reports
        DB::statement(
            "UPDATE customers c
             JOIN (
                 SELECT customer_id, SUM(grand_total) AS spent, COUNT(*) AS visits
                 FROM sales
                 WHERE status = 'Completed' AND customer_id IS NOT NULL
                 GROUP BY customer_id
             ) s ON s.customer_id = c.id
             SET c.total_spent = s.spent,
                 c.total_visits = s.visits,
                 c.updated_at = ?",
            [$now]
        );
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private function ensureEnterpriseCustomers(): array
    {
        if (DB::table('customers')->count() === 0) {
            $this->call(CustomerSeeder::class);
        }

        $extraCustomers = [
            'Daw Aye Myint', 'U Aung Ko Ko', 'Ma Su Hlaing', 'Ko Min Thant',
            'Daw Khin Marlar', 'U Zaw Win Htut', 'Ma Thinzar Oo', 'Ko Htet Aung',
            'Shwe Padauk Mini Mart', 'City Star Wholesale Mart', 'Mandalay Plaza Retail',
            'Taunggyi Fresh Mart', 'Bago Family Store', 'Naypyidaw Express Shop',
        ];

        foreach ($extraCustomers as $idx => $name) {
            Customer::firstOrCreate(
                ['name' => $name],
                [
                    'customer_id' => sprintf('CUST-%03d', $idx + 2),
                    'phone' => sprintf('0945000%04d', $idx + 101),
                    'email' => sprintf('customer%02d@retailpos.com', $idx + 2),
                    'tier' => 'General',
                    'reward_points' => 0,
                    'total_spent' => 0.0,
                    'total_visits' => 0,
                    'avatar' => null,
                    'status' => 'Active',
                    'notes' => 'Enterprise seeded customer',
                ]
            );
        }

        return DB::table('customers')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name])
            ->all();
    }
}
