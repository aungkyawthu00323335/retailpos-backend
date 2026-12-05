<?php

namespace App\Services;

use App\Support\AdjustmentReasonCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Senior Accounting Audit & FIFO Valuation Reconciliation Engine.
 * Compares Book Stock Balances against active FIFO Batch Subledgers,
 * computes authoritative FIFO Asset Valuation (with legacy unbatched fallback),
 * and audits Stock Adjustment Cost Layers & P&L vs Non-P&L classifications.
 */
class InventoryReconciliationService
{
    /** @var array<string, bool> */
    private static array $tableExistsCache = [];
    /** @var array<string, array<string, int>> */
    private static array $columnListingCache = [];

    private function schemaKey(): string
    {
        $conn = DB::connection();
        return $conn->getName() . ':' . spl_object_id($conn->getPdo());
    }

    private function cachedHasTable(string $table): bool
    {
        $key = $this->schemaKey() . ':' . $table;
        if (!array_key_exists($key, self::$tableExistsCache)) {
            self::$tableExistsCache[$key] = Schema::hasTable($table);
        }
        return self::$tableExistsCache[$key];
    }

    private function cachedColumnMap(string $table): array
    {
        $key = $this->schemaKey() . ':' . $table;
        if (!array_key_exists($key, self::$columnListingCache)) {
            self::$columnListingCache[$key] = array_flip(Schema::getColumnListing($table));
        }
        return self::$columnListingCache[$key];
    }

