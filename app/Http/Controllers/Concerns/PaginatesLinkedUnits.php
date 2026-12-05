<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Shared parameterized index/pagination helper for linked unit controllers
 * (SaleUnitController and PurchaseUnitController).
 */
trait PaginatesLinkedUnits
{
    use PaginatesMasterList;

    /**
     * Build the full aggregated listing query with product, link, and transaction counts.
     */
    protected function buildLinkedUnitListingQuery(array $config)
    {
        $table = $config['table'];
        $alias = $config['alias'];
        $productFk = $config['productFk'];
        $linkType = $config['linkType'];
        $itemsTable = $config['itemsTable'];
        $itemsCountField = $config['itemsCountField'];

        $productCountsSub = DB::table('products')
            ->selectRaw("{$productFk}, COUNT(*) as products_count")
            ->whereNull('deleted_at')
            ->whereNotNull($productFk)
            ->groupBy($productFk);

        $linkCountsSub = DB::table('product_unit_links as pul')
            ->join('products as p', 'pul.product_id', '=', 'p.id')
            ->selectRaw('pul.unit_id, COUNT(DISTINCT pul.product_id) as links_count')
            ->where('pul.unit_type', $linkType)
            ->where('pul.is_active', true)
            ->whereNull('p.deleted_at')
            ->groupBy('pul.unit_id');

        $parentTable = $itemsTable === 'sale_items' ? 'sales' : 'purchases';
        $parentFk = $itemsTable === 'sale_items' ? 'sale_id' : 'purchase_id';
        $itemCountsSub = DB::table("{$itemsTable} as li")
            ->join("{$parentTable} as doc", "li.{$parentFk}", '=', 'doc.id')
            ->selectRaw("li.unit_id, COUNT(*) as {$itemsCountField}")
            ->whereNotNull('li.unit_id')
            ->whereNotIn('doc.status', ['Cancelled', 'Void', 'Voided'])
            ->groupBy('li.unit_id');

        return DB::table("{$table} as {$alias}")
            ->leftJoin('product_units as bu', "{$alias}.base_unit_id", '=', 'bu.id')
            ->leftJoinSub($productCountsSub, 'p_counts', function ($join) use ($alias, $productFk) {
                $join->on("{$alias}.id", '=', "p_counts.{$productFk}");
            })
            ->leftJoinSub($linkCountsSub, 'pul_counts', function ($join) use ($alias) {
                $join->on("{$alias}.id", '=', 'pul_counts.unit_id');
            })
            ->leftJoinSub($itemCountsSub, 'item_counts', function ($join) use ($alias) {
                $join->on("{$alias}.id", '=', 'item_counts.unit_id');
            })
            ->select([
                "{$alias}.id",
                "{$alias}.name",
                "{$alias}.base_unit_id",
                "{$alias}.base_unit_name",
                'bu.name as base_unit_rel_name',
                "{$alias}.description",
                "{$alias}.status",
                "{$alias}.created_at",
                "{$alias}.updated_at",
                DB::raw('CASE WHEN COALESCE(p_counts.products_count, 0) >= COALESCE(pul_counts.links_count, 0) THEN COALESCE(p_counts.products_count, 0) ELSE COALESCE(pul_counts.links_count, 0) END as products_count'),
                DB::raw("COALESCE(item_counts.{$itemsCountField}, 0) as {$itemsCountField}"),
            ]);
    }

    /**
     * Format linked unit rows consistently for JSON API consumers.
     */
    protected function formatLinkedUnitRows($rows, array $config): array
    {
        $itemsCountField = $config['itemsCountField'];
        $legacyItemsCountField = $config['legacyItemsCountField'];

        return collect($rows)->map(static function ($row) use ($itemsCountField, $legacyItemsCountField) {
            $baseUnitId = $row->base_unit_id !== null ? (int) $row->base_unit_id : null;
            $baseUnitName = $row->base_unit_name ?? $row->base_unit_rel_name;
            $itemsCount = (int) ($row->{$itemsCountField} ?? 0);

            return [
                'id' => (int) $row->id,
                'name' => $row->name,
                'base_unit_id' => $baseUnitId,
                'base_unit_name' => $baseUnitName,
                'base_unit' => $baseUnitId !== null ? [
                    'id' => $baseUnitId,
                    'name' => $row->base_unit_rel_name ?? $baseUnitName,
                ] : null,
                'description' => $row->description,
                'status' => $row->status,
                'products_count' => (int) ($row->products_count ?? 0),
                $itemsCountField => $itemsCount,
                $legacyItemsCountField => $itemsCount,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ];
        })->all();
    }