    /**
     * Fast SQL-level portfolio valuation totals without loading all products/variants/batches into PHP.
     */
    public function computeValuationSummary(
        ?int $warehouseId = null,
        ?array $allowedWarehouseIds = null,
        ?array $productIds = null,
        ?int $knownActiveProductCount = null,
        bool $includeInTransit = true,
        $productIdsSubQuery = null,
        bool $includeMasterAndRetail = true
    ): array {
        if ($productIds !== null) {
            $productIds = array_values(array_unique(array_map('intval', $productIds)));
            if (empty($productIds)) {
                return [
                    'total_book_qty' => 0.0,
                    'total_fifo_qty' => 0.0,
                    'total_unbatched_qty' => 0.0,
                    'in_transit_qty' => 0.0,
                    'in_transit_valuation' => 0.0,
                    'total_inventory_valuation_with_in_transit' => 0.0,
                    'master_valuation' => 0.0,
                    'fifo_batch_valuation' => 0.0,
                    'effective_valuation' => 0.0,
                    'retail_valuation' => 0.0,
                    'valuation_variance' => 0.0,
                ];
            }
            $chunkLimit = DB::connection()->getDriverName() === 'sqlite' ? 400 : 2000;
            if (count($productIds) > $chunkLimit) {
                $acc = [
                    'total_book_qty' => 0.0,
                    'total_fifo_qty' => 0.0,
                    'total_unbatched_qty' => 0.0,
                    'in_transit_qty' => 0.0,
                    'in_transit_valuation' => 0.0,
                    'master_valuation' => 0.0,
                    'fifo_batch_valuation' => 0.0,
                    'effective_valuation' => 0.0,
                    'retail_valuation' => 0.0,
                ];
                foreach (array_chunk($productIds, $chunkLimit) as $chunk) {
                    $part = $this->computeValuationSummary(
                        $warehouseId,
                        $allowedWarehouseIds,
                        $chunk,
                        null,
                        $includeInTransit,
                        null,
                        $includeMasterAndRetail
                    );
                    foreach ($acc as $k => $_) {
                        $acc[$k] += (float)$part[$k];
                    }
                }
                return [
                    'total_book_qty' => round($acc['total_book_qty'], 4),
                    'total_fifo_qty' => round($acc['total_fifo_qty'], 4),
                    'total_unbatched_qty' => round($acc['total_unbatched_qty'], 4),
                    'in_transit_qty' => round($acc['in_transit_qty'], 4),
                    'in_transit_valuation' => round($acc['in_transit_valuation'], 2),
                    'total_inventory_valuation_with_in_transit' => round($acc['effective_valuation'] + $acc['in_transit_valuation'], 2),
                    'master_valuation' => round($acc['master_valuation'], 2),
                    'fifo_batch_valuation' => round($acc['fifo_batch_valuation'], 2),
                    'effective_valuation' => round($acc['effective_valuation'], 2),
                    'retail_valuation' => round($acc['retail_valuation'], 2),
                    'valuation_variance' => round($acc['fifo_batch_valuation'] - $acc['master_valuation'], 2),
                ];
            }
        }

        $driver = DB::connection()->getDriverName();
        $hasVariantsTable = $this->cachedHasTable('product_variants');

        // Fast MySQL/MariaDB zero-LATERAL-DERIVED portfolio path:
        // Avoids MariaDB 10.4's split_materialized LATERAL DERIVED bug (which turned a 90k x 140k
        // valuation into a 6–13s nested-loop filesort) by scanning covering indexes in a single
        // 64-bucket pass with orthogonal invariants, and only inspecting mismatched SKUs if any exist.
        if (
            in_array($driver, ['mysql', 'mariadb'], true)
            && $productIds === null
            && $productIdsSubQuery === null
        ) {
            return $this->computeValuationSummaryFastMysql(
                $warehouseId,
                $allowedWarehouseIds,
                $knownActiveProductCount,
                $includeInTransit,
                $includeMasterAndRetail,
                $hasVariantsTable
            );
        }

        $fifoBase = DB::table('inventory_batches as ib')
            ->join('products as p', 'p.id', '=', 'ib.product_id')
            ->whereNull('p.deleted_at')
            ->where('ib.status', 'active')
            ->where('ib.remaining_quantity', '>', 0.0001);
        if ($warehouseId !== null) {
            $fifoBase->where('ib.warehouse_id', $warehouseId);
        } elseif (!empty($allowedWarehouseIds)) {
            $fifoBase->whereIn('ib.warehouse_id', $allowedWarehouseIds);
        }
        if ($productIds !== null) {
            $fifoBase->whereIn('ib.product_id', $productIds);
        } elseif ($productIdsSubQuery !== null) {
            $fifoBase->whereIn('ib.product_id', clone $productIdsSubQuery);
        }

        $fifoTotals = (clone $fifoBase)->selectRaw('
            COALESCE(SUM(ib.remaining_quantity), 0) as fifo_qty,
            COALESCE(SUM(ib.remaining_quantity * ib.unit_cost), 0) as fifo_value
        ')->first();

        $totalFifoQty = (float)($fifoTotals->fifo_qty ?? 0.0);
        $fifoBatchValuation = (float)($fifoTotals->fifo_value ?? 0.0);

        $sbGrouped = DB::table('stock_balances')
            ->select([
                'warehouse_id',
                'product_id',
                DB::raw('COALESCE(product_variant_id, 0) as variant_key'),
                DB::raw('SUM(quantity) as book_qty'),
            ])
            ->groupBy('warehouse_id', 'product_id', 'product_variant_id');
        if ($warehouseId !== null) {
            $sbGrouped->where('warehouse_id', $warehouseId);
        } elseif (!empty($allowedWarehouseIds)) {
            $sbGrouped->whereIn('warehouse_id', $allowedWarehouseIds);
        }
        if ($productIds !== null) {
            $sbGrouped->whereIn('product_id', $productIds);
        } elseif ($productIdsSubQuery !== null) {
            $sbGrouped->whereIn('product_id', clone $productIdsSubQuery);
        }

        $fifoSkuSub = DB::table('inventory_batches')
            ->where('status', 'active')
            ->where('remaining_quantity', '>', 0.0001)
            ->select([
                'warehouse_id',
                'product_id',
                DB::raw('COALESCE(product_variant_id, 0) as variant_key'),
                DB::raw('SUM(remaining_quantity) as fifo_qty'),
                DB::raw('SUM(remaining_quantity * unit_cost) as fifo_value'),
            ])
            ->groupBy('warehouse_id', 'product_id', 'product_variant_id');
        if ($warehouseId !== null) {
            $fifoSkuSub->where('warehouse_id', $warehouseId);
        } elseif (!empty($allowedWarehouseIds)) {
            $fifoSkuSub->whereIn('warehouse_id', $allowedWarehouseIds);
        }
        if ($productIds !== null) {
            $fifoSkuSub->whereIn('product_id', $productIds);
        } elseif ($productIdsSubQuery !== null) {
            $fifoSkuSub->whereIn('product_id', clone $productIdsSubQuery);
        }

        // When warehouseId is fixed, (warehouse_id, product_id, variant_key) is unique in stock_balances
        // so direct table scan avoids derived-table grouping overhead completely.
        if ($warehouseId !== null) {
            $balJoin = DB::table('stock_balances as sb')
                ->join('products as p', 'p.id', '=', 'sb.product_id')
                ->where('sb.warehouse_id', $warehouseId)
                ->whereNull('p.deleted_at');
            if ($productIds !== null) {
                $balJoin->whereIn('sb.product_id', $productIds);
            } elseif ($productIdsSubQuery !== null) {
                $balJoin->whereIn('sb.product_id', clone $productIdsSubQuery);
            }
            $bookCol = 'sb.quantity';
            if ($totalFifoQty > 0.0001) {
                $balJoin->leftJoinSub($fifoSkuSub, 'fb', function ($join) {
                    $join->on('fb.warehouse_id', '=', 'sb.warehouse_id')
                        ->on('fb.product_id', '=', 'sb.product_id')
                        ->whereRaw('fb.variant_key = COALESCE(sb.product_variant_id, 0)');
                });
                $unbatchedExpr = "CASE WHEN ({$bookCol} - COALESCE(fb.fifo_qty, 0)) > 0.0001 THEN ({$bookCol} - COALESCE(fb.fifo_qty, 0)) ELSE 0 END";
                $cappedFifoValExpr = "CASE WHEN {$bookCol} <= 0.0001 THEN 0 WHEN COALESCE(fb.fifo_qty, 0) > ({$bookCol} + 0.0001) THEN ((COALESCE(fb.fifo_value, 0) * 1.0 * {$bookCol}) / fb.fifo_qty) ELSE COALESCE(fb.fifo_value, 0) END";
            } else {
                $unbatchedExpr = "CASE WHEN {$bookCol} > 0.0001 THEN {$bookCol} ELSE 0 END";
                $cappedFifoValExpr = '0';
            }
        } else {
            $balJoin = DB::query()
                ->fromSub($sbGrouped, 'sb')
                ->join('products as p', 'p.id', '=', 'sb.product_id')
                ->whereNull('p.deleted_at');
            $bookCol = 'sb.book_qty';
            if ($totalFifoQty > 0.0001) {
                $balJoin->leftJoinSub($fifoSkuSub, 'fb', function ($join) {
                    $join->on('fb.warehouse_id', '=', 'sb.warehouse_id')
                        ->on('fb.product_id', '=', 'sb.product_id')
                        ->on('fb.variant_key', '=', 'sb.variant_key');
                });
                $unbatchedExpr = "CASE WHEN ({$bookCol} - COALESCE(fb.fifo_qty, 0)) > 0.0001 THEN ({$bookCol} - COALESCE(fb.fifo_qty, 0)) ELSE 0 END";
                $cappedFifoValExpr = "CASE WHEN {$bookCol} <= 0.0001 THEN 0 WHEN COALESCE(fb.fifo_qty, 0) > ({$bookCol} + 0.0001) THEN ((COALESCE(fb.fifo_value, 0) * 1.0 * {$bookCol}) / fb.fifo_qty) ELSE COALESCE(fb.fifo_value, 0) END";
            } else {
                $unbatchedExpr = "CASE WHEN {$bookCol} > 0.0001 THEN {$bookCol} ELSE 0 END";
                $cappedFifoValExpr = '0';
            }
        }

        $costExpr = 'COALESCE(NULLIF(p.cost_price, 0), NULLIF(p.purchase_price, 0), 0)';
        $retailExpr = 'COALESCE(NULLIF(p.retail_price, 0), NULLIF(p.selling_price, 0), 0)';
        if ($hasVariantsTable) {
            if ($warehouseId !== null) {
                $balJoin->leftJoin('product_variants as pv', 'pv.id', '=', 'sb.product_variant_id');
            } else {
                $balJoin->leftJoin('product_variants as pv', 'pv.id', '=', 'sb.variant_key');
            }
            $varCols = $this->cachedColumnMap('product_variants');
            $vCost = isset($varCols['cost_price']) ? 'NULLIF(pv.cost_price, 0), ' : '';
            $vPurch = isset($varCols['purchase_price']) ? 'NULLIF(pv.purchase_price, 0), ' : '';
            $vSell = isset($varCols['selling_price']) ? 'NULLIF(pv.selling_price, 0), ' : '';
            $costExpr = "COALESCE({$vCost}{$vPurch}NULLIF(p.cost_price, 0), NULLIF(p.purchase_price, 0), 0)";
            $retailExpr = "COALESCE({$vSell}NULLIF(p.retail_price, 0), NULLIF(p.selling_price, 0), 0)";
        }

        $sbTotals = $balJoin->selectRaw("
            COUNT(DISTINCT p.id) as sb_prod_count,
            COALESCE(SUM({$bookCol}), 0) as total_book_qty,
            COALESCE(SUM({$unbatchedExpr}), 0) as total_unbatched_qty,
            COALESCE(SUM({$bookCol} * ({$costExpr})), 0) as master_valuation,
            COALESCE(SUM({$cappedFifoValExpr}), 0) as capped_fifo_valuation,
            COALESCE(SUM(({$unbatchedExpr}) * ({$costExpr})), 0) as unbatched_valuation,
            COALESCE(SUM({$bookCol} * ({$retailExpr})), 0) as retail_valuation
        ")->first();

        $sbProdCount = (int)($sbTotals->sb_prod_count ?? 0);
        $totalBookQty = (float)($sbTotals->total_book_qty ?? 0.0);
        $totalUnbatchedQty = (float)($sbTotals->total_unbatched_qty ?? 0.0);
        $masterValuation = (float)($sbTotals->master_valuation ?? 0.0);
        $cappedFifoValuation = (float)($sbTotals->capped_fifo_valuation ?? 0.0);
        $unbatchedValuation = (float)($sbTotals->unbatched_valuation ?? 0.0);
        $retailValuation = (float)($sbTotals->retail_valuation ?? 0.0);
        $effectiveValuation = $cappedFifoValuation + $unbatchedValuation;

        // Legacy fallback ONLY for products with zero stock_balances rows anywhere
        $expectedProdCount = $productIds !== null ? count($productIds) : $knownActiveProductCount;
        $skipLegacyFallback = ($expectedProdCount !== null && $sbProdCount >= $expectedProdCount);
        if ($warehouseId === null && empty($allowedWarehouseIds) && !$skipLegacyFallback) {
            $legacyQ = DB::table('products as p')
                ->whereNull('p.deleted_at')
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))
                        ->from('stock_balances as sb')
                        ->whereColumn('sb.product_id', 'p.id');
                });
            if ($productIds !== null) {
                $legacyQ->whereIn('p.id', $productIds);
            } elseif ($productIdsSubQuery !== null) {
                $legacyQ->whereIn('p.id', clone $productIdsSubQuery);
            }
            $legacyIds = $legacyQ->pluck('p.id')->all();
            if (!empty($legacyIds)) {
                $legacyVal = $this->computeValuation(null, $legacyIds, null);
                $totalBookQty += (float)$legacyVal['total_book_qty'];
                $totalUnbatchedQty += (float)$legacyVal['total_unbatched_qty'];
                $masterValuation += (float)$legacyVal['master_valuation'];
                $retailValuation += (float)$legacyVal['retail_valuation'];
                // Legacy products had zero stock_balances rows, so none of their valuation was counted in $cappedFifoValuation
                $effectiveValuation += (float)$legacyVal['effective_valuation'];
            }
        }

        $inTransit = $this->computeInTransitSummary($warehouseId, $allowedWarehouseIds, $productIds, $productIdsSubQuery, $includeInTransit);

        return [
            'total_book_qty' => round($totalBookQty, 4),
            'total_fifo_qty' => round($totalFifoQty, 4),
            'total_unbatched_qty' => round($totalUnbatchedQty, 4),
            'in_transit_qty' => round($inTransit['qty'], 4),
            'in_transit_valuation' => round($inTransit['val'], 2),
            'total_inventory_valuation_with_in_transit' => round($effectiveValuation + $inTransit['val'], 2),
            'master_valuation' => round($masterValuation, 2),
            'fifo_batch_valuation' => round($fifoBatchValuation, 2),
            'effective_valuation' => round($effectiveValuation, 2),
            'retail_valuation' => round($retailValuation, 2),
            'valuation_variance' => round($fifoBatchValuation - $masterValuation, 2),
        ];
    }

    /** @var array<string, bool> */
    private static array $indexExistsCache = [];

    private function cachedHasIndex(string $table, string $indexName): bool
    {
        $key = $this->schemaKey() . ':' . $table . ':' . $indexName;
        if (!array_key_exists($key, self::$indexExistsCache)) {
            $driver = DB::connection()->getDriverName();
            if ($driver === 'sqlite') {
                self::$indexExistsCache[$key] = false;
            } else {
                $rows = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);
                self::$indexExistsCache[$key] = !empty($rows);
            }
        }
        return self::$indexExistsCache[$key];
    }

    /**
     * High-performance MySQL/MariaDB valuation engine immune to MariaDB's LATERAL DERIVED bug.
     * Scans covering indexes on stock_balances & inventory_batches in 64 product-partitioned buckets
     * with orthogonal linear invariants, drilling into per-SKU discrepancies ONLY when detected.
     */
    private function computeValuationSummaryFastMysql(
        ?int $warehouseId,
        ?array $allowedWarehouseIds,
        ?int $knownActiveProductCount,
        bool $includeInTransit,
        bool $includeMasterAndRetail,
        bool $hasVariantsTable
    ): array {
        // 1. Check soft-deleted products (usually 0 -> avoids joining 140k batches against products!)
        $deletedIds = DB::table('products')->whereNotNull('deleted_at')->limit(201)->pluck('id')->all();
        $useJoinForDeleted = count($deletedIds) > 200;

        $applyWh = static function ($q, string $col) use ($warehouseId, $allowedWarehouseIds): void {
            if ($warehouseId !== null) {
                $q->where($col, $warehouseId);
            } elseif (!empty($allowedWarehouseIds)) {
                $q->whereIn($col, $allowedWarehouseIds);
            }
        };

        $sbFrom = ($warehouseId === null && empty($allowedWarehouseIds) && $this->cachedHasIndex('stock_balances', 'idx_sb_prod_var_wh_qty'))
            ? DB::raw('`stock_balances` as `sb` FORCE INDEX (`idx_sb_prod_var_wh_qty`)')
            : 'stock_balances as sb';
        $ibFrom = $this->cachedHasIndex('inventory_batches', 'idx_ib_status_wh_prod_var_rem')
            ? DB::raw('`inventory_batches` as `ib` FORCE INDEX (`idx_ib_status_wh_prod_var_rem`)')
            : 'inventory_batches as ib';

        // 2a. Zero-GROUP-BY covering-index single-row scan of stock_balances (leading product_id index = O(1) memory COUNT(DISTINCT)!)
        $sbAggQ = DB::table($sbFrom);
        if ($useJoinForDeleted) {
            $sbAggQ->join('products as p', 'p.id', '=', 'sb.product_id')->whereNull('p.deleted_at');
        } elseif (!empty($deletedIds)) {
            $sbAggQ->whereNotIn('sb.product_id', $deletedIds);
        }
        $applyWh($sbAggQ, 'sb.warehouse_id');
        $sbSelect = '
            COALESCE(SUM(sb.quantity), 0) as bq,
            SUM(CASE WHEN sb.quantity < -0.0001 THEN 1 ELSE 0 END) as neg_bq,
            COALESCE(SUM((sb.quantity + 0.0) * (sb.product_id + 1)), 0) as p_chk,
            COALESCE(SUM((sb.quantity + 0.0) * (COALESCE(sb.product_variant_id, 0) * 131 + sb.warehouse_id + 1)), 0) as vw_chk
        ';
        if ($warehouseId === null && empty($allowedWarehouseIds)) {
            $sbSelect = 'COUNT(DISTINCT sb.product_id) as prod_cnt, ' . $sbSelect;
        }
        $sbRow = $sbAggQ->selectRaw($sbSelect)->first();

        // 2b. Zero-GROUP-BY covering-index single-row scan of active inventory_batches
        $ibAggQ = DB::table($ibFrom)
            ->where('ib.status', 'active')
            ->where('ib.remaining_quantity', '>', 0.0001);
        if ($useJoinForDeleted) {
            $ibAggQ->join('products as p', 'p.id', '=', 'ib.product_id')->whereNull('p.deleted_at');
        } elseif (!empty($deletedIds)) {
            $ibAggQ->whereNotIn('ib.product_id', $deletedIds);
        }
        $applyWh($ibAggQ, 'ib.warehouse_id');
        $ibRow = $ibAggQ->selectRaw('
            COALESCE(SUM(ib.remaining_quantity), 0) as fq,
            COALESCE(SUM(ib.remaining_quantity * ib.unit_cost), 0) as fv,
            COALESCE(SUM((ib.remaining_quantity + 0.0) * (ib.product_id + 1)), 0) as p_chk,
            COALESCE(SUM((ib.remaining_quantity + 0.0) * (COALESCE(ib.product_variant_id, 0) * 131 + ib.warehouse_id + 1)), 0) as vw_chk
        ')->first();

        $sbProdCount = (int)($sbRow->prod_cnt ?? 0);
        $totalBookQty = (float)($sbRow->bq ?? 0.0);
        $totalFifoQty = (float)($ibRow->fq ?? 0.0);
        $fifoBatchValuation = (float)($ibRow->fv ?? 0.0);

        $pDiff = abs((float)($sbRow->p_chk ?? 0.0) - (float)($ibRow->p_chk ?? 0.0));
        $vwDiff = abs((float)($sbRow->vw_chk ?? 0.0) - (float)($ibRow->vw_chk ?? 0.0));
        $pTol = max(0.01, abs($totalBookQty) * 1e-6);
        $hasAnyDiscrepancy = abs($totalBookQty - $totalFifoQty) > 0.0001
            || $pDiff > $pTol
            || $vwDiff > $pTol
            || (int)($sbRow->neg_bq ?? 0) > 0;

        $cappedFifoValuation = $fifoBatchValuation;
        $unbatchedValuation = 0.0;
        $totalUnbatchedQty = 0.0;

        // 3. Exact per-SKU drilldown ONLY when book-vs-FIFO divergence is detected (0 queries in healthy ledgers!)
        if ($hasAnyDiscrepancy) {
            $sbDiff = DB::table($sbFrom);
            if ($useJoinForDeleted) {
                $sbDiff->join('products as p', 'p.id', '=', 'sb.product_id')->whereNull('p.deleted_at');
            } elseif (!empty($deletedIds)) {
                $sbDiff->whereNotIn('sb.product_id', $deletedIds);
            }
            $applyWh($sbDiff, 'sb.warehouse_id');
            $sbDiff->selectRaw('
                sb.warehouse_id,
                sb.product_id,
                COALESCE(sb.product_variant_id, 0) as var_key,
                sb.quantity as bq,
                0 as fq,
                0 as fv
            ');

            $ibDiff = DB::table($ibFrom)
                ->where('ib.status', 'active')
                ->where('ib.remaining_quantity', '>', 0.0001);
            if ($useJoinForDeleted) {
                $ibDiff->join('products as p', 'p.id', '=', 'ib.product_id')->whereNull('p.deleted_at');
            } elseif (!empty($deletedIds)) {
                $ibDiff->whereNotIn('ib.product_id', $deletedIds);
            }
            $applyWh($ibDiff, 'ib.warehouse_id');
            $ibDiff->selectRaw('
                ib.warehouse_id,
                ib.product_id,
                COALESCE(ib.product_variant_id, 0) as var_key,
                0 as bq,
                ib.remaining_quantity as fq,
                ib.remaining_quantity * ib.unit_cost as fv
            ');

            $diffSkus = DB::query()
                ->fromSub($sbDiff->unionAll($ibDiff), 'd')
                ->selectRaw('
                    warehouse_id,
                    product_id,
                    var_key,
                    COALESCE(SUM(bq), 0) as bq,
                    COALESCE(SUM(fq), 0) as fq,
                    COALESCE(SUM(fv), 0) as fv
                ')
                ->groupBy('warehouse_id', 'product_id', 'var_key')
                ->havingRaw('ABS(SUM(bq) - SUM(fq)) > 0.0001 OR SUM(bq) <= 0.0001')
                ->get();

            $unbatchedPids = [];
            $unbatchedVids = [];
            $unbatchedRows = [];
            foreach ($diffSkus as $ds) {
                $bq = (float)$ds->bq;
                $fq = (float)$ds->fq;
                $fv = (float)$ds->fv;

                if ($fq > 0.0001) {
                    if ($bq <= 0.0001) {
                        $cappedFifoValuation -= $fv;
                    } elseif ($fq > ($bq + 0.0001)) {
                        $capped = ($fv * $bq) / $fq;
                        $cappedFifoValuation += ($capped - $fv);
                    }
                }

                $unbatched = $bq - $fq;
                if ($unbatched > 0.0001) {
                    $totalUnbatchedQty += $unbatched;
                    $pid = (int)$ds->product_id;
                    $vid = (int)$ds->var_key;
                    $unbatchedPids[$pid] = true;
                    if ($vid > 0) {
                        $unbatchedVids[$vid] = true;
                    }
                    $unbatchedRows[] = ['pid' => $pid, 'vid' => $vid, 'qty' => $unbatched];
                }
            }

            if (!empty($unbatchedRows)) {
                $prodCosts = [];
                foreach (array_chunk(array_keys($unbatchedPids), 1000) as $chunk) {
                    foreach (DB::table('products')->whereIn('id', $chunk)->get(['id', 'cost_price', 'purchase_price']) as $pr) {
                        $c = (float)($pr->cost_price ?? 0);
                        $prodCosts[(int)$pr->id] = $c > 0 ? $c : (float)($pr->purchase_price ?? 0);
                    }
                }
                $varCosts = [];
                if ($hasVariantsTable && !empty($unbatchedVids)) {
                    $varCols = $this->cachedColumnMap('product_variants');
                    $vSel = ['id'];
                    if (isset($varCols['cost_price'])) $vSel[] = 'cost_price';
                    if (isset($varCols['purchase_price'])) $vSel[] = 'purchase_price';
                    if (count($vSel) > 1) {
                        foreach (array_chunk(array_keys($unbatchedVids), 1000) as $chunk) {
                            foreach (DB::table('product_variants')->whereIn('id', $chunk)->get($vSel) as $vr) {
                                $vc = isset($vr->cost_price) && (float)$vr->cost_price > 0
                                    ? (float)$vr->cost_price
                                    : (isset($vr->purchase_price) && (float)$vr->purchase_price > 0 ? (float)$vr->purchase_price : 0.0);
                                if ($vc > 0) {
                                    $varCosts[(int)$vr->id] = $vc;
                                }
                            }
                        }
                    }
                }
                foreach ($unbatchedRows as $ur) {
                    $unitCost = ($ur['vid'] > 0 && isset($varCosts[$ur['vid']]))
                        ? $varCosts[$ur['vid']]
                        : ($prodCosts[$ur['pid']] ?? 0.0);
                    $unbatchedValuation += ($ur['qty'] * $unitCost);
                }
            }
        }

        $effectiveValuation = $cappedFifoValuation + $unbatchedValuation;
        $masterValuation = 0.0;
        $retailValuation = 0.0;

        // 4. Optional Master/Retail valuation (skipped in compact dashboard mode -> saves ~150ms)
        if ($includeMasterAndRetail) {
            $mQuery = DB::table($sbFrom)
                ->join('products as p', 'p.id', '=', 'sb.product_id')
                ->whereNull('p.deleted_at');
            $applyWh($mQuery, 'sb.warehouse_id');

            $costExpr = 'COALESCE(NULLIF(p.cost_price, 0), NULLIF(p.purchase_price, 0), 0)';
            $retailExpr = 'COALESCE(NULLIF(p.retail_price, 0), NULLIF(p.selling_price, 0), 0)';
            if ($hasVariantsTable) {
                $mQuery->leftJoin('product_variants as pv', 'pv.id', '=', 'sb.product_variant_id');
                $varCols = $this->cachedColumnMap('product_variants');
                $vCost = isset($varCols['cost_price']) ? 'NULLIF(pv.cost_price, 0), ' : '';
                $vPurch = isset($varCols['purchase_price']) ? 'NULLIF(pv.purchase_price, 0), ' : '';
                $vSell = isset($varCols['selling_price']) ? 'NULLIF(pv.selling_price, 0), ' : '';
                $costExpr = "COALESCE({$vCost}{$vPurch}NULLIF(p.cost_price, 0), NULLIF(p.purchase_price, 0), 0)";
                $retailExpr = "COALESCE({$vSell}NULLIF(p.retail_price, 0), NULLIF(p.selling_price, 0), 0)";
            }

            $mAgg = $mQuery->selectRaw("
                COALESCE(SUM(sb.quantity * ({$costExpr})), 0) as master_valuation,
                COALESCE(SUM(sb.quantity * ({$retailExpr})), 0) as retail_valuation
            ")->first();

            $masterValuation = (float)($mAgg->master_valuation ?? 0.0);
            $retailValuation = (float)($mAgg->retail_valuation ?? 0.0);
        }

        // 5. Legacy fallback ONLY if some active products have zero stock_balances rows anywhere
        if ($warehouseId === null && empty($allowedWarehouseIds)) {
            $activeProdCount = $knownActiveProductCount ?? (int)DB::table('products')->whereNull('deleted_at')->count();
            if ($sbProdCount < $activeProdCount) {
                $legacyIds = DB::table('products as p')
                    ->whereNull('p.deleted_at')
                    ->whereNotExists(function ($q) {
                        $q->select(DB::raw(1))
                            ->from('stock_balances as sb')
                            ->whereColumn('sb.product_id', 'p.id');
                    })
                    ->pluck('p.id')
                    ->all();
                if (!empty($legacyIds)) {
                    $legacyVal = $this->computeValuation(null, $legacyIds, null);
                    $totalBookQty += (float)$legacyVal['total_book_qty'];
                    $totalUnbatchedQty += (float)$legacyVal['total_unbatched_qty'];
                    $masterValuation += (float)$legacyVal['master_valuation'];
                    $retailValuation += (float)$legacyVal['retail_valuation'];
                    $effectiveValuation += (float)$legacyVal['effective_valuation'];
                }
            }
        }

        $inTransit = $this->computeInTransitSummary($warehouseId, $allowedWarehouseIds, null, null, $includeInTransit);

        return [
            'total_book_qty' => round($totalBookQty, 4),
            'total_fifo_qty' => round($totalFifoQty, 4),
            'total_unbatched_qty' => round($totalUnbatchedQty, 4),
            'in_transit_qty' => round($inTransit['qty'], 4),
            'in_transit_valuation' => round($inTransit['val'], 2),
            'total_inventory_valuation_with_in_transit' => round($effectiveValuation + $inTransit['val'], 2),
            'master_valuation' => round($masterValuation, 2),
            'fifo_batch_valuation' => round($fifoBatchValuation, 2),
            'effective_valuation' => round($effectiveValuation, 2),
            'retail_valuation' => round($retailValuation, 2),
            'valuation_variance' => round($fifoBatchValuation - $masterValuation, 2),
        ];
    }

    private function computeInTransitSummary(
        ?int $warehouseId,
        ?array $allowedWarehouseIds,
        ?array $productIds,
        $productIdsSubQuery,
        bool $includeInTransit
    ): array {
        if (!$includeInTransit || !$this->cachedHasTable('stock_transfers') || !$this->cachedHasTable('stock_transfer_items')) {
            return ['qty' => 0.0, 'val' => 0.0];
        }
        $inTransitQ = DB::table('stock_transfer_items')
            ->join('stock_transfers', 'stock_transfer_items.stock_transfer_id', '=', 'stock_transfers.id')
            ->leftJoin('products', 'stock_transfer_items.product_id', '=', 'products.id')
            ->where('stock_transfers.status', 'Sent');
        if ($warehouseId !== null) {
            $inTransitQ->where(function ($q) use ($warehouseId) {
                $q->where('stock_transfers.from_warehouse_id', $warehouseId)
                  ->orWhere('stock_transfers.to_warehouse_id', $warehouseId);
            });
        } elseif (!empty($allowedWarehouseIds)) {
            $inTransitQ->where(function ($q) use ($allowedWarehouseIds) {
                $q->whereIn('stock_transfers.from_warehouse_id', $allowedWarehouseIds)
                  ->orWhereIn('stock_transfers.to_warehouse_id', $allowedWarehouseIds);
            });
        }
        if ($productIds !== null) {
            $inTransitQ->whereIn('stock_transfer_items.product_id', $productIds);
        } elseif ($productIdsSubQuery !== null) {
            $inTransitQ->whereIn('stock_transfer_items.product_id', clone $productIdsSubQuery);
        }
        $trfAgg = $inTransitQ->selectRaw("
            COALESCE(SUM(COALESCE(NULLIF(stock_transfer_items.base_quantity, 0), stock_transfer_items.quantity * COALESCE(NULLIF(stock_transfer_items.conversion_rate, 0), 1))), 0) as qty,
            COALESCE(SUM(CASE
                WHEN COALESCE(stock_transfer_items.subtotal, 0) > 0 THEN stock_transfer_items.subtotal
                ELSE COALESCE(NULLIF(stock_transfer_items.base_quantity, 0), stock_transfer_items.quantity * COALESCE(NULLIF(stock_transfer_items.conversion_rate, 0), 1))
                    * COALESCE(NULLIF(stock_transfer_items.base_unit_cost, 0), NULLIF(stock_transfer_items.unit_cost, 0), COALESCE(products.cost_price, 0))
            END), 0) as val
        ")->first();

        return [
            'qty' => (float)($trfAgg->qty ?? 0.0),
            'val' => (float)($trfAgg->val ?? 0.0),
        ];
    }

    /**
     * Authoritative inventory valuation anchored on active FIFO inventory_batches,
     * falling back to master cost_price only for positive unbatched legacy quantities.
     */
    public function computeValuation(
        ?int $warehouseId = null,
        ?array $productIds = null,
        ?array $allowedWarehouseIds = null,
        bool $includeInTransit = true
    ): array
    {
        $productsQuery = DB::table('products')->whereNull('deleted_at')->select([
            'id',
            'code',
            'name',
            'stock_quantity',
            'cost_price',
            'purchase_price',
            'retail_price',
            'selling_price',
            'has_variants',
            'alert_quantity',
        ]);
        if ($productIds !== null) {
            if (empty($productIds)) {
                return [
                    'total_book_qty' => 0.0,
                    'total_fifo_qty' => 0.0,
                    'total_unbatched_qty' => 0.0,
                    'in_transit_qty' => 0.0,
                    'in_transit_valuation' => 0.0,
                    'total_inventory_valuation_with_in_transit' => 0.0,
                    'master_valuation' => 0.0,
                    'fifo_batch_valuation' => 0.0,
                    'effective_valuation' => 0.0,
                    'retail_valuation' => 0.0,
                    'valuation_variance' => 0.0,
                    'by_product' => [],
                    'by_sku' => [],
                    'sku_discrepancies' => [],
                ];
            }
            $productsQuery->whereIn('id', $productIds);
        }
        $products = $productsQuery->get()->keyBy('id');

        // Select only columns that exist in the current database schema (stock_quantity / purchase_price are optional legacy columns).
        $variants = collect();
        if ($this->cachedHasTable('product_variants')) {
            $variantColumns = $this->cachedColumnMap('product_variants');
            $desiredVariantColumns = [
                'id',
                'product_id',
                'name',
                'sku',
                'cost_price',
                'selling_price',
                'stock_quantity',
                'purchase_price',
            ];
            $selectVariantColumns = array_values(array_filter(
                $desiredVariantColumns,
                static fn (string $column): bool => isset($variantColumns[$column])
            ));

            if (!empty($selectVariantColumns)) {
                $variantsQuery = DB::table('product_variants')->select($selectVariantColumns);
                if (isset($variantColumns['deleted_at'])) {
                    $variantsQuery->whereNull('deleted_at');
                }
                if ($productIds !== null) {
                    $variantsQuery->whereIn('product_id', $productIds);
                }
                $variants = $variantsQuery->get();
            }
        }
        $variantsById = $variants->keyBy('id');
        $variantsByProduct = $variants->groupBy('product_id');

        // Which products use per-warehouse stock_balances vs legacy product-level stock_quantity
        $balanceProductIdQuery = DB::table('stock_balances')->distinct();
        if ($productIds !== null) {
            $balanceProductIdQuery->whereIn('product_id', $productIds);
        }
        $productsWithAnyBalance = array_flip(
            $balanceProductIdQuery->pluck('product_id')->map(fn ($id) => (int)$id)->all()
        );

        // Book quantities keyed by "warehouse_id|product_id|variant_id" so cross-warehouse discrepancies NEVER cancel out in All-Warehouses mode
        $bookByWhSku = [];

        $balQuery = DB::table('stock_balances')
            ->select([
                'warehouse_id',
                'product_id',
                DB::raw('COALESCE(product_variant_id, 0) as variant_key'),
                DB::raw('SUM(quantity) as qty'),
            ])
            ->groupBy('warehouse_id', 'product_id', DB::raw('COALESCE(product_variant_id, 0)'));
        if ($warehouseId !== null) {
            $balQuery->where('warehouse_id', $warehouseId);
        } elseif (!empty($allowedWarehouseIds)) {
            $balQuery->whereIn('warehouse_id', $allowedWarehouseIds);
        }
        if ($productIds !== null) {
            $balQuery->whereIn('product_id', $productIds);
        }
        foreach ($balQuery->get() as $row) {
            $wid = (int)($row->warehouse_id ?? 0);
            $pid = (int)$row->product_id;
            $vid = (int)$row->variant_key;
            $bookByWhSku["{$wid}|{$pid}|{$vid}"] = (float)$row->qty;
        }

        // Legacy fallback when no stock_balances rows exist at all for a product
        if ($warehouseId === null && empty($allowedWarehouseIds)) {
            foreach ($products as $pid => $prod) {
                if (isset($productsWithAnyBalance[(int)$pid])) {
                    continue;
                }
                $prodVars = $variantsByProduct->get($pid);
                if ($prod->has_variants && $prodVars && $prodVars->isNotEmpty()) {
                    foreach ($prodVars as $v) {
                        $bookByWhSku["0|{$pid}|{$v->id}"] = (float)(isset($v->stock_quantity) ? $v->stock_quantity : 0.0);
                    }
                } else {
                    $bookByWhSku["0|{$pid}|0"] = (float)($prod->stock_quantity ?? 0.0);
                }
            }
        }

        // FIFO batch subledger sums keyed by "warehouse_id|product_id|variant_id"
        $batchQuery = DB::table('inventory_batches')
            ->where('status', 'active')
            ->where('remaining_quantity', '>', 0.0001)
            ->select([
                'warehouse_id',
                'product_id',
                DB::raw('COALESCE(product_variant_id, 0) as variant_key'),
                DB::raw('SUM(remaining_quantity) as fifo_qty'),
                DB::raw('SUM(remaining_quantity * unit_cost) as fifo_value'),
            ])
            ->groupBy('warehouse_id', 'product_id', DB::raw('COALESCE(product_variant_id, 0)'));
        if ($warehouseId !== null) {
            $batchQuery->where('warehouse_id', $warehouseId);
        } elseif (!empty($allowedWarehouseIds)) {
            $batchQuery->whereIn('warehouse_id', $allowedWarehouseIds);
        }
        if ($productIds !== null) {
            $batchQuery->whereIn('product_id', $productIds);
        }

        $fifoByWhSku = [];
        foreach ($batchQuery->get() as $b) {
            $wid = (int)($b->warehouse_id ?? 0);
            $pid = (int)$b->product_id;
            $vid = (int)$b->variant_key;
            // If legacy product has zero stock_balances rows anywhere, map batches to legacy key "0|pid|vid" so book & batch align
            $effectiveWid = isset($productsWithAnyBalance[$pid]) ? $wid : 0;
            $k = "{$effectiveWid}|{$pid}|{$vid}";
            if (!isset($fifoByWhSku[$k])) {
                $fifoByWhSku[$k] = ['fifo_qty' => 0.0, 'fifo_value' => 0.0];
            }
            $fifoByWhSku[$k]['fifo_qty'] += (float)$b->fifo_qty;
            $fifoByWhSku[$k]['fifo_value'] += (float)$b->fifo_value;
        }

        $allKeys = array_unique(array_merge(array_keys($bookByWhSku), array_keys($fifoByWhSku)));
        $totalBookQty = 0.0;
        $totalFifoQty = 0.0;
        $totalUnbatchedQty = 0.0;
        $masterValuation = 0.0;
        $fifoBatchValuation = 0.0;
        $effectiveValuation = 0.0;
        $retailValuation = 0.0;
        $byProduct = [];
        $bySku = [];
        $skuDiscrepancies = [];

        foreach ($allKeys as $key) {
            [$widStr, $pidStr, $vidStr] = explode('|', $key);
            $wid = (int)$widStr;
            $pid = (int)$pidStr;
            $vid = (int)$vidStr;
            $prod = $products->get($pid);
            if (!$prod) {
                continue;
            }
            $var = $vid > 0 ? $variantsById->get($vid) : null;
            $varCost = $var && isset($var->cost_price) ? (float)$var->cost_price : 0.0;
            $varPurchase = $var && isset($var->purchase_price) ? (float)$var->purchase_price : 0.0;
            $varSelling = $var && isset($var->selling_price) ? (float)$var->selling_price : 0.0;

            $unitMasterCost = (float)($varCost ?: ($varPurchase ?: ($prod->cost_price ?: ($prod->purchase_price ?: 0.0))));
            $unitRetailPrice = (float)($varSelling ?: ($prod->retail_price ?: ($prod->selling_price ?: 0.0)));

            $bookQty = (float)($bookByWhSku[$key] ?? 0.0);
            $fifoQty = (float)($fifoByWhSku[$key]['fifo_qty'] ?? 0.0);
            $fifoVal = (float)($fifoByWhSku[$key]['fifo_value'] ?? 0.0);

            $qtyDiff = round($bookQty - $fifoQty, 4);
            $unbatchedQty = $qtyDiff > 0.0001 ? $qtyDiff : 0.0;
            $overBatchedQty = ($fifoQty - max(0.0, $bookQty)) > 0.0001
                ? round($fifoQty - max(0.0, $bookQty), 4)
                : 0.0;
            $skuMasterVal = $bookQty * $unitMasterCost;
            // IAS 2 Inventory Asset Valuation Cap: never value more units than physically on-hand book_qty
            // (protects Balance Sheet valuation from inflated FIFO batches left by offline negative-stock overdrafts).
            if ($bookQty <= 0.0001) {
                $cappedFifoVal = 0.0;
            } elseif ($fifoQty > $bookQty + 0.0001) {
                $cappedFifoVal = $fifoVal * ($bookQty / $fifoQty);
            } else {
                $cappedFifoVal = $fifoVal;
            }
            $skuEffectiveVal = $cappedFifoVal + ($unbatchedQty * $unitMasterCost);
            $skuRetailVal = $bookQty * $unitRetailPrice;

            $totalBookQty += $bookQty;
            $totalFifoQty += $fifoQty;
            $totalUnbatchedQty += $unbatchedQty;
            $masterValuation += $skuMasterVal;
            $fifoBatchValuation += $fifoVal;
            $effectiveValuation += $skuEffectiveVal;
            $retailValuation += $skuRetailVal;

            if (!isset($byProduct[$pid])) {
                $byProduct[$pid] = [
                    'product_id' => $pid,
                    'book_qty' => 0.0,
                    'fifo_qty' => 0.0,
                    'master_valuation' => 0.0,
                    'fifo_valuation' => 0.0,
                    'effective_valuation' => 0.0,
                    'retail_valuation' => 0.0,
                ];
            }
            $byProduct[$pid]['book_qty'] += $bookQty;
            $byProduct[$pid]['fifo_qty'] += $fifoQty;
            $byProduct[$pid]['master_valuation'] += $skuMasterVal;
            $byProduct[$pid]['fifo_valuation'] += $fifoVal;
            $byProduct[$pid]['effective_valuation'] += $skuEffectiveVal;
            $byProduct[$pid]['retail_valuation'] += $skuRetailVal;

            $skuKey = "{$pid}|{$vid}";
            if (!isset($bySku[$skuKey])) {
                $bySku[$skuKey] = [
                    'product_id' => $pid,
                    'product_variant_id' => $vid > 0 ? $vid : null,
                    'book_qty' => 0.0,
                    'fifo_qty' => 0.0,
                    'master_valuation' => 0.0,
                    'fifo_valuation' => 0.0,
                    'effective_valuation' => 0.0,
                    'retail_valuation' => 0.0,
                ];
            }
            $bySku[$skuKey]['book_qty'] = round($bySku[$skuKey]['book_qty'] + $bookQty, 4);
            $bySku[$skuKey]['fifo_qty'] = round($bySku[$skuKey]['fifo_qty'] + $fifoQty, 4);
            $bySku[$skuKey]['master_valuation'] = round($bySku[$skuKey]['master_valuation'] + $skuMasterVal, 2);
            $bySku[$skuKey]['fifo_valuation'] = round($bySku[$skuKey]['fifo_valuation'] + $fifoVal, 2);
            $bySku[$skuKey]['effective_valuation'] = round($bySku[$skuKey]['effective_valuation'] + $skuEffectiveVal, 2);
            $bySku[$skuKey]['retail_valuation'] = round($bySku[$skuKey]['retail_valuation'] + $skuRetailVal, 2);

            if (abs($qtyDiff) > 0.0001 || abs($cappedFifoVal - $skuMasterVal) > 0.01) {
                $skuDiscrepancies[] = [
                    'warehouse_id' => $wid > 0 ? $wid : null,
                    'product_id' => $pid,
                    'product_variant_id' => $vid > 0 ? $vid : null,
                    'product_code' => (string)($var?->sku ?: ($prod->code ?? '')),
                    'product_name' => (string)$prod->name,
                    'variant_name' => $var ? (string)$var->name : null,
                    'book_qty' => round($bookQty, 4),
                    'fifo_qty' => round($fifoQty, 4),
                    'qty_variance' => $qtyDiff,
                    'over_batched_qty' => $overBatchedQty,
                    'master_unit_cost' => round($unitMasterCost, 4),
                    'master_valuation' => round($skuMasterVal, 2),
                    'fifo_valuation' => round($fifoVal, 2),
                    'effective_valuation' => round($skuEffectiveVal, 2),
                    'valuation_variance' => round($cappedFifoVal - $skuMasterVal, 2),
                    'status' => abs($qtyDiff) > 0.0001
                        ? ($qtyDiff > 0 ? 'unbatched_stock' : 'excess_fifo_batch')
                        : 'cost_layer_variance',
                ];
            }
        }

        // In-transit stock ('Sent' transfers depleted from source warehouse, not yet received at destination)
        $inTransitQty = 0.0;
        $inTransitValuation = 0.0;
        if ($includeInTransit && $this->cachedHasTable('stock_transfers') && $this->cachedHasTable('stock_transfer_items')) {
            $inTransitQ = DB::table('stock_transfer_items')
                ->join('stock_transfers', 'stock_transfer_items.stock_transfer_id', '=', 'stock_transfers.id')
                ->leftJoin('products', 'stock_transfer_items.product_id', '=', 'products.id')
                ->where('stock_transfers.status', 'Sent');
            if ($warehouseId !== null) {
                $inTransitQ->where(function ($q) use ($warehouseId) {
                    $q->where('stock_transfers.from_warehouse_id', $warehouseId)
                      ->orWhere('stock_transfers.to_warehouse_id', $warehouseId);
                });
            } elseif (!empty($allowedWarehouseIds)) {
                $inTransitQ->where(function ($q) use ($allowedWarehouseIds) {
                    $q->whereIn('stock_transfers.from_warehouse_id', $allowedWarehouseIds)
                      ->orWhereIn('stock_transfers.to_warehouse_id', $allowedWarehouseIds);
                });
            }
            if ($productIds !== null) {
                $inTransitQ->whereIn('stock_transfer_items.product_id', $productIds);
            }
            $trfAgg = $inTransitQ->selectRaw("
                COALESCE(SUM(COALESCE(NULLIF(stock_transfer_items.base_quantity, 0), stock_transfer_items.quantity * COALESCE(NULLIF(stock_transfer_items.conversion_rate, 0), 1))), 0) as qty,
                COALESCE(SUM(CASE
                    WHEN COALESCE(stock_transfer_items.subtotal, 0) > 0 THEN stock_transfer_items.subtotal
                    ELSE COALESCE(NULLIF(stock_transfer_items.base_quantity, 0), stock_transfer_items.quantity * COALESCE(NULLIF(stock_transfer_items.conversion_rate, 0), 1))
                        * COALESCE(NULLIF(stock_transfer_items.base_unit_cost, 0), NULLIF(stock_transfer_items.unit_cost, 0), COALESCE(products.cost_price, 0))
                END), 0) as val
            ")->first();
            $inTransitQty = (float)($trfAgg->qty ?? 0.0);
            $inTransitValuation = (float)($trfAgg->val ?? 0.0);
        }

        return [
            'total_book_qty' => round($totalBookQty, 4),
            'total_fifo_qty' => round($totalFifoQty, 4),
            'total_unbatched_qty' => round($totalUnbatchedQty, 4),
            'in_transit_qty' => round($inTransitQty, 4),
            'in_transit_valuation' => round($inTransitValuation, 2),
            'total_inventory_valuation_with_in_transit' => round($effectiveValuation + $inTransitValuation, 2),
            'master_valuation' => round($masterValuation, 2),
            'fifo_batch_valuation' => round($fifoBatchValuation, 2),
            'effective_valuation' => round($effectiveValuation, 2),
            'retail_valuation' => round($retailValuation, 2),
            'valuation_variance' => round($fifoBatchValuation - $masterValuation, 2),
            'by_product' => $byProduct,
            'by_sku' => $bySku,
            'sku_discrepancies' => $skuDiscrepancies,
        ];
    }

    /**
     * Full Senior Accounting Audit payload comparing StockBalances, Products,
     * FIFO InventoryBatches, AdjustmentItemCostLayers, and P&L vs Non-P&L Adjustments.
     */
    public function audit(?int $warehouseId = null, ?array $allowedWarehouseIds = null, int $perPage = 50): array
    {
        // Pure SQL valuation summary (O(1) PHP memory even at 10,000+ SKUs / 100,000+ stock balances)
        $valuation = $this->computeValuationSummary($warehouseId, $allowedWarehouseIds);
        $safePerPage = max(1, min($perPage, 200));

        // 0. SQL-pushed SKU/Warehouse Book vs FIFO Discrepancy Audit (exact COUNT + bounded LIMIT 100)
        $hasVariantsTable = $this->cachedHasTable('product_variants');
        $productCols = $this->cachedColumnMap('products');
        $variantCols = $hasVariantsTable ? $this->cachedColumnMap('product_variants') : [];

        $sbGrouped = DB::table('stock_balances')
            ->select([
                'warehouse_id',
                'product_id',
                DB::raw('COALESCE(product_variant_id, 0) as variant_key'),
                DB::raw('SUM(quantity) as book_qty'),
            ])
            ->groupBy('warehouse_id', 'product_id', DB::raw('COALESCE(product_variant_id, 0)'));
        if ($warehouseId !== null) {
            $sbGrouped->where('warehouse_id', $warehouseId);
        } elseif (!empty($allowedWarehouseIds)) {
            $sbGrouped->whereIn('warehouse_id', $allowedWarehouseIds);
        }

        $fifoSkuSub = DB::table('inventory_batches')
            ->where('status', 'active')
            ->where('remaining_quantity', '>', 0.0001)
            ->select([
                'warehouse_id',
                'product_id',
                DB::raw('COALESCE(product_variant_id, 0) as variant_key'),
                DB::raw('SUM(remaining_quantity) as fifo_qty'),
                DB::raw('SUM(remaining_quantity * unit_cost) as fifo_value'),
            ])
            ->groupBy('warehouse_id', 'product_id', DB::raw('COALESCE(product_variant_id, 0)'));
        if ($warehouseId !== null) {
            $fifoSkuSub->where('warehouse_id', $warehouseId);
        } elseif (!empty($allowedWarehouseIds)) {
            $fifoSkuSub->whereIn('warehouse_id', $allowedWarehouseIds);
        }

        $prodCostExpr = isset($productCols['purchase_price'])
            ? 'COALESCE(NULLIF(p.cost_price, 0), NULLIF(p.purchase_price, 0), 0)'
            : 'COALESCE(p.cost_price, 0)';
        $unitCostExpr = $hasVariantsTable
            ? (isset($variantCols['purchase_price'])
                ? "COALESCE(NULLIF(pv.cost_price, 0), NULLIF(pv.purchase_price, 0), {$prodCostExpr})"
                : "COALESCE(NULLIF(pv.cost_price, 0), {$prodCostExpr})")
            : $prodCostExpr;
        $cappedFifoExpr = "CASE WHEN sb.book_qty <= 0.0001 THEN 0 WHEN COALESCE(ib.fifo_qty, 0) > sb.book_qty + 0.0001 THEN COALESCE(ib.fifo_value, 0) * (sb.book_qty / ib.fifo_qty) ELSE COALESCE(ib.fifo_value, 0) END";

        $discBase = DB::table(DB::raw("({$sbGrouped->toSql()}) as sb"))
            ->mergeBindings($sbGrouped)
            ->join('products as p', 'p.id', '=', 'sb.product_id')
            ->whereNull('p.deleted_at')
            ->leftJoinSub($fifoSkuSub, 'ib', function ($join) {
                $join->on('ib.warehouse_id', '=', 'sb.warehouse_id')
                    ->on('ib.product_id', '=', 'sb.product_id')
                    ->on('ib.variant_key', '=', 'sb.variant_key');
            });
        if ($hasVariantsTable) {
            $discBase->leftJoin('product_variants as pv', 'pv.id', '=', 'sb.variant_key');
        }

        $qtyDiscrepancyCount = (int)(clone $discBase)
            ->whereRaw('ABS(sb.book_qty - COALESCE(ib.fifo_qty, 0)) > 0.0001')
            ->count();

        $discSelect = [
            'sb.warehouse_id',
            'sb.product_id',
            'sb.variant_key',
            'p.code as product_code',
            'p.name as product_name',
            'sb.book_qty',
            DB::raw('COALESCE(ib.fifo_qty, 0) as fifo_qty'),
            DB::raw('COALESCE(ib.fifo_value, 0) as fifo_value'),
            DB::raw("{$unitCostExpr} as unit_master_cost"),
        ];
        if ($hasVariantsTable) {
            $discSelect[] = 'pv.sku as variant_sku';
            $discSelect[] = 'pv.name as variant_name';
        }

        $skuDiscrepancies = [];
        $discRows = (clone $discBase)
            ->select($discSelect)
            ->whereRaw("(ABS(sb.book_qty - COALESCE(ib.fifo_qty, 0)) > 0.0001 OR ABS(({$cappedFifoExpr}) - (sb.book_qty * ({$unitCostExpr}))) > 0.01)")
            ->orderByDesc(DB::raw('ABS(sb.book_qty - COALESCE(ib.fifo_qty, 0))'))
            ->limit(100)
            ->get();

        foreach ($discRows as $dr) {
            $wid = (int)($dr->warehouse_id ?? 0);
            $pid = (int)$dr->product_id;
            $vid = (int)$dr->variant_key;
            $bookQty = (float)$dr->book_qty;
            $fifoQty = (float)$dr->fifo_qty;
            $fifoVal = (float)$dr->fifo_value;
            $unitMasterCost = (float)$dr->unit_master_cost;
            $qtyDiff = round($bookQty - $fifoQty, 4);
            $unbatchedQty = $qtyDiff > 0.0001 ? $qtyDiff : 0.0;
            $overBatchedQty = ($fifoQty - max(0.0, $bookQty)) > 0.0001
                ? round($fifoQty - max(0.0, $bookQty), 4)
                : 0.0;
            $skuMasterVal = $bookQty * $unitMasterCost;
            if ($bookQty <= 0.0001) {
                $cappedFifoVal = 0.0;
            } elseif ($fifoQty > $bookQty + 0.0001) {
                $cappedFifoVal = $fifoVal * ($bookQty / $fifoQty);
            } else {
                $cappedFifoVal = $fifoVal;
            }
            $skuEffectiveVal = $cappedFifoVal + ($unbatchedQty * $unitMasterCost);

            $skuDiscrepancies[] = [
                'warehouse_id' => $wid > 0 ? $wid : null,
                'product_id' => $pid,
                'product_variant_id' => $vid > 0 ? $vid : null,
                'product_code' => (string)(($hasVariantsTable && !empty($dr->variant_sku)) ? $dr->variant_sku : ($dr->product_code ?? '')),
                'product_name' => (string)$dr->product_name,
                'variant_name' => ($hasVariantsTable && !empty($dr->variant_name)) ? (string)$dr->variant_name : null,
                'book_qty' => round($bookQty, 4),
                'fifo_qty' => round($fifoQty, 4),
                'qty_variance' => $qtyDiff,
                'over_batched_qty' => $overBatchedQty,
                'master_unit_cost' => round($unitMasterCost, 4),
                'master_valuation' => round($skuMasterVal, 2),
                'fifo_valuation' => round($fifoVal, 2),
                'effective_valuation' => round($skuEffectiveVal, 2),
                'valuation_variance' => round($cappedFifoVal - $skuMasterVal, 2),
                'status' => abs($qtyDiff) > 0.0001
                    ? ($qtyDiff > 0 ? 'unbatched_stock' : 'excess_fifo_batch')
                    : 'cost_layer_variance',
            ];
        }

        // Orphan active FIFO batches that have no matching stock_balances row at all
        $orphanFifoBase = DB::table(DB::raw("({$fifoSkuSub->toSql()}) as ib"))
            ->mergeBindings($fifoSkuSub)
            ->join('products as p', 'p.id', '=', 'ib.product_id')
            ->whereNull('p.deleted_at')
            ->leftJoinSub(clone $sbGrouped, 'sb', function ($join) {
                $join->on('sb.warehouse_id', '=', 'ib.warehouse_id')
                    ->on('sb.product_id', '=', 'ib.product_id')
                    ->on('sb.variant_key', '=', 'ib.variant_key');
            })
            ->whereNull('sb.product_id');
        if ($hasVariantsTable) {
            $orphanFifoBase->leftJoin('product_variants as pv', 'pv.id', '=', 'ib.variant_key');
        }
        $orphanFifoCount = (int)(clone $orphanFifoBase)->count();
        $qtyDiscrepancyCount += $orphanFifoCount;

        if ($orphanFifoCount > 0 && count($skuDiscrepancies) < 100) {
            $orphanSelect = [
                'ib.warehouse_id',
                'ib.product_id',
                'ib.variant_key',
                'p.code as product_code',
                'p.name as product_name',
                'ib.fifo_qty',
                'ib.fifo_value',
                DB::raw("{$unitCostExpr} as unit_master_cost"),
            ];
            if ($hasVariantsTable) {
                $orphanSelect[] = 'pv.sku as variant_sku';
                $orphanSelect[] = 'pv.name as variant_name';
            }
            $orphanRows = (clone $orphanFifoBase)
                ->select($orphanSelect)
                ->limit(100 - count($skuDiscrepancies))
                ->get();
            foreach ($orphanRows as $or) {
                $wid = (int)($or->warehouse_id ?? 0);
                $pid = (int)$or->product_id;
                $vid = (int)$or->variant_key;
                $fifoQty = (float)$or->fifo_qty;
                $fifoVal = (float)$or->fifo_value;
                $skuDiscrepancies[] = [
                    'warehouse_id' => $wid > 0 ? $wid : null,
                    'product_id' => $pid,
                    'product_variant_id' => $vid > 0 ? $vid : null,
                    'product_code' => (string)(($hasVariantsTable && !empty($or->variant_sku)) ? $or->variant_sku : ($or->product_code ?? '')),
                    'product_name' => (string)$or->product_name,
                    'variant_name' => ($hasVariantsTable && !empty($or->variant_name)) ? (string)$or->variant_name : null,
                    'book_qty' => 0.0,
                    'fifo_qty' => round($fifoQty, 4),
                    'qty_variance' => round(-$fifoQty, 4),
                    'over_batched_qty' => round($fifoQty, 4),
                    'master_unit_cost' => round((float)$or->unit_master_cost, 4),
                    'master_valuation' => 0.0,
                    'fifo_valuation' => round($fifoVal, 2),
                    'effective_valuation' => 0.0,
                    'valuation_variance' => 0.0,
                    'status' => 'excess_fifo_batch',
                ];
            }
        }

        // Legacy unmigrated products with positive stock_quantity and zero stock_balances rows (unrestricted mode)
        if ($warehouseId === null && empty($allowedWarehouseIds)) {
            $legacyBase = DB::table('products as p')
                ->whereNull('p.deleted_at')
                ->where('p.stock_quantity', '>', 0.0001)
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))
                        ->from('stock_balances as sb2')
                        ->whereColumn('sb2.product_id', 'p.id');
                });
            $legacyCount = (int)(clone $legacyBase)->count();
            $qtyDiscrepancyCount += $legacyCount;
            if ($legacyCount > 0 && count($skuDiscrepancies) < 100) {
                $legacyRows = (clone $legacyBase)
                    ->select([
                        'p.id as product_id',
                        'p.code as product_code',
                        'p.name as product_name',
                        'p.stock_quantity as book_qty',
                        DB::raw("{$prodCostExpr} as unit_master_cost"),
                    ])
                    ->limit(100 - count($skuDiscrepancies))
                    ->get();
                foreach ($legacyRows as $lr) {
                    $bookQty = (float)$lr->book_qty;
                    $unitCost = (float)$lr->unit_master_cost;
                    $masterVal = $bookQty * $unitCost;
                    $skuDiscrepancies[] = [
                        'warehouse_id' => null,
                        'product_id' => (int)$lr->product_id,
                        'product_variant_id' => null,
                        'product_code' => (string)($lr->product_code ?? ''),
                        'product_name' => (string)$lr->product_name,
                        'variant_name' => null,
                        'book_qty' => round($bookQty, 4),
                        'fifo_qty' => 0.0,
                        'qty_variance' => round($bookQty, 4),
                        'over_batched_qty' => 0.0,
                        'master_unit_cost' => round($unitCost, 4),
                        'master_valuation' => round($masterVal, 2),
                        'fifo_valuation' => 0.0,
                        'effective_valuation' => round($masterVal, 2),
                        'valuation_variance' => round(-$masterVal, 2),
                        'status' => 'unbatched_stock',
                    ];
                }
            }
        }

        // 1. Master Stock vs Sum of StockBalances drift check pushed to SQL (global stock check when unrestricted by warehouse)
        $masterVsBalanceDrift = [];
        $sbTotalsSub = DB::table('stock_balances')
            ->select('product_id', DB::raw('SUM(quantity) as bal_qty'))
            ->groupBy('product_id');
        if ($warehouseId === null && empty($allowedWarehouseIds)) {
            $driftRows = DB::table('products as p')
                ->joinSub($sbTotalsSub, 'sb', 'sb.product_id', '=', 'p.id')
                ->whereNull('p.deleted_at')
                ->select([
                    'p.id as product_id',
                    'p.code as product_code',
                    'p.name as product_name',
                    'p.stock_quantity as master_stock_qty',
                    'sb.bal_qty as warehouse_balances_sum',
                ])
                ->whereRaw('ABS(p.stock_quantity - sb.bal_qty) > 0.0001')
                ->orderByDesc(DB::raw('ABS(p.stock_quantity - sb.bal_qty)'))
                ->limit($safePerPage)
                ->get();
            foreach ($driftRows as $dr) {
                $masterQty = (float)$dr->master_stock_qty;
                $balQty = (float)$dr->warehouse_balances_sum;
                $masterVsBalanceDrift[] = [
                    'product_id' => (int)$dr->product_id,
                    'product_code' => (string)$dr->product_code,
                    'product_name' => (string)$dr->product_name,
                    'master_stock_qty' => round($masterQty, 4),
                    'warehouse_balances_sum' => round($balQty, 4),
                    'drift' => round($masterQty - $balQty, 4),
                ];
            }
        }

        // 2. Adjustment Subtraction Cost Layer Verification (SQL-aggregated counts + bounded LIMIT 50 alerts)
        $subItemTypeSql = "LOWER(COALESCE(NULLIF(TRIM(sai.type), ''), NULLIF(TRIM(sa.type), ''), 'addition'))";
        $expectedBaseQtySql = "CASE WHEN COALESCE(sai.base_quantity, 0) > 0.0001 THEN sai.base_quantity ELSE sai.quantity * COALESCE(NULLIF(sai.conversion_rate, 0), 1) END";
        $subItemsQuery = DB::table('stock_adjustment_items as sai')
            ->join('stock_adjustments as sa', 'sa.id', '=', 'sai.stock_adjustment_id')
            ->leftJoin(
                DB::raw('(SELECT stock_adjustment_item_id, COUNT(*) as layer_count, COALESCE(SUM(total_cost), 0) as layer_total_cost, COALESCE(SUM(base_quantity), 0) as layer_qty FROM adjustment_item_cost_layers GROUP BY stock_adjustment_item_id) as acl'),
                'acl.stock_adjustment_item_id',
                '=',
                'sai.id'
            )
            ->whereRaw("{$subItemTypeSql} = 'subtraction'");

        if ($warehouseId !== null) {
            $subItemsQuery->where('sa.warehouse_id', $warehouseId);
        } elseif (!empty($allowedWarehouseIds)) {
            $subItemsQuery->whereIn('sa.warehouse_id', $allowedWarehouseIds);
        }

        $layerStats = (clone $subItemsQuery)->selectRaw("
            COALESCE(SUM(CASE WHEN COALESCE(acl.layer_count, 0) = 0 THEN 1 ELSE 0 END), 0) as missing_cnt,
            COALESCE(SUM(CASE WHEN COALESCE(acl.layer_count, 0) > 0 AND (ABS(({$expectedBaseQtySql}) - COALESCE(acl.layer_qty, 0)) > 0.0001 OR ABS(COALESCE(sai.subtotal, 0) - COALESCE(acl.layer_total_cost, 0)) > 0.05) THEN 1 ELSE 0 END), 0) as mismatch_cnt,
            COALESCE(SUM(CASE WHEN COALESCE(acl.layer_count, 0) > 0 AND ABS(({$expectedBaseQtySql}) - COALESCE(acl.layer_qty, 0)) <= 0.0001 AND ABS(COALESCE(sai.subtotal, 0) - COALESCE(acl.layer_total_cost, 0)) <= 0.05 THEN 1 ELSE 0 END), 0) as verified_cnt
        ")->first();

        $missingLayerCount = (int)($layerStats->missing_cnt ?? 0);
        $layerCostMismatchCount = (int)($layerStats->mismatch_cnt ?? 0);
        $verifiedLayerCount = (int)($layerStats->verified_cnt ?? 0);
        $layerAlerts = [];

        if ($missingLayerCount > 0 || $layerCostMismatchCount > 0) {
            $alertRows = (clone $subItemsQuery)
                ->select([
                    'sa.reference_no',
                    'sa.date',
                    'sai.product_code',
                    'sai.product_name',
                    'sai.base_quantity',
                    'sai.quantity',
                    'sai.conversion_rate',
                    'sai.subtotal',
                    DB::raw('COALESCE(acl.layer_count, 0) as layer_count'),
                    DB::raw('COALESCE(acl.layer_total_cost, 0) as layer_total_cost'),
                    DB::raw('COALESCE(acl.layer_qty, 0) as layer_qty'),
                ])
                ->whereRaw("(COALESCE(acl.layer_count, 0) = 0 OR ABS(({$expectedBaseQtySql}) - COALESCE(acl.layer_qty, 0)) > 0.0001 OR ABS(COALESCE(sai.subtotal, 0) - COALESCE(acl.layer_total_cost, 0)) > 0.05)")
                ->orderByDesc('sa.id')
                ->limit(50)
                ->get();

            foreach ($alertRows as $row) {
                if ((int)$row->layer_count === 0) {
                    $layerAlerts[] = [
                        'reference_no' => (string)$row->reference_no,
                        'date' => (string)$row->date,
                        'product_code' => (string)$row->product_code,
                        'product_name' => (string)$row->product_name,
                        'issue' => 'missing_cost_layer_legacy',
                        'item_subtotal' => round((float)$row->subtotal, 2),
                        'layer_total' => 0.0,
                    ];
                } else {
                    $conv = (float)($row->conversion_rate ?? 1.0);
                    $expectedBaseQty = (float)$row->base_quantity > 0.0001
                        ? (float)$row->base_quantity
                        : ((float)$row->quantity * ($conv > 0 ? $conv : 1.0));
                    $qtyDiff = abs($expectedBaseQty - (float)$row->layer_qty);
                    if ($qtyDiff > 0.0001) {
                        $layerAlerts[] = [
                            'reference_no' => (string)$row->reference_no,
                            'date' => (string)$row->date,
                            'product_code' => (string)$row->product_code,
                            'product_name' => (string)$row->product_name,
                            'issue' => 'cost_layer_qty_mismatch',
                            'expected_base_qty' => round($expectedBaseQty, 4),
                            'layer_qty' => round((float)$row->layer_qty, 4),
                            'item_subtotal' => round((float)$row->subtotal, 2),
                            'layer_total' => round((float)$row->layer_total_cost, 2),
                        ];
                    } else {
                        $layerAlerts[] = [
                            'reference_no' => (string)$row->reference_no,
                            'date' => (string)$row->date,
                            'product_code' => (string)$row->product_code,
                            'product_name' => (string)$row->product_name,
                            'issue' => 'cost_layer_total_mismatch',
                            'item_subtotal' => round((float)$row->subtotal, 2),
                            'layer_total' => round((float)$row->layer_total_cost, 2),
                        ];
                    }
                }
            }
        }

        // 3. Batch Integrity Anomalies (negative or remaining > initial)
        $batchAnomQuery = DB::table('inventory_batches')
            ->where(function ($q) {
                $q->where('remaining_quantity', '<', -0.0001)
                  ->orWhereColumn('remaining_quantity', '>', DB::raw('initial_quantity + 0.0001'));
            });
        if ($warehouseId !== null) {
            $batchAnomQuery->where('warehouse_id', $warehouseId);
        } elseif (!empty($allowedWarehouseIds)) {
            $batchAnomQuery->whereIn('warehouse_id', $allowedWarehouseIds);
        }
        $batchAnomaliesCount = $batchAnomQuery->count();

        // 4. Adjustment Accounting P&L vs Non-P&L Breakdown
        $effTypeSql = "LOWER(COALESCE(NULLIF(TRIM(sai.type), ''), NULLIF(TRIM(sa.type), ''), 'addition'))";
        $itemValSql = "ABS(COALESCE(NULLIF(sai.subtotal, 0), sai.quantity * COALESCE(sai.unit_cost, 0), 0))";
        $nonPnlLower = AdjustmentReasonCatalog::nonPnlReasonCodesLower();
        $placeholders = implode(', ', array_fill(0, count($nonPnlLower), '?'));
        $isOperatingSql = "(sa.affects_pnl = 1 OR (sa.affects_pnl IS NULL AND LOWER(TRIM(COALESCE(sa.reason_code, ''))) NOT IN ({$placeholders})))";

        $adjBreakdownQuery = DB::table('stock_adjustment_items as sai')
            ->join('stock_adjustments as sa', 'sa.id', '=', 'sai.stock_adjustment_id');
        if ($warehouseId !== null) {
            $adjBreakdownQuery->where('sa.warehouse_id', $warehouseId);
        } elseif (!empty($allowedWarehouseIds)) {
            $adjBreakdownQuery->whereIn('sa.warehouse_id', $allowedWarehouseIds);
        }

        $adjRow = $adjBreakdownQuery->selectRaw("
            COALESCE(SUM(CASE WHEN {$effTypeSql} = 'subtraction' AND {$isOperatingSql} THEN {$itemValSql} ELSE 0 END), 0) as operating_loss,
            COALESCE(SUM(CASE WHEN {$effTypeSql} = 'addition' AND {$isOperatingSql} THEN {$itemValSql} ELSE 0 END), 0) as operating_gain,
            COALESCE(SUM(CASE WHEN {$effTypeSql} = 'addition' AND NOT {$isOperatingSql} THEN {$itemValSql} ELSE 0 END), 0) as non_pnl_additions,
            COALESCE(SUM(CASE WHEN {$effTypeSql} = 'subtraction' AND NOT {$isOperatingSql} THEN {$itemValSql} ELSE 0 END), 0) as non_pnl_subtractions
        ", array_merge($nonPnlLower, $nonPnlLower, $nonPnlLower, $nonPnlLower))->first();

        $operatingLoss = round((float)($adjRow->operating_loss ?? 0.0), 2);
        $operatingGain = round((float)($adjRow->operating_gain ?? 0.0), 2);
        $nonPnlAdditions = round((float)($adjRow->non_pnl_additions ?? 0.0), 2);
        $nonPnlSubtractions = round((float)($adjRow->non_pnl_subtractions ?? 0.0), 2);

        $isBalanced = ($qtyDiscrepancyCount === 0)
            && empty($masterVsBalanceDrift)
            && ($layerCostMismatchCount === 0)
            && ($batchAnomaliesCount === 0);

        return [
            'status_health' => $isBalanced ? 'reconciled' : 'discrepancies_found',
            'is_balanced' => $isBalanced,
            'warehouse_id' => $warehouseId,
            'valuation_summary' => [
                'total_book_qty' => $valuation['total_book_qty'],
                'total_fifo_qty' => $valuation['total_fifo_qty'],
                'total_unbatched_qty' => $valuation['total_unbatched_qty'],
                'in_transit_qty' => $valuation['in_transit_qty'] ?? 0.0,
                'in_transit_valuation' => $valuation['in_transit_valuation'] ?? 0.0,
                'total_inventory_valuation_with_in_transit' => $valuation['total_inventory_valuation_with_in_transit'] ?? $valuation['effective_valuation'],
                'master_valuation' => $valuation['master_valuation'],
                'fifo_batch_valuation' => $valuation['fifo_batch_valuation'],
                'effective_valuation' => $valuation['effective_valuation'],
                'retail_valuation' => $valuation['retail_valuation'],
                'valuation_variance' => $valuation['valuation_variance'],
            ],
            'adjustment_accounting_summary' => [
                'operating_pnl_loss' => $operatingLoss,
                'operating_pnl_gain' => $operatingGain,
                'net_pnl_impact' => round($operatingGain - $operatingLoss, 2),
                'non_pnl_additions' => $nonPnlAdditions,
                'non_pnl_subtractions' => $nonPnlSubtractions,
                'net_non_pnl_capital' => round($nonPnlAdditions - $nonPnlSubtractions, 2),
            ],
            'audit_checks' => [
                'sku_qty_discrepancy_count' => $qtyDiscrepancyCount,
                'master_vs_balance_drift_count' => count($masterVsBalanceDrift),
                'verified_subtraction_layers_count' => $verifiedLayerCount,
                'missing_legacy_layers_count' => $missingLayerCount,
                'cost_layer_mismatch_count' => $layerCostMismatchCount,
                'batch_anomalies_count' => $batchAnomaliesCount,
            ],
            'sku_discrepancies' => array_slice($skuDiscrepancies, 0, 100),
            'master_vs_balance_drift' => array_slice($masterVsBalanceDrift, 0, 50),
            'layer_alerts' => array_slice($layerAlerts, 0, 50),
        ];
    }
}