    /**
     * Execute paginated (cursor-based), compact, or legacy full-list index query for a linked unit.
     */
    protected function executeLinkedUnitIndex(Request $request, array $config): JsonResponse
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';
        $table = $config['table'];
        $alias = $config['alias'];
        $productFk = $config['productFk'];
        $linkType = $config['linkType'];
        $itemsTable = $config['itemsTable'];
        $itemsCountField = $config['itemsCountField'];
        $usageSortKey = $config['usageSortKey'];
        $cursorSorts = ['id', 'name', 'status', 'created_at'];

        if ($request->boolean('compact')) {
            $compactQuery = DB::table("{$table} as {$alias}")
                ->leftJoin('product_units as bu', "{$alias}.base_unit_id", '=', 'bu.id')
                ->select([
                    "{$alias}.id",
                    "{$alias}.name",
                    "{$alias}.base_unit_id",
                    DB::raw("COALESCE({$alias}.base_unit_name, bu.name) as base_unit_name"),
                    "{$alias}.status",
                ]);

            if ($request->filled('search')) {
                $this->applyMasterTokenSearch(
                    $compactQuery,
                    (string) $request->input('search'),
                    ["{$alias}.name", "{$alias}.base_unit_name", 'bu.name']
                );
            }
            $this->applyMasterStatusFilter($compactQuery, $request->input('status'), "{$alias}.status");
            if ($request->filled('base_unit_id') && is_numeric($request->input('base_unit_id'))) {
                $compactQuery->where("{$alias}.base_unit_id", (int) $request->input('base_unit_id'));
            } elseif ($request->filled('base_unit') && strcasecmp(trim((string) $request->input('base_unit')), 'All') !== 0) {
                $buRaw = trim((string) $request->input('base_unit'));
                if (is_numeric($buRaw)) {
                    $compactQuery->where("{$alias}.base_unit_id", (int) $buRaw);
                } else {
                    $compactQuery->where(static function ($q) use ($alias, $buRaw): void {
                        $q->where("{$alias}.base_unit_name", $buRaw)->orWhere('bu.name', $buRaw);
                    });
                }
            }

            return response()->json([
                'status' => 'success',
                'data' => $compactQuery->orderBy("{$alias}.id", 'desc')->get(),
            ])->header('Cache-Control', $noStoreHeader);
        }

        $hasSearch = $request->filled('search');
        $hasStatus = $request->filled('status') && strcasecmp(trim((string) $request->input('status')), 'All') !== 0;
        $rawBaseUnit = $request->input('base_unit_id') ?? $request->input('base_unit') ?? $request->input('base_unit_name');
        $baseUnitTrimmed = trim((string) ($rawBaseUnit ?? ''));
        $hasBaseUnitFilter = $baseUnitTrimmed !== '' && strcasecmp($baseUnitTrimmed, 'All') !== 0;

        $sortBy = (string) $request->input('sort_by', 'id');
        if ($sortBy === 'baseUnit' || $sortBy === 'base_unit') {
            $sortBy = 'base_unit_name';
        } elseif ($sortBy === 'products') {
            $sortBy = 'products_count';
        } elseif ($sortBy === $usageSortKey || $sortBy === $itemsCountField) {
            $sortBy = $itemsCountField;
        }
        $allowedAllSorts = [...$cursorSorts, 'base_unit_name', 'products_count', $itemsCountField];
        if (!in_array($sortBy, $allowedAllSorts, true)) {
            $sortBy = 'id';
        }
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';

        $applyFilters = function ($query) use ($request, $alias, $hasSearch, $hasStatus, $hasBaseUnitFilter, $baseUnitTrimmed): void {
            if ($hasSearch) {
                $this->applyMasterTokenSearch(
                    $query,
                    (string) $request->input('search'),
                    ["{$alias}.name", "{$alias}.base_unit_name", 'bu.name', "{$alias}.description"]
                );
            }

            if ($hasStatus) {
                $this->applyMasterStatusFilter($query, $request->input('status'), "{$alias}.status");
            }

            if ($hasBaseUnitFilter) {
                if (is_numeric($baseUnitTrimmed)) {
                    $query->where("{$alias}.base_unit_id", (int) $baseUnitTrimmed);
                } else {
                    $query->where(static function ($q) use ($alias, $baseUnitTrimmed): void {
                        $q->where("{$alias}.base_unit_name", $baseUnitTrimmed)
                            ->orWhere('bu.name', $baseUnitTrimmed);
                    });
                }
            }
        };

        $isAll = $request->boolean('all') || $request->input('per_page') === 'all';
        $wantsPagination = !$isAll && ($request->has('per_page') || $request->has('page') || $request->has('cursor'));

        if ($wantsPagination) {
            $usesAggregateSort = in_array($sortBy, ['products_count', $itemsCountField], true);
            $result = $this->executeMasterListPagination(
                $request,
                function (bool $withSelect) use ($table, $alias, $usesAggregateSort, $config) {
                    if ($withSelect && $usesAggregateSort) {
                        return $this->buildLinkedUnitListingQuery($config);
                    }
                    $q = DB::table("{$table} as {$alias}")
                        ->leftJoin('product_units as bu', "{$alias}.base_unit_id", '=', 'bu.id');
                    return $withSelect
                        ? $q->select([
                            "{$alias}.id",
                            "{$alias}.name",
                            "{$alias}.base_unit_id",
                            "{$alias}.base_unit_name",
                            'bu.name as base_unit_rel_name',
                            "{$alias}.description",
                            "{$alias}.status",
                            "{$alias}.created_at",
                            "{$alias}.updated_at",
                        ])
                        : $q;
                },
                $applyFilters,
                $alias,
                $sortBy,
                $sortOrder,
                $cursorSorts
            );

            $pageRows = $result['rows'];
            if (!$usesAggregateSort && $pageRows->isNotEmpty()) {
                $pageIds = $pageRows->pluck('id')->all();

                $prodCounts = DB::table('products')
                    ->selectRaw("{$productFk} as unit_id, COUNT(*) as cnt")
                    ->whereNull('deleted_at')
                    ->whereIn($productFk, $pageIds)
                    ->groupBy($productFk)
                    ->pluck('cnt', 'unit_id');

                $linkCounts = DB::table('product_unit_links as pul')
                    ->join('products as p', 'pul.product_id', '=', 'p.id')
                    ->selectRaw('pul.unit_id, COUNT(DISTINCT pul.product_id) as cnt')
                    ->where('pul.unit_type', $linkType)
                    ->where('pul.is_active', true)
                    ->whereNull('p.deleted_at')
                    ->whereIn('pul.unit_id', $pageIds)
                    ->groupBy('pul.unit_id')
                    ->pluck('cnt', 'unit_id');

                $parentTable = $itemsTable === 'sale_items' ? 'sales' : 'purchases';
                $parentFk = $itemsTable === 'sale_items' ? 'sale_id' : 'purchase_id';
                $itemCounts = DB::table("{$itemsTable} as li")
                    ->join("{$parentTable} as doc", "li.{$parentFk}", '=', 'doc.id')
                    ->selectRaw('li.unit_id, COUNT(*) as cnt')
                    ->whereIn('li.unit_id', $pageIds)
                    ->whereNotIn('doc.status', ['Cancelled', 'Void', 'Voided'])
                    ->groupBy('li.unit_id')
                    ->pluck('cnt', 'unit_id');

                foreach ($pageRows as $row) {
                    $row->products_count = max(
                        (int) ($prodCounts[$row->id] ?? 0),
                        (int) ($linkCounts[$row->id] ?? 0)
                    );
                    $row->{$itemsCountField} = (int) ($itemCounts[$row->id] ?? 0);
                }
            }

            return response()->json([
                'status' => 'success',
                'data' => $this->formatLinkedUnitRows($pageRows, $config),
                'total' => $result['total'],
                'pagination' => $result['pagination'],
            ])->header('Cache-Control', $noStoreHeader);
        }

        if (!$hasSearch && !$hasStatus && !$hasBaseUnitFilter && $sortBy === 'id' && $sortOrder === 'desc') {
            $units = $this->formatLinkedUnitRows(
                $this->buildLinkedUnitListingQuery($config)
                    ->orderByDesc("{$alias}.id")
                    ->get(),
                $config
            );

            return response()->json([
                'status' => 'success',
                'data' => $units,
            ])->header('Cache-Control', $noStoreHeader);
        }

        $query = $this->buildLinkedUnitListingQuery($config);
        $applyFilters($query);

        if (in_array($sortBy, [...$cursorSorts, 'base_unit_name'], true)) {
            $query->orderBy("{$alias}.{$sortBy}", $sortOrder);
            if ($sortBy !== 'id') {
                $query->orderBy("{$alias}.id", $sortOrder);
            }
        } else {
            $query->orderBy($sortBy, $sortOrder)->orderByDesc("{$alias}.id");
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->formatLinkedUnitRows($query->get(), $config),
        ])->header('Cache-Control', $noStoreHeader);
    }
}
