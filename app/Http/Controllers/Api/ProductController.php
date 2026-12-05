<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Brand;
use App\Models\ProductCategory;
use App\Models\SubCategory;
use App\Models\ProductUnit;
use App\Models\SaleUnit;
use App\Models\PurchaseUnit;
use App\Models\Variation;
use App\Models\Outlet;
use App\Models\Supplier;
use App\Models\User;
use App\Http\Requests\StoreProductRequest;
use App\Http\Resources\ProductResource;
use App\Http\Resources\ProductListResource;
use App\Services\ProductCreateService;
use App\Support\ListCursorHelper;
use App\Support\StrictUtf8CsvParser;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    private function invalidateProductCaches(): void
    {
        \App\Http\Resources\ProductListResource::clearStaticCache();
    }

    public function index(Request $request)
    {
        $warehouseParam = $request->input('warehouse_id') ?? $request->input('outlet_id');
        $warehouseId = ($warehouseParam && $warehouseParam !== 'All' && $warehouseParam !== 'all')
            ? (int)$warehouseParam
            : null;
        $isPos = $request->boolean('is_pos') || $request->filled('for_pos') || $request->boolean('all_pages');
        $isCompactList = !$isPos && $request->boolean('compact_list', false);

        // The list only needs summary fields and the primary image. Full
        // variants/images/unit links are loaded by show() for Details/Edit.
        $relations = [
            'primaryImage:id,product_id,disk,path,is_primary,sort_order',
        ];
        if ($isCompactList) {
            $relations['variants'] = fn ($q) => $q->select([
                'id', 'product_id', 'name', 'sku', 'barcode',
                'cost_price', 'selling_price', 'wholesale_price',
                'is_active', 'sort_order', 'image_url',
            ]);
            $relations[] = 'variants.values:id,product_variant_id,attribute_name,attribute_value';
        } else {
            $relations['variants'] = fn ($q) => $q->select(['id', 'product_id', 'name', 'sku', 'barcode', 'cost_price', 'selling_price', 'retail_prices', 'wholesale_price', 'wholesale_prices', 'is_active', 'sort_order', 'image_url']);
            $relations[] = 'variants.values:id,product_variant_id,attribute_name,attribute_value';
            $filterSingleOutlet = !$isPos && !$request->boolean('all_warehouses') && $warehouseId !== null;
            $relations['variants.stockBalances'] = function ($q) use ($warehouseId, $filterSingleOutlet) {
                $q->select(['id', 'product_variant_id', 'warehouse_id', 'quantity']);
                if ($filterSingleOutlet) {
                    $q->where('warehouse_id', $warehouseId);
                }
            };
            $relations['stockBalances'] = function ($q) use ($warehouseId, $filterSingleOutlet) {
                $q->select(['id', 'product_id', 'warehouse_id', 'product_variant_id', 'quantity']);
                if ($filterSingleOutlet) {
                    $q->where('warehouse_id', $warehouseId);
                }
            };
            $relations[] = 'unitLinks:id,product_id,product_variant_id,unit_type,unit_id,unit_name,conversion_rate,is_default,is_active';
        }

        $query = Product::query()
            ->select([
                'id', 'uuid', 'code', 'sku', 'barcode', 'barcode_symbology',
                'name', 'alternative_name', 'category_id', 'category_name',
                'sub_category_id', 'sub_category_name', 'brand_id', 'brand_name',
                'supplier_id', 'supplier_name', 'base_unit_id', 'unit_name',
                'purchase_unit_id', 'purchase_unit', 'sale_unit_id', 'sale_unit',
                'cost_price', 'selling_price', 'purchase_price', 'retail_price',
                'retail_prices', 'wholesale_price', 'wholesale_prices', 'stock_quantity',
                'alert_quantity', 'stock_alert', 'low_qty', 'has_variants',
                'image_url', 'status', 'is_active', 'added_by',
            ])
            ->with($relations);

        if ($warehouseId !== null) {
            $query->withSum(['stockBalances as warehouse_stock' => function ($q) use ($warehouseId) {
                $q->where('warehouse_id', $warehouseId);
            }], 'quantity');
        }

        $this->applyProductListFilters($query, $request, $warehouseId);

        $canViewCost = app(\App\Services\PurchaseAccountingService::class)->canViewCost($request);
        $request->attributes->set('_can_view_cost', $canViewCost);

        $sortBy = $request->input('sort_by', 'id');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSorts = [
            'id', 'name', 'code', 'sku', 'category_name', 'brand_name',
            'has_variants', 'retail_price', 'selling_price',
            'stock_quantity', 'alert_quantity', 'low_qty',
            'added_by',
        ];
        if ($canViewCost) {
            $allowedSorts[] = 'purchase_price';
            $allowedSorts[] = 'cost_price';
        }
        if (!in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'id';
            $sortOrder = 'desc';
        }

        $isPos = $request->boolean('is_pos') || $request->filled('for_pos') || $request->boolean('all_pages');
        $isCompactList = !$isPos && $request->boolean('compact_list', false);
        $maxAllowedPerPage = $isPos ? 250 : 100;
        $perPage = (int)$request->input('per_page', 50);
        if ($perPage <= 0) $perPage = 50;
        if ($perPage > $maxAllowedPerPage) $perPage = $maxAllowedPerPage;

        $page = max(1, (int)$request->input('page', 1));
        $search = trim((string)$request->input('search', ''));

        $inStockFirst = $isPos && $warehouseId !== null && $request->boolean('in_stock_first');
        $cursorData = $inStockFirst ? null : ListCursorHelper::decode(
            (string)$request->input('cursor', ''),
            $sortBy,
            $sortOrder,
            $allowedSorts,
            ['id'],
            ['retail_price', 'selling_price', 'purchase_price', 'cost_price', 'stock_quantity', 'alert_quantity', 'low_qty']
        );
        $isScrollPage = ($page > 1 || $cursorData !== null);
        $knownTotal = $request->filled('known_total') ? max(0, (int)$request->input('known_total')) : null;
        $skipCount = ($request->boolean('skip_count') || $request->boolean('skip_summary')) && $isScrollPage && $knownTotal !== null && $knownTotal > 0;

        if ($cursorData !== null) {
            ListCursorHelper::apply($query, $sortBy, $sortOrder, $cursorData, 'id');
        }
        if ($inStockFirst) {
            $query->orderByRaw(
                'CASE WHEN COALESCE((SELECT SUM(quantity) FROM stock_balances WHERE stock_balances.product_id = products.id AND stock_balances.warehouse_id = ?), 0) > 0 THEN 0 ELSE 1 END ASC',
                [$warehouseId]
            );
        }
        $query->orderBy($sortBy, $sortOrder);
        if ($sortBy !== 'id') {
            $query->orderBy('id', $sortOrder);
        }

        $hasMore = false;
        if ($page === 1 && $search !== '' && $cursorData === null) {
            $fetched = (clone $query)->forPage(1, $perPage + 1)->get();
            $hasMore = $fetched->count() > $perPage;
            if (!$hasMore) {
                $total = $fetched->count();
                $lastPage = 1;
                $items = $fetched;
            } else {
                $items = $fetched->take($perPage)->values();
                $total = (int)(clone $query)->toBase()->getCountForPagination();
                $lastPage = (int)ceil($total / max(1, $perPage));
            }
        } elseif ($skipCount) {
            $total = $knownTotal;
            $lastPage = (int)ceil($total / max(1, $perPage));
            $offset = $cursorData !== null ? 0 : (($page - 1) * $perPage);
            $fetched = $query->offset($offset)->limit($perPage + 1)->get();
            $hasMore = $fetched->count() > $perPage;
            $items = $hasMore ? $fetched->take($perPage)->values() : $fetched;
        } else {
            $total = (int)(clone $query)->toBase()->getCountForPagination();
            $lastPage = max(1, (int)ceil($total / max(1, $perPage)));
            $offset = $cursorData !== null ? 0 : (($page - 1) * $perPage);
            $fetched = $query->offset($offset)->limit($perPage + 1)->get();
            $hasMore = $fetched->count() > $perPage;
            $items = $hasMore ? $fetched->take($perPage)->values() : $fetched;
        }

        // Replace correlated per-variant stock subqueries with a single batched GROUP BY query
        if ($isCompactList && $items->isNotEmpty()) {
            $variantIds = [];
            foreach ($items as $p) {
                if ($p->relationLoaded('variants')) {
                    foreach ($p->variants as $v) {
                        $variantIds[] = (int)$v->id;
                    }
                }
            }
            if (!empty($variantIds)) {
                $variantSums = DB::table('stock_balances')
                    ->selectRaw('product_variant_id, COALESCE(SUM(quantity), 0) as qty')
                    ->whereIn('product_variant_id', array_values(array_unique($variantIds)))
                    ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
                    ->groupBy('product_variant_id')
                    ->pluck('qty', 'product_variant_id');

                foreach ($items as $p) {
                    if ($p->relationLoaded('variants')) {
                        foreach ($p->variants as $v) {
                            $v->setAttribute('warehouse_stock', (float)($variantSums[$v->id] ?? 0.0));
                        }
                    }
                }
            }
        }

        $lastRow = $items->last();
        $nextCursor = ($hasMore && $lastRow)
            ? ListCursorHelper::encode($lastRow, $sortBy, $sortOrder, $allowedSorts, 'id')
            : null;

        $pagination = [
            'current_page' => $page,
            'per_page'     => $perPage,
            'total'        => $total,
            'last_page'    => max(1, $lastPage),
            'has_more'     => $hasMore,
        ];
        if ($nextCursor !== null) {
            $pagination['next_cursor'] = $nextCursor;
        }

        return response()->json([
            'status'     => 'success',
            'data'       => ProductListResource::collection($items)->resolve($request),
            'pagination' => $pagination,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    /**
     * High-performance Delta / Incremental Synchronization endpoint for POS & ERP clients.
     * Returns products updated since a given timestamp, along with deleted product IDs.
     */
    public function sync(Request $request)
    {
        $computeCatalogStats = static function (): array {
            $row = Product::query()
                ->selectRaw('COUNT(*) as active_count, COALESCE(MIN(id), 0) as min_id, COALESCE(MAX(id), 0) as max_id, COALESCE(SUM(id), 0) as sum_id')
                ->first();

            return [
                'active_count' => (int) ($row->active_count ?? 0),
                'min_id' => (int) ($row->min_id ?? 0),
                'max_id' => (int) ($row->max_id ?? 0),
                'sum_id' => (int) ($row->sum_id ?? 0),
            ];
        };

        // Ultra-lightweight (<2ms) catalog integrity probe so offline SQLite clients
        // detect DB reseeds, restores, or hard-deletes without downloading product rows.
        if ($request->boolean('stats_only', false)) {
            return response()->json([
                'status' => 'success',
                'server_time' => now()->toIso8601String(),
                'catalog_stats' => $computeCatalogStats(),
            ])->header('Cache-Control', 'no-cache, no-store, must-revalidate');
        }

        // Authoritative active product ID snapshot so clients can prune ghost/stale
        // local SQLite product rows in <150ms without wiping offline_sales_outbox.
        if ($request->boolean('ids_only', false)) {
            $activeIds = Product::query()
                ->orderBy('id', 'asc')
                ->pluck('id')
                ->map(static fn ($id) => (int) $id)
                ->values()
                ->all();

            return response()->json([
                'status' => 'success',
                'server_time' => now()->toIso8601String(),
                'catalog_stats' => $computeCatalogStats(),
                'active_ids' => $activeIds,
            ])->header('Cache-Control', 'no-cache, no-store, must-revalidate');
        }

        $warehouseParam = $request->input('warehouse_id') ?? $request->input('outlet_id');
        $warehouseId = ($warehouseParam && $warehouseParam !== 'All' && $warehouseParam !== 'all')
            ? (int)$warehouseParam
            : null;

        $appTz = (string) config('app.timezone', 'UTC');
        $sinceParam = $request->input('updated_since') ?? $request->input('since');
        $cursorParam = trim((string)$request->input('cursor', ''));
        $limit = max(1, min((int)($request->input('limit', 500)), 5000));
        $singleWarehouseOnly = $request->boolean('single_warehouse_only', false);

        $query = Product::query()
            ->select([
                'id', 'uuid', 'code', 'sku', 'barcode', 'barcode_symbology',
                'name', 'alternative_name', 'category_id', 'category_name',
                'sub_category_id', 'sub_category_name', 'brand_id', 'brand_name',
                'supplier_id', 'supplier_name', 'base_unit_id', 'unit_name',
                'purchase_unit_id', 'purchase_unit', 'sale_unit_id', 'sale_unit',
                'cost_price', 'selling_price', 'purchase_price', 'retail_price',
                'retail_prices', 'wholesale_price', 'wholesale_prices', 'stock_quantity',
                'alert_quantity', 'stock_alert', 'low_qty', 'has_variants',
                'image_url', 'status', 'is_active', 'added_by', 'updated_at',
            ])
            ->with([
                'primaryImage:id,product_id,disk,path,is_primary,sort_order',
                'variants:id,product_id,name,sku,barcode,cost_price,selling_price,retail_prices,wholesale_price,wholesale_prices,is_active,sort_order,image_url',
                'variants.values:id,product_variant_id,attribute_name,attribute_value',
                'variants.stockBalances' => function ($q) use ($warehouseId, $singleWarehouseOnly) {
                    $q->select(['id', 'product_variant_id', 'warehouse_id', 'quantity']);
                    if ($singleWarehouseOnly && $warehouseId !== null) {
                        $q->where('warehouse_id', $warehouseId);
                    }
                },
                'stockBalances' => function ($q) use ($warehouseId, $singleWarehouseOnly) {
                    $q->select(['id', 'product_id', 'warehouse_id', 'product_variant_id', 'quantity']);
                    if ($singleWarehouseOnly && $warehouseId !== null) {
                        $q->where('warehouse_id', $warehouseId);
                    }
                },
                'unitLinks:id,product_id,product_variant_id,unit_type,unit_id,unit_name,conversion_rate,is_default,is_active',
            ]);

        if ($warehouseId !== null) {
            $query->withSum(['stockBalances as warehouse_stock' => function ($q) use ($warehouseId) {
                $q->where('warehouse_id', $warehouseId);
            }], 'quantity');
        }

        $deletedIds = [];
        if (!empty($sinceParam)) {
            try {
                // Normalize incoming ISO-8601 timestamps (e.g. Dart UTC "...Z" or "+06:30")
                // into the database/app timezone so DATETIME comparisons stay exact.
                $since = Carbon::parse($sinceParam)->setTimezone($appTz);

                // Pre-resolve changed variant parents and stock_balances parents instead of
                // correlated OR EXISTS (orWhereHas), which forced full table scans on products.
                $variantProductIds = ProductVariant::query()
                    ->where('updated_at', '>=', $since)
                    ->distinct()
                    ->pluck('product_id')
                    ->all();

                $stockBalanceProductIds = DB::table('stock_balances')
                    ->where('updated_at', '>=', $since)
                    ->distinct()
                    ->pluck('product_id')
                    ->all();

                $relatedChangedProductIds = array_values(array_unique(array_merge(
                    $variantProductIds,
                    $stockBalanceProductIds
                )));

                $query->where(function ($q) use ($since, $relatedChangedProductIds) {
                    $q->where('updated_at', '>=', $since);
                    if (!empty($relatedChangedProductIds)) {
                        $q->orWhereIn('id', $relatedChangedProductIds);
                    }
                });

                if ($cursorParam === '') {
                    $deletedIds = Product::onlyTrashed()
                        ->where('deleted_at', '>=', $since)
                        ->pluck('id')
                        ->toArray();
                }
            } catch (\Exception $e) {
                // If timestamp parsing fails, ignore updated_since filter
            }
        }

        if ($cursorParam !== '') {
            $decodedCursor = json_decode(base64_decode($cursorParam, true) ?: '', true);
            if (is_array($decodedCursor) && !empty($decodedCursor['u']) && isset($decodedCursor['i'])) {
                try {
                    $cUpdated = Carbon::parse((string)$decodedCursor['u'])->setTimezone($appTz);
                    $cId = (int)$decodedCursor['i'];
                    $query->where(function ($q) use ($cUpdated, $cId) {
                        $q->where('updated_at', '>', $cUpdated)
                          ->orWhere(function ($eq) use ($cUpdated, $cId) {
                              $eq->where('updated_at', '=', $cUpdated)->where('id', '>', $cId);
                          });
                    });
                } catch (\Throwable $e) {
                    // Ignore invalid cursor token
                }
            }
        }

        $fetched = $query->orderBy('updated_at', 'asc')->orderBy('id', 'asc')->limit($limit + 1)->get();
        $hasMore = $fetched->count() > $limit;
        $items = $hasMore ? $fetched->take($limit)->values() : $fetched;

        $nextCursor = null;
        if ($hasMore && $items->isNotEmpty()) {
            $last = $items->last();
            $lastUpdatedStr = $last->updated_at instanceof Carbon
                ? $last->updated_at->toIso8601String()
                : (string)$last->updated_at;
            $nextCursor = base64_encode(json_encode([
                'u' => $lastUpdatedStr,
                'i' => (int)$last->id,
            ]));
        }

        $payload = [
            'status' => 'success',
            'server_time' => now()->toIso8601String(),
            'count' => $items->count(),
            'has_more' => $hasMore,
            'next_cursor' => $nextCursor,
            'products' => ProductListResource::collection($items)->resolve($request),
            'deleted_ids' => $deletedIds,
        ];
        if ($cursorParam === '') {
            $payload['catalog_stats'] = $computeCatalogStats();
        }

        return response()->json($payload)->header('Cache-Control', 'no-cache, no-store, must-revalidate');
    }

    public function createOptions(Request $request, ProductCreateService $service)
    {
        // Product Create uses 50-per-page initial option loading + live server-side
        // search/infinite-scroll via GET /api/products/option-search.
        // Payload drops from ~1.5 MB -> ~20 KB and latency drops to <30 ms.
        $loadAll = $request->boolean('all');
        $perPage = $loadAll
            ? 0
            : min(max((int) $request->input('per_page', 50), 1), 200);
        $activeScope = static fn ($q) => $q->where('status', 'Active')->orWhereNull('status');

        $takeSlice = static function ($query, int $limit): array {
            if ($limit <= 0) {
                return [$query->get(), false];
            }
            $rows = $query->limit($limit + 1)->get();
            $hasMore = $rows->count() > $limit;
            return [$hasMore ? $rows->slice(0, $limit)->values() : $rows, $hasMore];
        };

        [$categories, $hasMoreCategories] = $takeSlice(
            DB::table('product_categories')
                ->select('id', 'name', 'status')
                ->where($activeScope)
                ->orderBy('name')
                ->orderBy('id'),
            $perPage
        );

        [$brands, $hasMoreBrands] = $takeSlice(
            DB::table('brands')
                ->select('id', 'name', 'status')
                ->where($activeScope)
                ->orderBy('name')
                ->orderBy('id'),
            $perPage
        );

        [$units, $hasMoreUnits] = $takeSlice(
            DB::table('product_units')
                ->select('id', 'name', 'status')
                ->where($activeScope)
                ->orderBy('name')
                ->orderBy('id'),
            $perPage
        );

        [$suppliers, $hasMoreSuppliers] = $takeSlice(
            DB::table('suppliers')
                ->select('id', 'name', 'phone', 'status')
                ->where($activeScope)
                ->orderBy('name')
                ->orderBy('id'),
            $perPage
        );

        [$rawVariations, $hasMoreVariations] = $takeSlice(
            DB::table('variations')
                ->select('id', 'name', 'variation_types', 'status')
                ->where($activeScope)
                ->orderBy('name')
                ->orderBy('id'),
            $perPage
        );

        $variations = $rawVariations
            ->map(static fn ($row) => [
                'id' => (int) $row->id,
                'name' => trim((string) $row->name),
                'variation_types' => self::decodeVariationTypes($row->variation_types),
                'status' => (string) ($row->status ?: 'Active'),
            ])
            ->filter(static fn (array $v) => $v['name'] !== '')
            ->values();

        // Scope initial sub-categories to requested category (or first active category)
        $targetCategoryId = $request->filled('category_id')
            ? (int) $request->input('category_id')
            : ($categories->first()->id ?? null);
        $targetCategoryName = trim((string) $request->input('category_name', $categories->first()->name ?? ''));
        $subCatQuery = DB::table('sub_categories')
            ->select('id', 'parent_category_id', 'parent_category_name', 'name', 'status')
            ->where($activeScope);
        if (!$loadAll && (($targetCategoryId !== null && $targetCategoryId > 0) || $targetCategoryName !== '')) {
            $subCatQuery->where(static function ($q) use ($targetCategoryId, $targetCategoryName) {
                if ($targetCategoryId !== null && $targetCategoryId > 0) {
                    $q->where('parent_category_id', $targetCategoryId);
                }
                if ($targetCategoryName !== '') {
                    $method = ($targetCategoryId !== null && $targetCategoryId > 0) ? 'orWhereRaw' : 'whereRaw';
                    $q->{$method}('LOWER(parent_category_name) = ?', [mb_strtolower($targetCategoryName, 'UTF-8')]);
                }
            });
        }
        [$subCategories, $hasMoreSubCategories] = $takeSlice(
            $subCatQuery->orderBy('name')->orderBy('id'),
            $perPage
        );

        // Scope initial sale/purchase units to requested base unit (or first active base unit)
        $targetBaseUnitId = $request->filled('base_unit_id')
            ? (int) $request->input('base_unit_id')
            : ($units->first()->id ?? null);
        $targetBaseUnitName = trim((string) $request->input('base_unit_name', $units->first()->name ?? ''));

        $applyBaseUnitScope = static function ($query) use ($loadAll, $targetBaseUnitId, $targetBaseUnitName): void {
            if ($loadAll || (($targetBaseUnitId === null || $targetBaseUnitId <= 0) && $targetBaseUnitName === '')) {
                return;
            }
            $query->where(static function ($q) use ($targetBaseUnitId, $targetBaseUnitName) {
                $q->where(static function ($generic) {
                    $generic->where(static fn ($idQ) => $idQ->whereNull('base_unit_id')->orWhere('base_unit_id', '<=', 0))
                        ->where(static fn ($nQ) => $nQ->whereNull('base_unit_name')->orWhereRaw("TRIM(base_unit_name) = ''"));
                });
                if ($targetBaseUnitId !== null && $targetBaseUnitId > 0) {
                    $q->orWhere('base_unit_id', $targetBaseUnitId);
                }
                if ($targetBaseUnitName !== '') {
                    $q->orWhereRaw('LOWER(base_unit_name) = ?', [mb_strtolower($targetBaseUnitName, 'UTF-8')]);
                }
            });
        };

        $saleUnitsQuery = DB::table('sale_units')
            ->select('id', 'name', 'base_unit_id', 'base_unit_name', 'status')
            ->where($activeScope);
        $applyBaseUnitScope($saleUnitsQuery);
        [$saleUnits, $hasMoreSaleUnits] = $takeSlice(
            $saleUnitsQuery->orderBy('name')->orderBy('id'),
            $perPage
        );

        $purchaseUnitsQuery = DB::table('purchase_units')
            ->select('id', 'name', 'base_unit_id', 'base_unit_name', 'status')
            ->where($activeScope);
        $applyBaseUnitScope($purchaseUnitsQuery);
        [$purchaseUnits, $hasMorePurchaseUnits] = $takeSlice(
            $purchaseUnitsQuery->orderBy('name')->orderBy('id'),
            $perPage
        );

        [$warehouses, $hasMoreWarehouses] = $takeSlice(
            DB::table('outlets')
                ->select('id', 'name', 'is_active')
                ->where(static fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->orderBy('id'),
            $perPage
        );
        $warehouses = $warehouses
            ->unique('name')
            ->map(static fn ($row) => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'is_active' => $row->is_active === null ? true : (bool) $row->is_active,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => [
                'categories' => $categories,
                'sub_categories' => $subCategories,
                'brands' => $brands,
                'units' => $units,
                'sale_units' => $saleUnits,
                'purchase_units' => $purchaseUnits,
                'suppliers' => $suppliers,
                'variation_attributes' => $variations,
                'warehouses' => $warehouses,
                'options_meta' => [
                    'per_page' => $perPage > 0 ? $perPage : 0,
                    'has_more' => [
                        'categories' => $hasMoreCategories,
                        'sub_categories' => $hasMoreSubCategories,
                        'brands' => $hasMoreBrands,
                        'units' => $hasMoreUnits,
                        'sale_units' => $hasMoreSaleUnits,
                        'purchase_units' => $hasMorePurchaseUnits,
                        'suppliers' => $hasMoreSuppliers,
                        'variation_attributes' => $hasMoreVariations,
                        'warehouses' => $hasMoreWarehouses,
                    ],
                ],
                'suggested_sku' => $service->generateNextSku(),
                'barcode_symbologies' => [
                    'CODE128',
                    'CODE39',
                    'EAN8',
                    'EAN13',
                    'UPC',
                ],
                'permissions' => [
                    'can_create_product' => true,
                    'can_manage_variants' => true,
                    'can_add_opening_stock' => true,
                    'can_upload_images' => true,
                ],
                'config' => [
                    'max_images' => 5,
                    'max_image_size_mb' => 5,
                    'selling_below_cost_behavior' => 'warning',
                ],
            ],
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    /**
     * Unified paginated + multi-token server-side search endpoint for Product Create/Edit
     * master dropdowns (50 items per page, zero COUNT(*), prefix-ranked).
     */
    public function optionSearch(Request $request)
    {
        $type = strtolower(trim((string) $request->input('type', '')));
        $page = max(1, (int) $request->input('page', 1));
        $perPage = min(max((int) $request->input('per_page', 50), 1), 100);
        $offset = ($page - 1) * $perPage;
        $includeInactive = $request->boolean('include_inactive', false);
        $rawSearch = trim((string) $request->input('search', ''));
        $rawSearch = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $rawSearch) ?? $rawSearch;
        $rawSearch = trim(str_replace("\u{00A0}", ' ', $rawSearch));

        $tokens = [];
        if ($rawSearch !== '') {
            $parts = preg_split('/[\s]+/u', mb_strtolower($rawSearch, 'UTF-8')) ?: [];
            foreach ($parts as $p) {
                $p = trim($p);
                if ($p !== '') {
                    $tokens[] = $p;
                }
                if (count($tokens) >= 6) {
                    break;
                }
            }
        }

        $escapeLike = static fn (string $v): string => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $v);
        $activeScope = static fn ($q) => $q->where('status', 'Active')->orWhereNull('status');

        $applyTokenFilter = static function ($query, array $columns) use ($tokens, $escapeLike): void {
            foreach ($tokens as $tok) {
                $like = '%' . $escapeLike($tok) . '%';
                $query->where(static function ($q) use ($columns, $like) {
                    foreach ($columns as $idx => $col) {
                        $method = $idx === 0 ? 'whereRaw' : 'orWhereRaw';
                        $q->{$method}("LOWER(COALESCE({$col}, '')) LIKE ? ESCAPE '!'", [$like]);
                    }
                });
            }
        };

        $applyOrdering = static function ($query, string $nameCol = 'name') use ($rawSearch, $escapeLike): void {
            if ($rawSearch !== '') {
                $prefixLike = $escapeLike(mb_strtolower($rawSearch, 'UTF-8')) . '%';
                $query->orderByRaw("CASE WHEN LOWER(COALESCE({$nameCol}, '')) LIKE ? ESCAPE '!' THEN 0 ELSE 1 END ASC", [$prefixLike]);
            }
            $query->orderBy($nameCol, 'asc')->orderBy('id', 'asc');
        };

        switch ($type) {
            case 'category':
            case 'categories':
                $q = DB::table('product_categories')->select('id', 'name', 'status');
                if (!$includeInactive) {
                    $q->where($activeScope);
                }
                $applyTokenFilter($q, ['name']);
                $applyOrdering($q);
                $fetched = $q->offset($offset)->limit($perPage + 1)->get();
                break;

            case 'sub_category':
            case 'sub_categories':
                $parentId = $request->filled('parent_id') ? (int) $request->input('parent_id') : null;
                $parentName = trim((string) $request->input('parent_name', ''));
                $q = DB::table('sub_categories')
                    ->select('id', 'parent_category_id', 'parent_category_name', 'name', 'status');
                if (!$includeInactive) {
                    $q->where($activeScope);
                }
                if (($parentId !== null && $parentId > 0) || $parentName !== '') {
                    $q->where(static function ($sq) use ($parentId, $parentName) {
                        if ($parentId !== null && $parentId > 0) {
                            $sq->where('parent_category_id', $parentId);
                        }
                        if ($parentName !== '') {
                            $method = ($parentId !== null && $parentId > 0) ? 'orWhereRaw' : 'whereRaw';
                            $sq->{$method}('LOWER(parent_category_name) = ?', [mb_strtolower($parentName, 'UTF-8')]);
                        }
                    });
                }
                $applyTokenFilter($q, ['name']);
                $applyOrdering($q);
                $fetched = $q->offset($offset)->limit($perPage + 1)->get();
                break;

            case 'brand':
            case 'brands':
                $q = DB::table('brands')->select('id', 'name', 'status');
                if (!$includeInactive) {
                    $q->where($activeScope);
                }
                $applyTokenFilter($q, ['name']);
                $applyOrdering($q);
                $fetched = $q->offset($offset)->limit($perPage + 1)->get();
                break;

            case 'supplier':
            case 'suppliers':
                $q = DB::table('suppliers')->select('id', 'name', 'phone', 'status');
                if (!$includeInactive) {
                    $q->where($activeScope);
                }
                $applyTokenFilter($q, ['name', 'phone']);
                $applyOrdering($q);
                $fetched = $q->offset($offset)->limit($perPage + 1)->get();
                break;

            case 'unit':
            case 'units':
                $q = DB::table('product_units')->select('id', 'name', 'status');
                if (!$includeInactive) {
                    $q->where($activeScope);
                }
                $applyTokenFilter($q, ['name']);
                $applyOrdering($q);
                $fetched = $q->offset($offset)->limit($perPage + 1)->get();
                break;

            case 'sale_unit':
            case 'sale_units':
            case 'purchase_unit':
            case 'purchase_units':
                $table = str_starts_with($type, 'sale') ? 'sale_units' : 'purchase_units';
                $baseUnitId = $request->filled('base_unit_id') ? (int) $request->input('base_unit_id') : null;
                $baseUnitName = trim((string) $request->input('base_unit_name', ''));
                $q = DB::table($table)->select('id', 'name', 'base_unit_id', 'base_unit_name', 'status');
                if (!$includeInactive) {
                    $q->where($activeScope);
                }
                if (($baseUnitId !== null && $baseUnitId > 0) || $baseUnitName !== '') {
                    $q->where(static function ($uq) use ($baseUnitId, $baseUnitName) {
                        $uq->where(static function ($generic) {
                            $generic->where(static fn ($idQ) => $idQ->whereNull('base_unit_id')->orWhere('base_unit_id', '<=', 0))
                                ->where(static fn ($nQ) => $nQ->whereNull('base_unit_name')->orWhereRaw("TRIM(base_unit_name) = ''"));
                        });
                        if ($baseUnitId !== null && $baseUnitId > 0) {
                            $uq->orWhere('base_unit_id', $baseUnitId);
                        }
                        if ($baseUnitName !== '') {
                            $uq->orWhereRaw('LOWER(base_unit_name) = ?', [mb_strtolower($baseUnitName, 'UTF-8')]);
                        }
                    });
                }
                $applyTokenFilter($q, ['name', 'base_unit_name']);
                $applyOrdering($q);
                $fetched = $q->offset($offset)->limit($perPage + 1)->get();
                break;

            case 'variation':
            case 'variations':
            case 'variation_attributes':
                $q = DB::table('variations')->select('id', 'name', 'variation_types', 'status');
                if (!$includeInactive) {
                    $q->where($activeScope);
                }
                $applyTokenFilter($q, ['name', 'variation_types']);
                $applyOrdering($q);
                $fetched = $q->offset($offset)->limit($perPage + 1)->get()
                    ->map(static fn ($row) => [
                        'id' => (int) $row->id,
                        'name' => trim((string) $row->name),
                        'variation_types' => self::decodeVariationTypes($row->variation_types),
                        'status' => (string) ($row->status ?: 'Active'),
                    ]);
                break;

            case 'variation_type':
            case 'variation_types':
                $variationId = $request->filled('variation_id') ? (int) $request->input('variation_id') : null;
                $variationName = trim((string) $request->input('variation_name', ''));
                $varRow = null;
                if ($variationId !== null && $variationId > 0) {
                    $vq = DB::table('variations')->select('id', 'name', 'variation_types', 'status')->where('id', $variationId);
                    if (!$includeInactive) {
                        $vq->where($activeScope);
                    }
                    $varRow = $vq->first();
                }
                if (!$varRow && $variationName !== '') {
                    $vq = DB::table('variations')
                        ->select('id', 'name', 'variation_types', 'status')
                        ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($variationName, 'UTF-8')]);
                    if (!$includeInactive) {
                        $vq->where($activeScope);
                    }
                    $varRow = $vq->first();
                }
                if (!$varRow) {
                    $fetched = collect();
                    break;
                }
                $allTypes = self::decodeVariationTypes($varRow->variation_types);
                $rawLower = mb_strtolower($rawSearch, 'UTF-8');
                $matched = [];
                foreach ($allTypes as $typeLabel) {
                    $labelLower = mb_strtolower($typeLabel, 'UTF-8');
                    $foldedLabel = preg_replace('/[\-_\/\(\)\[\],.:;]+/u', ' ', $labelLower) ?? $labelLower;
                    if (!empty($tokens)) {
                        $allMatched = true;
                        foreach ($tokens as $tok) {
                            if (!str_contains($labelLower, $tok) && !str_contains($foldedLabel, $tok)) {
                                $allMatched = false;
                                break;
                            }
                        }
                        if (!$allMatched) {
                            continue;
                        }
                    }
                    $matched[] = [
                        'name' => $typeLabel,
                        'variation_id' => (int) $varRow->id,
                        'variation_name' => trim((string) $varRow->name),
                        '_rank' => ($rawLower !== '' && str_starts_with($labelLower, $rawLower)) ? 0 : 1,
                    ];
                }
                if ($rawLower !== '') {
                    usort($matched, static function (array $a, array $b): int {
                        if ($a['_rank'] !== $b['_rank']) {
                            return $a['_rank'] <=> $b['_rank'];
                        }
                        return strnatcasecmp($a['name'], $b['name']);
                    });
                }
                $sliced = array_slice($matched, $offset, $perPage + 1);
                $fetched = collect($sliced)->map(static fn (array $item) => [
                    'name' => $item['name'],
                    'variation_id' => $item['variation_id'],
                    'variation_name' => $item['variation_name'],
                ]);
                break;

            case 'warehouse':
            case 'warehouses':
                $q = DB::table('outlets')->select('id', 'name', 'is_active');
                if (!$includeInactive) {
                    $q->where(static fn ($wq) => $wq->where('is_active', true)->orWhereNull('is_active'));
                }
                $applyTokenFilter($q, ['name']);
                $applyOrdering($q);
                $fetched = $q->offset($offset)->limit($perPage + 1)->get()
                    ->unique('name')
                    ->map(static fn ($row) => [
                        'id' => (int) $row->id,
                        'name' => (string) $row->name,
                        'is_active' => $row->is_active === null ? true : (bool) $row->is_active,
                    ])
                    ->values();
                break;

            default:
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => "Unsupported option type: {$type}",
                ], 422);
        }

        $hasMore = $fetched->count() > $perPage;
        $rows = $hasMore ? $fetched->slice(0, $perPage)->values() : $fetched->values();

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => $rows,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'has_more' => $hasMore,
            ],
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    private static function decodeVariationTypes(mixed $raw): array
    {
        if (is_array($raw)) {
            $decoded = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $json = json_decode($raw, true);
            $decoded = is_array($json) ? $json : explode(',', $raw);
        } else {
            return [];
        }

        $seen = [];
        $result = [];
        foreach ($decoded as $item) {
            $val = trim((string) $item);
            if ($val === '') {
                continue;
            }
            $key = mb_strtolower($val, 'UTF-8');
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $val;
            }
        }
        return $result;
    }

    public function checkIdentifier(Request $request)
    {
        $sku = trim((string)$request->input('sku', ''));
        $barcode = trim((string)$request->input('barcode', ''));
        $ignoreId = $request->input('ignore_id') ?: $request->input('product_id');
        $ignoreVariantId = $request->input('ignore_variant_id') ?: $request->input('variant_id');

        $isAvailable = true;
        $reason = null;

        if ($sku !== '') {
            $productQuery = Product::withTrashed()->where(function ($q) use ($sku) {
                $q->where('code', $sku)->orWhere('sku', $sku);
            });
            if (!empty($ignoreId)) {
                $productQuery->where('id', '!=', $ignoreId);
            }
            $existsInProducts = $productQuery->exists();

            $variantQuery = ProductVariant::withTrashed()->where('sku', $sku);
            if (!empty($ignoreVariantId)) {
                $variantQuery->where('id', '!=', $ignoreVariantId);
            }
            if (!empty($ignoreId)) {
                $variantQuery->where('product_id', '!=', $ignoreId);
            }
            $existsInVariants = $variantQuery->exists();

            if ($existsInProducts || $existsInVariants) {
                $isAvailable = false;
                $reason = 'Product Code / ID is already in use.';
            }
        }

        if ($isAvailable && $barcode !== '') {
            $productQuery = Product::withTrashed()->where('barcode', $barcode);
            if (!empty($ignoreId)) {
                $productQuery->where('id', '!=', $ignoreId);
            }
            $existsInProducts = $productQuery->exists();

            $variantQuery = ProductVariant::withTrashed()->where('barcode', $barcode);
            if (!empty($ignoreVariantId)) {
                $variantQuery->where('id', '!=', $ignoreVariantId);
            }
            if (!empty($ignoreId)) {
                $variantQuery->where('product_id', '!=', $ignoreId);
            }
            $existsInVariants = $variantQuery->exists();

            if ($existsInProducts || $existsInVariants) {
                $isAvailable = false;
                $reason = 'Barcode is already in use.';
            }
        }

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => [
                'available' => $isAvailable,
                'reason' => $reason,
            ],
        ]);
    }

    public function generateSku(Request $request, ProductCreateService $service)
    {
        $sku = $service->generateNextSku();
        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => [
                'sku' => $sku,
                'code' => $sku,
            ],
        ]);
    }

    public function generateBarcode(Request $request, ProductCreateService $service)
    {
        $barcode = $service->generateNextBarcode();
        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => [
                'barcode' => $barcode,
            ],
        ]);
    }

    public function quickSearch(Request $request)
    {
        $rawQuery = trim((string)$request->input('q', $request->input('search', '')));
        $limit = min(max((int)$request->input('limit', 20), 1), 50);

        $warehouseParam = $request->input('warehouse_id') ?? $request->input('outlet_id');
        $warehouseId = ($warehouseParam && $warehouseParam !== 'All' && $warehouseParam !== 'all')
            ? (int)$warehouseParam
            : null;
        $isCompact = $request->boolean('compact_list', false);

        $canViewCost = app(\App\Services\PurchaseAccountingService::class)->canViewCost($request);
        $request->attributes->set('_can_view_cost', $canViewCost);

        $activeProductScope = function ($query) {
            $query->where(function ($q) {
                $q->where('status', 'Active')->orWhere('is_active', true);
            });
        };

        if ($rawQuery === '') {
            $recentIds = Product::tap($activeProductScope)
                ->orderBy('id', 'desc')
                ->limit($limit)
                ->pluck('id')
                ->toArray();

            return response()->json([
                'status' => 'success',
                'data' => $this->loadProductsForQuickSearch($recentIds, $warehouseId, $request, $isCompact),
            ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        }

        $result = (function () use ($rawQuery, $limit, $warehouseId, $request, $isCompact, $activeProductScope) {
            $escapeLike = static fn (string $v): string => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v);
            $escapedRaw = $escapeLike($rawQuery);

            $isNumeric = ctype_digit($rawQuery);
            $intVal = $isNumeric ? (int)$rawQuery : null;
            $padded6 = $isNumeric ? sprintf('%06d', $intVal) : null;
            $unpadded = $isNumeric ? (string)$intVal : null;

            $hasExplicitPrefix = false;
            $extractedNumber = null;
            $extractedPadded = null;
            if (preg_match('/^(?:(PRD|SKU)[-_ ]*)?0*([1-9][0-9]*|[0-9]+)$/i', $rawQuery, $m)) {
                $hasExplicitPrefix = !empty($m[1]);
                $numStr = $m[2] ?? '';
                if ($numStr !== '') {
                    $extractedNumber = (int)$numStr;
                    $extractedPadded = sprintf('%06d', $extractedNumber);
                }
            }

            // 1a. Tier 1a: Direct exact match on code, barcode, sku (product + variant) — highest priority!
            $directExactProductIds = Product::tap($activeProductScope)
                ->where(function ($q) use ($rawQuery) {
                    $q->where('code', $rawQuery)
                      ->orWhere('barcode', $rawQuery)
                      ->orWhere('sku', $rawQuery);
                })
                ->limit(10)
                ->pluck('id')
                ->toArray();

            $directExactVariantProductIds = ProductVariant::where(function ($q) use ($rawQuery) {
                    $q->where('barcode', $rawQuery)
                      ->orWhere('sku', $rawQuery);
                })
                ->whereHas('product', $activeProductScope)
                ->limit(10)
                ->pluck('product_id')
                ->toArray();

            $allIds = array_values(array_unique(array_merge($directExactProductIds, $directExactVariantProductIds)));

            // EARLY EXIT on direct exact barcode/SKU/code match (>= 3 chars)
            if (!empty($allIds) && (mb_strlen($rawQuery) >= 3 || count($allIds) >= $limit)) {
                return $this->loadProductsForQuickSearch(array_slice($allIds, 0, $limit), $warehouseId, $request, $isCompact);
            }

            // 1b. Tier 1b: Normalized/padded code or pure numeric ID exact match (ranked AFTER direct exact matches)
            if ($extractedNumber !== null || $isNumeric) {
                $normExactProductIds = Product::tap($activeProductScope)
                    ->where(function ($q) use ($rawQuery, $isNumeric, $intVal, $padded6, $unpadded, $hasExplicitPrefix, $extractedNumber, $extractedPadded) {
                        $added = false;
                        if ($extractedNumber !== null) {
                            $q->where('code', $extractedPadded)
                              ->orWhere('code', 'PRD-' . $extractedPadded)
                              ->orWhere('code', (string)$extractedNumber)
                              ->orWhere('sku', $extractedPadded)
                              ->orWhere('sku', 'SKU-' . $extractedPadded);
                            if (!$hasExplicitPrefix) {
                                $q->orWhere('id', $extractedNumber);
                            }
                            $added = true;
                        }
                        if ($isNumeric) {
                            $method = $added ? 'orWhere' : 'where';
                            $q->$method('id', $intVal);
                            if ($padded6 && $padded6 !== $rawQuery) {
                                $q->orWhere('code', $padded6)
                                  ->orWhere('code', 'PRD-' . $padded6)
                                  ->orWhere('sku', 'SKU-' . $padded6);
                            }
                            if ($unpadded && $unpadded !== $rawQuery) {
                                $q->orWhere('code', $unpadded);
                            }
                        }
                    })
                    ->limit(10)
                    ->pluck('id')
                    ->toArray();

                $normExactVariantIds = [];
                if ($extractedPadded || ($isNumeric && $padded6)) {
                    $pad = $extractedPadded ?: $padded6;
                    $normExactVariantIds = ProductVariant::where(function ($q) use ($pad) {
                            $q->where('sku', 'SKU-' . $pad)
                              ->orWhere('sku', $pad);
                        })
                        ->whereHas('product', $activeProductScope)
                        ->limit(10)
                        ->pluck('product_id')
                        ->toArray();
                }

                $allIds = array_values(array_unique(array_merge($allIds, $normExactProductIds, $normExactVariantIds)));
            }

            // 2. Prefix match on indexed columns (code, barcode, sku) using B-Tree index
            $prefixProductIds = Product::tap($activeProductScope)
                ->where(function ($q) use ($escapedRaw, $extractedPadded) {
                    $q->where('code', 'like', "{$escapedRaw}%")
                      ->orWhere('sku', 'like', "{$escapedRaw}%")
                      ->orWhere('barcode', 'like', "{$escapedRaw}%");

                    if ($extractedPadded) {
                        $q->orWhere('code', 'like', "PRD-{$extractedPadded}%")
                          ->orWhere('sku', 'like', "SKU-{$extractedPadded}%");
                    }
                })
                ->limit(15)
                ->pluck('id')
                ->toArray();

            $allIds = array_values(array_unique(array_merge($allIds, $prefixProductIds)));
            if (count($allIds) >= $limit) {
                return $this->loadProductsForQuickSearch(array_slice($allIds, 0, $limit), $warehouseId, $request, $isCompact);
            }

            // 3. FULLTEXT match on MariaDB (name, code, sku, barcode, category_name, brand_name)
            $cleanTerms = trim(preg_replace('/[+\-><()~*"@]+/u', ' ', $rawQuery));
            if (mb_strlen($cleanTerms) >= 2) {
                $words = array_filter(explode(' ', $cleanTerms));
                if (!empty($words)) {
                    $booleanMode = implode(' ', array_map(fn($w) => "+{$w}*", $words));
                    try {
                        $fulltextIds = Product::tap($activeProductScope)
                            ->whereRaw(
                                "MATCH(name, code, sku, barcode, category_name, brand_name) AGAINST(? IN BOOLEAN MODE)",
                                [$booleanMode]
                            )
                            ->limit($limit)
                            ->pluck('id')
                            ->toArray();

                        $allIds = array_values(array_unique(array_merge($allIds, $fulltextIds)));
                        if (count($allIds) >= $limit) {
                            return $this->loadProductsForQuickSearch(array_slice($allIds, 0, $limit), $warehouseId, $request, $isCompact);
                        }
                    } catch (\Throwable $e) {
                        // In case MariaDB/SQLite throws on fulltext, fall through safely
                    }
                }
            }

            // 4. Fast B-Tree prefix match on active product names / alternative names and indexed variant columns
            if (empty($allIds)) {
                $namePrefixIds = Product::tap($activeProductScope)
                    ->where('name', 'like', "{$escapedRaw}%")
                    ->limit($limit)
                    ->pluck('id')
                    ->toArray();

                $altNamePrefixIds = Product::tap($activeProductScope)
                    ->where('alternative_name', 'like', "{$escapedRaw}%")
                    ->limit(10)
                    ->pluck('id')
                    ->toArray();

                $variantPrefixIds = \DB::table('product_variants')
                    ->join('products', 'product_variants.product_id', '=', 'products.id')
                    ->whereNull('products.deleted_at')
                    ->whereNull('product_variants.deleted_at')
                    ->where(function ($q) {
                        $q->where('products.status', 'Active')->orWhere('products.is_active', true);
                    })
                    ->where(function ($q) use ($escapedRaw) {
                        $q->where('product_variants.sku', 'like', "{$escapedRaw}%")
                          ->orWhere('product_variants.barcode', 'like', "{$escapedRaw}%")
                          ->orWhere('product_variants.name', 'like', "{$escapedRaw}%");
                    })
                    ->limit(10)
                    ->pluck('product_variants.product_id')
                    ->toArray();

                $allIds = array_values(array_unique(array_merge($allIds, $namePrefixIds, $altNamePrefixIds, $variantPrefixIds)));
                if (count($allIds) >= $limit) {
                    return $this->loadProductsForQuickSearch(array_slice($allIds, 0, $limit), $warehouseId, $request, $isCompact);
                }
            }

            // 5. Multi-token contains search across product fields (handles Myanmar alt_name, "ဓာတ်ဘူး 14965", partial barcode/code)
            $tokens = array_values(array_slice(
                array_filter(preg_split('/\s+/u', $rawQuery, -1, PREG_SPLIT_NO_EMPTY) ?: [], static fn ($t) => $t !== ''),
                0,
                5
            ));
            if (empty($allIds) && !empty($tokens)) {
                $multiTokenProductIds = Product::tap($activeProductScope)
                    ->where(function ($outer) use ($tokens, $escapeLike) {
                        foreach ($tokens as $tok) {
                            $like = '%' . $escapeLike($tok) . '%';
                            $outer->where(function ($q) use ($like) {
                                $q->where('name', 'like', $like)
                                  ->orWhere('alternative_name', 'like', $like)
                                  ->orWhere('code', 'like', $like)
                                  ->orWhere('sku', 'like', $like)
                                  ->orWhere('barcode', 'like', $like);
                            });
                        }
                    })
                    ->limit($limit)
                    ->pluck('id')
                    ->toArray();

                $allIds = array_values(array_unique(array_merge($allIds, $multiTokenProductIds)));
                if (!empty($allIds)) {
                    return $this->loadProductsForQuickSearch(array_slice($allIds, 0, $limit), $warehouseId, $request, $isCompact);
                }
            }

            // 6. Variant contains & cross-product+variant multi-token fallback (handles partial variant barcode "021000" or "Aloe 2026 Blue")
            if (empty($allIds) && !empty($tokens)) {
                if (count($tokens) === 1) {
                    $like = '%' . $escapeLike($tokens[0]) . '%';
                    $variantMatchIds = \DB::table('product_variants')
                        ->whereNull('product_variants.deleted_at')
                        ->where(function ($q) use ($like) {
                            $q->where('product_variants.barcode', 'like', $like)
                              ->orWhere('product_variants.sku', 'like', $like)
                              ->orWhere('product_variants.name', 'like', $like);
                        })
                        ->whereExists(function ($sub) {
                            $sub->select(\DB::raw(1))
                                ->from('products')
                                ->whereColumn('products.id', 'product_variants.product_id')
                                ->whereNull('products.deleted_at')
                                ->where(function ($q) {
                                    $q->where('products.status', 'Active')->orWhere('products.is_active', true);
                                });
                        })
                        ->limit($limit)
                        ->pluck('product_variants.product_id')
                        ->toArray();
                } else {
                    $variantMatchIds = Product::tap($activeProductScope)
                        ->where('has_variants', true)
                        ->where(function ($outer) use ($tokens, $escapeLike) {
                            foreach ($tokens as $tok) {
                                $like = '%' . $escapeLike($tok) . '%';
                                $outer->where(function ($q) use ($like) {
                                    $q->where('products.name', 'like', $like)
                                      ->orWhere('products.alternative_name', 'like', $like)
                                      ->orWhere('products.code', 'like', $like)
                                      ->orWhereExists(function ($sub) use ($like) {
                                          $sub->select(\DB::raw(1))
                                              ->from('product_variants')
                                              ->whereColumn('product_variants.product_id', 'products.id')
                                              ->whereNull('product_variants.deleted_at')
                                              ->where(function ($vq) use ($like) {
                                                  $vq->where('product_variants.barcode', 'like', $like)
                                                     ->orWhere('product_variants.sku', 'like', $like)
                                                     ->orWhere('product_variants.name', 'like', $like);
                                              });
                                      });
                                });
                            }
                        })
                        ->limit($limit)
                        ->pluck('id')
                        ->toArray();
                }

                $allIds = array_values(array_unique(array_merge($allIds, $variantMatchIds)));
            }

            if (empty($allIds)) {
                $variantAttrIds = \DB::table('product_variant_values')
                    ->join('product_variants', 'product_variant_values.product_variant_id', '=', 'product_variants.id')
                    ->join('products', 'product_variants.product_id', '=', 'products.id')
                    ->where(function ($q) {
                        $q->where('products.status', 'Active')->orWhere('products.is_active', true);
                    })
                    ->whereNull('products.deleted_at')
                    ->whereNull('product_variants.deleted_at')
                    ->where(function ($q) use ($escapedRaw) {
                        $q->where('product_variant_values.attribute_value', 'like', "%{$escapedRaw}%")
                          ->orWhere('product_variant_values.attribute_name', 'like', "%{$escapedRaw}%");
                    })
                    ->limit(10)
                    ->pluck('product_variants.product_id')
                    ->toArray();

                $allIds = array_values(array_unique(array_merge($allIds, $variantAttrIds)));
            }

            $targetIds = array_slice($allIds, 0, $limit);
            if (empty($targetIds)) {
                return [];
            }

            return $this->loadProductsForQuickSearch($targetIds, $warehouseId, $request, $isCompact);
        })();

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    protected function loadProductsForQuickSearch(
        array $targetIds,
        ?int $warehouseId,
        ?Request $request = null,
        bool $compact = false
    ): array {
        if (empty($targetIds)) {
            return [];
        }

        $relations = [
            'primaryImage:id,product_id,disk,path,is_primary,sort_order',
            'variants:id,product_id,name,sku,barcode,cost_price,selling_price,retail_prices,wholesale_price,wholesale_prices,is_active,sort_order,image_url',
            'variants.values:id,product_variant_id,attribute_name,attribute_value',
        ];

        if (!$compact) {
            $relations['variants.stockBalances'] = function ($q) use ($warehouseId) {
                $q->select(['id', 'product_variant_id', 'warehouse_id', 'quantity']);
                if ($warehouseId !== null) {
                    $q->where('warehouse_id', $warehouseId);
                }
            };
            $relations['stockBalances'] = function ($q) use ($warehouseId) {
                $q->select(['id', 'product_id', 'warehouse_id', 'product_variant_id', 'quantity']);
                if ($warehouseId !== null) {
                    $q->where('warehouse_id', $warehouseId);
                }
            };
            $relations[] = 'unitLinks:id,product_id,product_variant_id,unit_type,unit_id,unit_name,conversion_rate,is_default,is_active';
        }

        $products = Product::whereIn('id', $targetIds)
            ->with($relations)
            ->get();

        // Preserve order of relevance
        $sorted = $products->sortBy(function ($p) use ($targetIds) {
            $pos = array_search($p->id, $targetIds);
            return $pos === false ? 999 : $pos;
        })->values();

        return \App\Http\Resources\ProductListResource::collection($sorted)->resolve($request ?? request());
    }

    public function findByBarcode(Request $request)
    {
        $code = $request->input('code');
        if (empty($code)) {
            return response()->json(['status' => 'error', 'message' => 'Barcode is required'], 400);
        }

        $isNumeric = ctype_digit($code);
        $intVal = $isNumeric ? (int)$code : null;
        $padded6 = $isNumeric ? sprintf('%06d', $intVal) : null;
        $unpadded = $isNumeric ? (string)$intVal : null;

        $product = Product::with($this->productDetailRelations())
            ->where(function ($q) use ($code, $isNumeric, $intVal, $padded6, $unpadded) {
                $q->where('code', $code)
                  ->orWhere('sku', $code)
                  ->orWhere('barcode', $code);
                if ($isNumeric) {
                    $q->orWhere('id', $intVal);
                    if ($padded6 && $padded6 !== $code) {
                        $q->orWhere('code', $padded6)->orWhere('sku', 'SKU-' . $padded6);
                    }
                    if ($unpadded && $unpadded !== $code) {
                        $q->orWhere('code', $unpadded);
                    }
                }
            })
            ->first();

        if (!$product) {
            $variant = ProductVariant::with([
                'product' => fn ($q) => $q->with($this->productDetailRelations()),
                'stockBalances:id,product_id,product_variant_id,warehouse_id,quantity',
                'stockBalances.warehouse:id,name,is_active',
                'values:id,product_variant_id,variation_attribute_id,variation_value_id,attribute_name,attribute_value',
            ])->where('barcode', $code)->orWhere('sku', $code)->first();
            if ($variant && $variant->product) {
                $this->hydrateProductDetailMetrics($variant->product, $request);
                return response()->json([
                    'status' => 'success',
                    'data' => new ProductResource($variant->product),
                    'variant' => new \App\Http\Resources\ProductVariantResource($variant),
                ]);
            }
            return response()->json(['status' => 'error', 'message' => 'Product not found'], 404);
        }

        $this->hydrateProductDetailMetrics($product, $request);

        return response()->json([
            'status' => 'success',
            'data' => new ProductResource($product),
        ]);
    }

    public function store(StoreProductRequest $request, ProductCreateService $createService)
    {
        $data = $request->validated();

        // Check if request payload is sent as JSON string in multipart
        if ($request->has('payload') && is_string($request->input('payload'))) {
            $decoded = json_decode($request->input('payload'), true);
            if (is_array($decoded)) {
                $data = array_merge($decoded, $data);
            }
        }

        $images = $request->file('images', []);
        if (!is_array($images) && $images) {
            $images = [$images];
        }

        $product = $createService->create($data, $images);
        $this->hydrateProductDetailMetrics($product, $request);

        $this->invalidateProductCaches();

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Product created successfully.',
            'data' => new ProductResource($product),
        ], 201);
    }

    /**
     * Upload and store product image on public disk.
     * Optimized for lightweight local storage on $6 DigitalOcean droplet.
     */
    public function uploadImage(Request $request)
    {
        $validated = $request->validate([
            // Strict 5 MB limit for fast server performance and low-RAM stability.
            'image' => ['required', 'file', 'image', 'mimes:jpeg,png,jpg,webp,gif', 'max:5120'],
            'folder' => ['nullable', 'string', 'in:products,brands,categories,company,users,avatars,settings,payment_methods,payments'],
            'self_avatar' => ['nullable', 'boolean'],
            'replace_url' => ['nullable', 'string', 'max:1000'],
        ], [
            'image.max' => 'Image size must not exceed 5 MB.',
        ]);

        $caller = User::resolveFromRequest($request);
        if (!$caller) {
            return response()->json([
                'status' => 'error',
                'code' => 'UNAUTHENTICATED',
                'message' => 'Unauthenticated session. Please provide a valid Bearer token.',
            ], 401);
        }

        $folder = $validated['folder'] ?? 'products';
        if ($request->boolean('self_avatar')) {
            $folder = 'avatars';
        }

        if ($folder !== 'avatars' && !$caller->isSuperAdmin()) {
            $folderPermissions = match ($folder) {
                'products' => ['products.create', 'products.update'],
                'brands' => ['brands.create', 'brands.update'],
                'categories' => ['product_categories.create', 'product_categories.update', 'sub_categories.create', 'sub_categories.update'],
                'company', 'settings' => ['general_settings.update'],
                'users' => ['users.create', 'users.update'],
                'payment_methods', 'payments' => ['payment_methods.create', 'payment_methods.update'],
                default => [],
            };
            $authorized = false;
            foreach ($folderPermissions as $perm) {
                if ($caller->hasPermission($perm)) {
                    $authorized = true;
                    break;
                }
            }
            if (!$authorized) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Access Denied: You do not have permission to upload images to '{$folder}'.",
                ], 403);
            }
        }

        $file = $request->file('image');

        // Store file in storage/app/public/{folder}
        $path = $file->store($folder, 'public');

        // Generate full reachable URL
        $baseHost = $request->getSchemeAndHttpHost() ?: config('app.url');
        $url = rtrim($baseHost, '/') . '/storage/' . ltrim($path, '/');

        // If replacing an earlier unsaved draft upload (and no DB record references it), clean it up immediately.
        $replaceUrl = trim((string)($validated['replace_url'] ?? ''));
        if ($replaceUrl !== '' && $replaceUrl !== $url) {
            app(\App\Services\ImageCleanupService::class)->deleteIfUnreferenced($replaceUrl);
        }

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Image uploaded successfully.',
            'data' => [
                'path' => $path,
                'url' => $url,
                'file_name' => $file->getClientOriginalName(),
                'size_bytes' => $file->getSize(),
                'size_kb' => round($file->getSize() / 1024, 1),
            ],
        ], 200);
    }

    public function show(Request $request, $id)
    {
        $product = Product::with($this->productDetailRelations())->find($id);

        if (!$product) {
            return response()->json(['status' => 'error', 'message' => 'Product not found'], 404);
        }

        $this->hydrateProductDetailMetrics($product, $request);

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => new ProductResource($product),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    public function update(Request $request, $id, ProductCreateService $updateService)
    {
        $product = Product::find($id);

        if (!$product) {
            return response()->json(['success' => false, 'status' => 'error', 'message' => 'Product not found'], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:3', 'max:150'],
            'code' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('products', 'code')->ignore($id)],
            'sku' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($id)],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:100'],
            'barcode_symbology' => ['nullable', 'string', 'max:50'],
            'alternative_name' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', 'exists:product_categories,id'],
            'category_name' => ['nullable', 'string', 'max:255'],
            'sub_category_id' => ['nullable', 'integer'],
            'sub_category_name' => ['nullable', 'string', 'max:255'],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'brand_name' => ['nullable', 'string', 'max:255'],
            'supplier_id' => ['nullable', 'integer'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'base_unit_id' => ['nullable', 'integer', 'exists:product_units,id'],
            'unit_name' => ['nullable', 'string', 'max:100'],
            'purchase_unit_id' => ['nullable', 'integer'],
            'purchase_unit' => ['nullable', 'string', 'max:100'],
            'sale_unit_id' => ['nullable', 'integer'],
            'sale_unit' => ['nullable', 'string', 'max:100'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'selling_price' => ['nullable', 'numeric', 'min:0'],
            'retail_price' => ['nullable', 'numeric', 'min:0'],
            'retail_prices' => ['nullable', 'array'],
            'retail_prices.*' => ['numeric', 'min:0'],
            'selling_prices' => ['nullable', 'array'],
            'selling_prices.*' => ['numeric', 'min:0'],
            'wholesale_price' => ['nullable', 'numeric', 'min:0'],
            'wholesale_prices' => ['nullable', 'array'],
            'wholesale_prices.*' => ['numeric', 'min:0'],
            'stock_quantity' => ['nullable', 'numeric', 'min:0'],
            'alert_quantity' => ['nullable', 'numeric', 'min:0'],
            'stock_alert' => ['nullable', 'numeric', 'min:0'],
            'has_variants' => ['nullable', 'boolean'],
            'variants' => ['nullable', 'array'],
            'variants.*.id' => ['nullable', 'integer'],
            'variants.*.name' => ['required_with:variants', 'string', 'max:255'],
            'variants.*.sku' => ['nullable', 'string', 'max:100'],
            'variants.*.barcode' => ['nullable', 'string', 'max:100'],
            'variants.*.cost_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.selling_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.retail_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.retail_prices' => ['nullable', 'array'],
            'variants.*.retail_prices.*' => ['numeric', 'min:0'],
            'variants.*.selling_prices' => ['nullable', 'array'],
            'variants.*.selling_prices.*' => ['numeric', 'min:0'],
            'variants.*.wholesale_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.wholesale_prices' => ['nullable', 'array'],
            'variants.*.wholesale_prices.*' => ['numeric', 'min:0'],
            'variants.*.values' => ['nullable', 'array'],
            'variants.*.attribute_values' => ['nullable', 'array'],
            'variants.*.is_active' => ['nullable', 'boolean'],
            'variants.*.image_url' => ['nullable', 'string'],
            'unit_links' => ['nullable', 'array'],
            'unit_links.*.product_variant_id' => ['nullable', 'integer'],
            'unit_links.*.variant_sku' => ['nullable', 'string', 'max:100'],
            'unit_links.*.unit_type' => ['required_with:unit_links', 'string', 'in:purchase,sale'],
            'unit_links.*.unit_id' => ['nullable', 'integer', 'min:1'],
            'unit_links.*.unit_name' => ['required_with:unit_links', 'string', 'max:100'],
            'unit_links.*.conversion_rate' => ['required_with:unit_links', 'numeric', 'gt:0'],
            'unit_links.*.is_default' => ['nullable', 'boolean'],
            'unit_links.*.is_active' => ['nullable', 'boolean'],
            'opening_stocks' => ['nullable', 'array'],
            'opening_stocks.*.warehouse_id' => ['nullable', 'integer'],
            'opening_stocks.*.variant_sku' => ['nullable', 'string', 'max:100'],
            'opening_stocks.*.quantity' => ['required_with:opening_stocks', 'numeric', 'min:0'],
            'opening_stocks.*.unit_type' => ['nullable', 'string'],
            'opening_stocks.*.unit_id' => ['nullable', 'integer'],
            'opening_stocks.*.unit_name' => ['nullable', 'string', 'max:100'],
            'image_url' => ['nullable', 'string'],
            'images' => ['nullable', 'array', 'max:5'],
            'images.*' => ['nullable'],
            'description' => ['nullable', 'string', 'max:2000'],
            'note' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', 'string', 'in:Active,Inactive'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $canViewCost = app(\App\Services\PurchaseAccountingService::class)->canViewCost($request);
        if (!$canViewCost) {
            unset($validated['cost_price'], $validated['purchase_price']);
            if (!empty($validated['variants']) && is_array($validated['variants'])) {
                foreach ($validated['variants'] as $vIdx => $vRow) {
                    if (is_array($vRow)) {
                        unset($validated['variants'][$vIdx]['cost_price'], $validated['variants'][$vIdx]['purchase_price']);
                    }
                }
            }
        }

        $updated = $updateService->update($product, $validated);
        $this->hydrateProductDetailMetrics($updated, $request);

        $this->invalidateProductCaches();

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Product updated successfully',
            'data' => new ProductResource($updated),
        ]);
    }

    public function toggleStatus(Request $request, $id)
    {
        $product = Product::find($id);

        if (!$product) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Product not found',
            ], 404);
        }

        $newStatus = ($product->status === 'Active' || $product->is_active) ? 'Inactive' : 'Active';
        $product->status = $newStatus;
        $product->is_active = ($newStatus === 'Active');
        $product->save();

        $this->invalidateProductCaches();

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => "Product marked as {$newStatus}",
            'data' => [
                'id' => $product->id,
                'status' => $newStatus,
                'is_active' => $product->is_active,
            ],
        ]);
    }

    public function destroy($id)
    {
        $product = Product::withCount([
            'saleItems',
            'purchaseItems',
            'stockAdjustmentItems',
            'stockTransferItems',
            'inventoryBatches',
        ])->find($id);

        if (!$product) {
            return response()->json(['success' => false, 'status' => 'error', 'message' => 'Product not found'], 404);
        }

        // 🔒 Senior Accountant Safeguard: Protect inventory capital, in-transit goods, and audit trails
        $stockQty = max(
            (float)($product->stock_quantity ?? 0),
            (float)\App\Models\StockBalance::where('product_id', $product->id)->sum('quantity')
        );
        $totalDependencies = (int)$product->total_dependencies;
        $hasInTransit = \App\Models\StockTransferItem::where('product_id', $product->id)
            ->whereHas('transfer', fn ($q) => $q->whereIn('status', ['Sent', 'In Transit']))
            ->exists();

        if ($stockQty > 0.0001 || $totalDependencies > 0 || $hasInTransit) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Product cannot be deleted because it has active inventory on hand, in-transit stock, or is linked to historical sales/purchases/adjustments/transfers. Internal accounting controls require preserving inventory ledger history. Please deactivate the product instead.',
                'data' => [
                    'stock_quantity' => $stockQty,
                    'total_dependencies' => $totalDependencies,
                    'has_in_transit' => $hasInTransit,
                ],
            ], 422);
        }

        $oldImageCandidates = [];
        if (!empty($product->image_url)) {
            $oldImageCandidates[] = (string) $product->image_url;
        }
        foreach ($product->images()->pluck('path') as $imgPath) {
            if (!empty($imgPath)) {
                $oldImageCandidates[] = (string) $imgPath;
            }
        }
        foreach ($product->variants()->pluck('image_url') as $varImgUrl) {
            if (!empty($varImgUrl)) {
                $oldImageCandidates[] = (string) $varImgUrl;
            }
        }

        $product->images()->delete();
        $product->delete();

        if (!empty($oldImageCandidates)) {
            app(\App\Services\ImageCleanupService::class)->deleteManyIfUnreferenced($oldImageCandidates);
        }

        $this->invalidateProductCaches();

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Product deleted successfully',
        ]);
    }

    /**
     * Keep Details/Edit complete while selecting only columns consumed by the
     * resources. Variant stock balances are hydrated in memory from the single
     * product-level `stockBalances` query to eliminate duplicate SQL queries.
     */
    private function productDetailRelations(): array
    {
        return [
            'variants:id,product_id,name,sku,barcode,cost_price,selling_price,retail_prices,wholesale_price,wholesale_prices,is_active,sort_order,image_url',
            'variants.values:id,product_variant_id,variation_attribute_id,variation_value_id,attribute_name,attribute_value',
            'images:id,product_id,disk,path,original_name,is_primary,sort_order',
            'unitLinks:id,product_id,product_variant_id,unit_type,unit_id,unit_name,conversion_rate,is_default,is_active',
            'stockBalances:id,product_id,product_variant_id,warehouse_id,quantity',
            'stockBalances.warehouse:id,name,is_active',
        ];
    }

    /**
     * Hydrate variant stockBalances in memory (avoiding N+1/duplicate queries)
     * and attach authoritative FIFO inventory valuation metrics (RBAC-gated).
     */
    private function hydrateProductDetailMetrics(Product $product, Request $request): void
    {
        $canViewCost = app(\App\Services\PurchaseAccountingService::class)->canViewCost($request);
        $request->attributes->set('_can_view_cost', $canViewCost);

        $allBalances = $product->relationLoaded('stockBalances')
            ? $product->stockBalances
            : collect();

        if ($product->relationLoaded('variants') && $product->variants->isNotEmpty()) {
            $byVariant = $allBalances->groupBy(fn ($sb) => $sb->product_variant_id ? (int)$sb->product_variant_id : 0);
            foreach ($product->variants as $variant) {
                $variant->setRelation('stockBalances', $byVariant->get((int)$variant->id, collect())->values());
            }
        }

        if (!$canViewCost) {
            $product->setAttribute('_inventory_cost_value', null);
            $product->setAttribute('_average_unit_cost', null);
            $product->setAttribute('_valuation_method', null);
            return;
        }

        // Single covering-index aggregate on inventory_batches (idx_ib_status_prod_var_rem)
        $fifoByVariant = [];
        $hasFifoBatches = false;
        try {
            $batchRows = DB::table('inventory_batches')
                ->where('status', 'active')
                ->where('product_id', $product->id)
                ->where('remaining_quantity', '>', 0)
                ->selectRaw('product_variant_id, COALESCE(SUM(remaining_quantity), 0) as fifo_qty, COALESCE(SUM(remaining_quantity * unit_cost), 0) as fifo_val')
                ->groupBy('product_variant_id')
                ->get();

            foreach ($batchRows as $row) {
                $vKey = $row->product_variant_id !== null ? (int)$row->product_variant_id : 0;
                $fQty = (float)$row->fifo_qty;
                $fVal = (float)$row->fifo_val;
                if ($fQty > 0.0001) {
                    $hasFifoBatches = true;
                    $fifoByVariant[$vKey] = [
                        'qty' => $fQty,
                        'val' => $fVal,
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Gracefully fall back to standard cost if inventory_batches is unavailable
        }

        $totalQty = 0.0;
        $totalValue = 0.0;
        $usedFifo = false;

        if ($product->has_variants && $product->relationLoaded('variants') && $product->variants->isNotEmpty()) {
            foreach ($product->variants as $variant) {
                $vId = (int)$variant->id;
                $vQty = (float)$variant->stockBalances->sum('quantity');
                $vStdCost = (float)($variant->cost_price ?: $product->cost_price ?: $product->purchase_price ?: 0.0);

                if (isset($fifoByVariant[$vId]) && abs($fifoByVariant[$vId]['qty'] - $vQty) <= 0.01) {
                    $vVal = (float)$fifoByVariant[$vId]['val'];
                    $vAvgCost = $vQty > 0.0001 ? ($vVal / $vQty) : $vStdCost;
                    $usedFifo = true;
                } else {
                    $vVal = max(0.0, $vQty) * $vStdCost;
                    $vAvgCost = $vStdCost;
                }

                $variant->setAttribute('_inventory_cost_value', round($vVal, 2));
                $variant->setAttribute('_fifo_unit_cost', round($vAvgCost, 4));
                $totalQty += $vQty;
                $totalValue += $vVal;
            }
        } else {
            $totalQty = $product->relationLoaded('stockBalances')
                ? (float)$allBalances->sum('quantity')
                : (float)$product->stock_quantity;
            $stdCost = (float)($product->cost_price ?: $product->purchase_price ?: 0.0);

            if (isset($fifoByVariant[0]) && abs($fifoByVariant[0]['qty'] - $totalQty) <= 0.01) {
                $totalValue = (float)$fifoByVariant[0]['val'];
                $usedFifo = true;
            } else {
                $totalValue = max(0.0, $totalQty) * $stdCost;
            }
        }

        $fallbackUnitCost = (float)($product->cost_price ?: $product->purchase_price ?: 0.0);
        $avgUnitCost = $totalQty > 0.0001 ? ($totalValue / $totalQty) : $fallbackUnitCost;

        $product->setAttribute('_inventory_cost_value', round($totalValue, 2));
        $product->setAttribute('_average_unit_cost', round($avgUnitCost, 4));
        $product->setAttribute('_valuation_method', ($hasFifoBatches && $usedFifo) ? 'fifo' : 'standard_cost');
    }

    /**
     * Shared accounting-accurate product filter pipeline used identically by
     * ProductController::index(), ProductController::export(), and ProductExcelController.
     * Supports multi-token wildcard-safe search, category/brand/sub-category aliases,
     * status, product type (has_variants), and server-side stock_status evaluation.
     */
    public function applyProductListFilters($query, Request $request, ?int $warehouseId = null): void
    {
        if ($request->filled('search')) {
            $rawSearch = trim((string) $request->input('search'));
            $tokens = array_values(array_slice(
                array_unique(array_filter(preg_split('/\s+/u', $rawSearch) ?: [], static fn ($t) => $t !== '')),
                0,
                6
            ));

            foreach ($tokens as $token) {
                $escaped = addcslashes($token, '\\%_');
                $like = "%{$escaped}%";
                $prefixLike = "{$escaped}%";
                $isAsciiOnly = (bool) preg_match('/^[\x20-\x7E]+$/', $token);
                $isNumeric = is_numeric($token);
                $intVal = $isNumeric ? (int) $token : null;
                $padded6 = ($isNumeric && $intVal !== null && $intVal >= 0) ? sprintf('%06d', $intVal) : null;

                $extractedNumber = null;
                $extractedPadded = null;
                if ($isAsciiOnly && preg_match('/^(?:(PRD|SKU)[-_ ]*)?0*([1-9][0-9]*|[0-9]+)$/i', $token, $m)) {
                    $numStr = $m[2] ?? '';
                    if ($numStr !== '') {
                        $extractedNumber = (int) $numStr;
                        $extractedPadded = sprintf('%06d', $extractedNumber);
                    }
                }

                $query->where(function ($q) use (
                    $token,
                    $like,
                    $prefixLike,
                    $isAsciiOnly,
                    $isNumeric,
                    $intVal,
                    $padded6,
                    $extractedNumber,
                    $extractedPadded
                ) {
                    $q->where('products.name', 'like', $like)
                        ->orWhere('products.alternative_name', 'like', $like);

                    if (!$isNumeric) {
                        $q->orWhere('products.brand_name', 'like', $like)
                            ->orWhere('products.category_name', 'like', $like)
                            ->orWhere('products.sub_category_name', 'like', $like);
                    }

                    if ($isAsciiOnly) {
                        $q->orWhere('products.code', $token)
                            ->orWhere('products.sku', $token)
                            ->orWhere('products.barcode', $token)
                            ->orWhere('products.code', 'like', $prefixLike)
                            ->orWhere('products.sku', 'like', $prefixLike)
                            ->orWhere('products.barcode', 'like', $prefixLike);

                        if ($extractedNumber !== null && $extractedPadded !== null) {
                            $q->orWhere('products.id', $extractedNumber)
                                ->orWhere('products.code', $extractedPadded)
                                ->orWhere('products.code', 'PRD-' . $extractedPadded)
                                ->orWhere('products.sku', $extractedPadded)
                                ->orWhere('products.sku', 'SKU-' . $extractedPadded);
                        }

                        if ($isNumeric && $intVal !== null && $padded6 !== null) {
                            $q->orWhere('products.id', $intVal)
                                ->orWhere('products.code', $padded6)
                                ->orWhere('products.code', 'PRD-' . $padded6)
                                ->orWhere('products.sku', 'SKU-' . $padded6);
                        }
                    }

                    // Variant SKU, barcode, name, or attribute value match (no 50-row truncation)
                    $q->orWhereExists(function ($sub) use ($token, $like, $prefixLike, $isAsciiOnly) {
                        $sub->select(DB::raw(1))
                            ->from('product_variants as pv')
                            ->whereColumn('pv.product_id', 'products.id')
                            ->whereNull('pv.deleted_at')
                            ->where(function ($vq) use ($token, $like, $prefixLike, $isAsciiOnly) {
                                $vq->where('pv.name', 'like', $like)
                                    ->orWhereExists(function ($attrSub) use ($like) {
                                        $attrSub->select(DB::raw(1))
                                            ->from('product_variant_values as pvv')
                                            ->whereColumn('pvv.product_variant_id', 'pv.id')
                                            ->where('pvv.attribute_value', 'like', $like);
                                    });
                                if ($isAsciiOnly) {
                                    $vq->orWhere('pv.sku', $token)
                                        ->orWhere('pv.barcode', $token)
                                        ->orWhere('pv.sku', 'like', $prefixLike)
                                        ->orWhere('pv.barcode', 'like', $prefixLike);
                                }
                            });
                    });
                });
            }
        }

        $category = trim((string) ($request->input('category') ?? $request->input('category_name') ?? ''));
        if ($category !== '' && strcasecmp($category, 'All') !== 0) {
            $query->where('products.category_name', $category);
        }

        $categoryId = trim((string) $request->input('category_id', ''));
        if ($categoryId !== '' && strcasecmp($categoryId, 'All') !== 0 && is_numeric($categoryId)) {
            $query->where('products.category_id', (int) $categoryId);
        }

        $subCategory = trim((string) ($request->input('sub_category') ?? $request->input('sub_category_name') ?? ''));
        if ($subCategory !== '' && strcasecmp($subCategory, 'All') !== 0) {
            $query->where('products.sub_category_name', $subCategory);
        }

        $subCategoryId = trim((string) $request->input('sub_category_id', ''));
        if ($subCategoryId !== '' && strcasecmp($subCategoryId, 'All') !== 0 && is_numeric($subCategoryId)) {
            $query->where('products.sub_category_id', (int) $subCategoryId);
        }

        $brand = trim((string) ($request->input('brand') ?? $request->input('brand_name') ?? ''));
        if ($brand !== '' && strcasecmp($brand, 'All') !== 0) {
            $query->where('products.brand_name', $brand);
        }

        $brandId = trim((string) $request->input('brand_id', ''));
        if ($brandId !== '' && strcasecmp($brandId, 'All') !== 0 && is_numeric($brandId)) {
            $query->where('products.brand_id', (int) $brandId);
        }

        $status = trim((string) $request->input('status', ''));
        if ($status !== '' && strcasecmp($status, 'All') !== 0) {
            if (strcasecmp($status, 'Inactive') === 0) {
                $query->where(function ($q) {
                    $q->where('products.status', 'Inactive')
                        ->orWhere('products.is_active', false);
                });
            } elseif (strcasecmp($status, 'Active') === 0) {
                $query->where(function ($q) {
                    $q->where('products.status', 'Active')
                        ->orWhere(function ($q2) {
                            $q2->whereNull('products.status')->where('products.is_active', true);
                        });
                })->where('products.is_active', true);
            } else {
                $query->where('products.status', $status);
            }
        }

        if ($request->has('has_variants') && trim((string) $request->input('has_variants', '')) !== '' && strcasecmp((string) $request->input('has_variants'), 'All') !== 0) {
            $query->where('products.has_variants', $request->boolean('has_variants'));
        } elseif ($request->filled('product_type')) {
            $pt = strtolower(trim((string) $request->input('product_type')));
            if (in_array($pt, ['variation', 'variable'], true)) {
                $query->where('products.has_variants', true);
            } elseif (in_array($pt, ['single', 'single product'], true)) {
                $query->where('products.has_variants', false);
            }
        }

        $rawStockStatus = strtolower(trim((string) $request->input('stock_status', '')));
        if ($rawStockStatus !== '' && $rawStockStatus !== 'all') {
            $normStockStatus = str_replace([' ', '-'], '_', $rawStockStatus);
            $alertExpr = 'COALESCE(NULLIF(products.alert_quantity, 0), NULLIF(products.stock_alert, 0), NULLIF(products.low_qty, 0), 10)';

            if ($warehouseId !== null) {
                $stockExpr = 'COALESCE((SELECT SUM(sb.quantity) FROM stock_balances sb WHERE sb.product_id = products.id AND sb.warehouse_id = ?), 0)';
                if ($normStockStatus === 'out_of_stock') {
                    $query->whereRaw("{$stockExpr} <= 0", [$warehouseId]);
                } elseif (in_array($normStockStatus, ['low_stock', 'low_stock_only'], true)) {
                    $query->whereRaw("{$stockExpr} > 0 AND {$stockExpr} <= {$alertExpr}", [$warehouseId, $warehouseId]);
                } elseif ($normStockStatus === 'in_stock') {
                    $query->whereRaw("{$stockExpr} > {$alertExpr}", [$warehouseId]);
                } elseif ($normStockStatus === 'low_or_out') {
                    $query->whereRaw("{$stockExpr} <= {$alertExpr}", [$warehouseId]);
                }
            } else {
                $stockExpr = 'COALESCE(products.stock_quantity, 0)';
                if ($normStockStatus === 'out_of_stock') {
                    $query->whereRaw("{$stockExpr} <= 0");
                } elseif (in_array($normStockStatus, ['low_stock', 'low_stock_only'], true)) {
                    $query->whereRaw("{$stockExpr} > 0 AND {$stockExpr} <= {$alertExpr}");
                } elseif ($normStockStatus === 'in_stock') {
                    $query->whereRaw("{$stockExpr} > {$alertExpr}");
                } elseif ($normStockStatus === 'low_or_out') {
                    $query->whereRaw("{$stockExpr} <= {$alertExpr}");
                }
            }
        }
    }

    public function downloadTemplate(Request $request)
    {
        $requestedFormat = strtolower(trim((string) $request->input('format', 'csv')));
        if ($requestedFormat !== '' && $requestedFormat !== 'csv') {
            return response()->json([
                'status' => 'error',
                'message' => StrictUtf8CsvParser::FORMAT_ERROR_MESSAGE,
            ], 422);
        }

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="product_import_template_utf8.csv"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
        ];

        $columns = [
            'Product Type', 'Product Code', 'Product Name', 'Alternative Name (မြန်မာ)',
            'Category', 'Brand', 'Base Unit', 'Purchase Unit', 'Sale Unit', 'Purchase Unit Links', 'Sale Unit Links',
            'Product Cost', 'Retail Price', 'Wholesale Price', 'Stock Alert',
            'Variation Name', 'Variation Type', 'Variation Code', 'Stock Qty', 'Status',
        ];

        $sampleRows = [
            ['Single', '10001', 'Classic Cheeseburger Deluxe', 'ချိစ်ဘာဂါ (Classic)', 'Main Dishes', 'Burger Club', 'Plate', 'Plate', 'Plate', '', 'Box:10, Plate:1', '4500', '8500', '7500', '10', '', '', '10001', '50', 'Active'],
            ['Single', '10002', 'Spicy Seafood Fried Rice', 'ပင်လယ်စာ ထမင်းကြော်စပ်စပ်', 'Rice Dishes', 'Chef Special', 'Plate', 'Plate', 'Plate', '', 'Plate:1', '3500', '7000', '6000', '15', '', '', '10002', '40', 'Active'],
            ['Variation', '10408', 'Premium Cotton Polo T-Shirt', 'ပိုလိုတီရှပ်', 'Apparel', 'Polo Classic', 'Piece', 'Box', 'Piece', 'Box:24, Piece:1', 'Box:24, Pack:6, Piece:1', '5000', '12000', '10000', '10', 'Color', 'Red', '1040801', '20', 'Active'],
            ['Variation', '10408', 'Premium Cotton Polo T-Shirt', 'ပိုလိုတီရှပ်', 'Apparel', 'Polo Classic', 'Piece', 'Box', 'Piece', 'Box:24, Piece:1', 'Box:24, Pack:6, Piece:1', '5000', '12000', '10000', '10', 'Color', 'Blue', '1040802', '25', 'Active'],
            ['Variation', '10408', 'Premium Cotton Polo T-Shirt', 'ပိုလိုတီရှပ်', 'Apparel', 'Polo Classic', 'Piece', 'Box', 'Piece', 'Box:24, Piece:1', 'Box:24, Pack:6, Piece:1', '5000', '12000', '10000', '10', 'Color', 'Black', '1040803', '30', 'Active'],
        ];

        $callback = function () use ($columns, $sampleRows) {
            $file = fopen('php://output', 'w');
            // Write UTF-8 BOM (\xEF\xBB\xBF) for Excel CSV UTF-8 (Comma delimited)
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, $columns, ',', '"', '');
            foreach ($sampleRows as $row) {
                fputcsv($file, $row, ',', '"', '');
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function export(Request $request)
    {
        $requestedFormat = strtolower(trim((string) $request->input('format', 'csv')));
        if ($requestedFormat !== '' && $requestedFormat !== 'csv') {
            return response()->json([
                'status' => 'error',
                'message' => StrictUtf8CsvParser::FORMAT_ERROR_MESSAGE,
            ], 422);
        }

        $accounting = app(\App\Services\PurchaseAccountingService::class);
        $allowedOutlets = $accounting->extractAllowedOutletIds($request);
        $rawWarehouseId = $request->input('warehouse_id') ?? $request->input('outlet_id');
        $filterWarehouseId = ($rawWarehouseId !== null && $rawWarehouseId !== '' && strcasecmp((string) $rawWarehouseId, 'All') !== 0)
            ? (int) $rawWarehouseId
            : null;

        if ($filterWarehouseId !== null) {
            $accounting->assertOutletAccess($request, $filterWarehouseId, null);
        } elseif (!empty($allowedOutlets) && in_array(-1, $allowedOutlets, true)) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized outlet access.'], 403);
        }

        $effectiveWarehouseIds = $filterWarehouseId !== null
            ? [$filterWarehouseId]
            : (!empty($allowedOutlets) ? $allowedOutlets : null);

        $query = DB::table('products')
            ->whereNull('products.deleted_at')
            ->select([
                'products.id',
                'products.code',
                'products.sku',
                'products.name',
                'products.alternative_name',
                'products.category_name',
                'products.brand_name',
                'products.unit_name',
                'products.purchase_unit',
                'products.sale_unit',
                'products.cost_price',
                'products.purchase_price',
                'products.retail_price',
                'products.selling_price',
                'products.retail_prices',
                'products.wholesale_price',
                'products.wholesale_prices',
                'products.stock_alert',
                'products.alert_quantity',
                'products.low_qty',
                'products.stock_quantity',
                'products.has_variants',
                'products.status',
                'products.is_active',
            ]);

        $this->applyProductListFilters($query, $request, $filterWarehouseId);

        $columns = [
            'Product Type', 'Product Code', 'Product Name', 'Alternative Name (မြန်မာ)',
            'Category', 'Brand', 'Base Unit', 'Purchase Unit', 'Sale Unit', 'Purchase Unit Links', 'Sale Unit Links',
            'Product Cost', 'Retail Price', 'Wholesale Price', 'Stock Alert',
            'Variation Name', 'Variation Type', 'Variation Code', 'Stock Qty', 'Status',
        ];

        $formatNum = static function ($num): string {
            $floatVal = round((float) $num, 4);
            if ($floatVal == (int) $floatVal) {
                return (string) (int) $floatVal;
            }
            return rtrim(rtrim(number_format($floatVal, 4, '.', ''), '0'), '.');
        };

        $formatPrimaryPrice = static function ($rawPrices, $defaultVal = 0) use ($formatNum): string {
            $single = (float) $defaultVal;
            if ($single > 0) {
                return $formatNum($single);
            }
            $prices = is_string($rawPrices) ? json_decode($rawPrices, true) : $rawPrices;
            if (is_array($prices) && !empty($prices)) {
                foreach ($prices as $p) {
                    $val = (float) $p;
                    if ($val > 0) {
                        return $formatNum($val);
                    }
                }
            }
            return '0';
        };

        @set_time_limit(300);

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="products_export_' . date('Ymd_His') . '.csv"',
            'Pragma' => 'no-cache',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
            'X-Accel-Buffering' => 'no',
        ];

        $canViewCost = $accounting->canViewCost($request);

        $callback = function () use (
            $query,
            $columns,
            $formatNum,
            $formatPrimaryPrice,
            $canViewCost,
            $effectiveWarehouseIds
        ) {
            $file = fopen('php://output', 'w');
            // Write UTF-8 BOM (\xEF\xBB\xBF) for Excel CSV UTF-8 (Comma delimited)
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, $columns, ',', '"', '');

            // Blazing-fast keyset chunkById(500) using raw DB::table queries (zero Eloquent hydration)
            $query->orderBy('products.id', 'asc')->chunkById(500, function ($products) use (
                $file,
                $formatNum,
                $formatPrimaryPrice,
                $canViewCost,
                $effectiveWarehouseIds
            ) {
                $productIds = [];
                $variantProductIds = [];
                foreach ($products as $p) {
                    $pid = (int) $p->id;
                    $productIds[] = $pid;
                    if ((bool) $p->has_variants) {
                        $variantProductIds[] = $pid;
                    }
                }
                if (empty($productIds)) {
                    return;
                }

                // Batch-fetch active unit links for this 500-product chunk
                $unitLinkRows = DB::table('product_unit_links')
                    ->whereIn('product_id', $productIds)
                    ->where('is_active', true)
                    ->select(['product_id', 'unit_type', 'unit_name', 'conversion_rate'])
                    ->orderBy('id', 'asc')
                    ->get();
                $purchLinksByProd = [];
                $saleLinksByProd = [];
                foreach ($unitLinkRows as $ul) {
                    $pid = (int) $ul->product_id;
                    $entry = trim((string) $ul->unit_name) . ':' . $formatNum($ul->conversion_rate);
                    if ($ul->unit_type === 'purchase') {
                        $purchLinksByProd[$pid][] = $entry;
                    } elseif ($ul->unit_type === 'sale') {
                        $saleLinksByProd[$pid][] = $entry;
                    }
                }

                // Batch-fetch variants, attribute values, and variant stock for variable products in chunk
                $variantsByProd = [];
                $attrByVariant = [];
                $variantStockMap = [];
                if (!empty($variantProductIds)) {
                    $variantRows = DB::table('product_variants')
                        ->whereIn('product_id', $variantProductIds)
                        ->whereNull('deleted_at')
                        ->select([
                            'id', 'product_id', 'name', 'sku', 'barcode',
                            'cost_price', 'selling_price', 'retail_prices',
                            'wholesale_price', 'wholesale_prices', 'is_active', 'sort_order',
                        ])
                        ->orderBy('sort_order', 'asc')
                        ->orderBy('id', 'asc')
                        ->get();

                    $variantIds = [];
                    foreach ($variantRows as $v) {
                        $variantsByProd[(int) $v->product_id][] = $v;
                        $variantIds[] = (int) $v->id;
                    }

                    if (!empty($variantIds)) {
                        $valRows = DB::table('product_variant_values')
                            ->whereIn('product_variant_id', $variantIds)
                            ->select(['product_variant_id', 'attribute_name', 'attribute_value'])
                            ->orderBy('id', 'asc')
                            ->get();
                        foreach ($valRows as $vr) {
                            $attrByVariant[(int) $vr->product_variant_id][] = $vr;
                        }

                        $vStockQ = DB::table('stock_balances')
                            ->whereIn('product_variant_id', $variantIds);
                        if ($effectiveWarehouseIds !== null) {
                            $vStockQ->whereIn('warehouse_id', $effectiveWarehouseIds);
                        }
                        $variantStockMap = $vStockQ
                            ->selectRaw('product_variant_id, COALESCE(SUM(quantity), 0) as total_qty')
                            ->groupBy('product_variant_id')
                            ->pluck('total_qty', 'product_variant_id')
                            ->toArray();
                    }
                }

                // Batch-fetch single-product warehouse-scoped stock when outlet filter or RBAC scope applies
                $singleStockMap = [];
                if ($effectiveWarehouseIds !== null) {
                    $singleStockMap = DB::table('stock_balances')
                        ->whereIn('product_id', $productIds)
                        ->where(function ($q) {
                            $q->whereNull('product_variant_id')->orWhere('product_variant_id', 0);
                        })
                        ->whereIn('warehouse_id', $effectiveWarehouseIds)
                        ->selectRaw('product_id, COALESCE(SUM(quantity), 0) as total_qty')
                        ->groupBy('product_id')
                        ->pluck('total_qty', 'product_id')
                        ->toArray();
                }

                foreach ($products as $product) {
                    $pid = (int) $product->id;
                    $baseUnit = trim((string) ($product->unit_name ?: 'Piece'));
                    $purchUnit = trim((string) ($product->purchase_unit ?: $baseUnit));
                    $saleUnit = trim((string) ($product->sale_unit ?: $baseUnit));

                    $purchLinks = isset($purchLinksByProd[$pid]) ? implode(', ', $purchLinksByProd[$pid]) : '';
                    $saleLinks = isset($saleLinksByProd[$pid]) ? implode(', ', $saleLinksByProd[$pid]) : '';

                    $alertVal = (float) ($product->alert_quantity ?: ($product->stock_alert ?: ($product->low_qty ?: 10)));
                    $alertStr = $formatNum($alertVal);
                    $category = trim((string) ($product->category_name ?: 'General'));
                    $brand = trim((string) ($product->brand_name ?: 'Generic'));
                    $status = trim((string) ($product->status ?: ($product->is_active ? 'Active' : 'Inactive')));
                    $pCodeFormatted = StrictUtf8CsvParser::formatBarcodeForExcel($product->code ?: $product->sku);
                    $pNameSafe = StrictUtf8CsvParser::sanitizeExportCell($product->name);
                    $altNameSafe = StrictUtf8CsvParser::sanitizeExportCell($product->alternative_name ?? '');
                    $catSafe = StrictUtf8CsvParser::sanitizeExportCell($category);
                    $brandSafe = StrictUtf8CsvParser::sanitizeExportCell($brand);
                    $baseUnitSafe = StrictUtf8CsvParser::sanitizeExportCell($baseUnit);
                    $purchUnitSafe = StrictUtf8CsvParser::sanitizeExportCell($purchUnit);
                    $saleUnitSafe = StrictUtf8CsvParser::sanitizeExportCell($saleUnit);
                    $purchLinksSafe = StrictUtf8CsvParser::sanitizeExportCell($purchLinks);
                    $saleLinksSafe = StrictUtf8CsvParser::sanitizeExportCell($saleLinks);

                    $pVariants = $variantsByProd[$pid] ?? [];
                    if ((bool) $product->has_variants && !empty($pVariants)) {
                        foreach ($pVariants as $variant) {
                            $vid = (int) $variant->id;
                            $vCost = (float) ($variant->cost_price ?: ($product->cost_price ?: $product->purchase_price));
                            $vCostStr = $canViewCost ? $formatNum($vCost) : '';

                            $vRetailStr = $formatPrimaryPrice(
                                $variant->retail_prices,
                                $variant->selling_price ?: ($product->retail_price ?: $product->selling_price)
                            );
                            $vWholesaleStr = $formatPrimaryPrice(
                                $variant->wholesale_prices,
                                $variant->wholesale_price ?: $product->wholesale_price
                            );

                            $varName = 'Variation';
                            $varType = trim((string) ($variant->name ?: 'Standard'));
                            if (!empty($attrByVariant[$vid])) {
                                $aNames = [];
                                $aVals = [];
                                foreach ($attrByVariant[$vid] as $av) {
                                    $an = trim((string) $av->attribute_name);
                                    $aval = trim((string) $av->attribute_value);
                                    if ($an !== '' && !in_array($an, $aNames, true)) {
                                        $aNames[] = $an;
                                    }
                                    if ($aval !== '') {
                                        $aVals[] = $aval;
                                    }
                                }
                                if (!empty($aNames)) {
                                    $varName = implode(' / ', $aNames);
                                }
                                if (!empty($aVals)) {
                                    $varType = implode(' - ', $aVals);
                                }
                            }

                            $vCode = $variant->sku ?: ($variant->barcode ?: $product->code);
                            $vActualStock = (float) ($variantStockMap[$vid] ?? 0.0);
                            $vStockStr = $formatNum($vActualStock);
                            $vCodeFormatted = StrictUtf8CsvParser::formatBarcodeForExcel($vCode);

                            fputcsv($file, [
                                'Variation',
                                $pCodeFormatted,
                                $pNameSafe,
                                $altNameSafe,
                                $catSafe,
                                $brandSafe,
                                $baseUnitSafe,
                                $purchUnitSafe,
                                $saleUnitSafe,
                                $purchLinksSafe,
                                $saleLinksSafe,
                                $vCostStr,
                                $vRetailStr,
                                $vWholesaleStr,
                                $alertStr,
                                StrictUtf8CsvParser::sanitizeExportCell($varName),
                                StrictUtf8CsvParser::sanitizeExportCell($varType),
                                $vCodeFormatted,
                                $vStockStr,
                                ((bool) $variant->is_active && strcasecmp($status, 'Inactive') !== 0) ? 'Active' : 'Inactive',
                            ], ',', '"', '');
                        }
                    } else {
                        $pCost = (float) ($product->cost_price ?: $product->purchase_price);
                        $pCostStr = $canViewCost ? $formatNum($pCost) : '';
                        $pRetailStr = $formatPrimaryPrice(
                            $product->retail_prices,
                            $product->retail_price ?: $product->selling_price
                        );
                        $pWholesaleStr = $formatPrimaryPrice(
                            $product->wholesale_prices,
                            $product->wholesale_price
                        );
                        $pStockQty = $effectiveWarehouseIds !== null
                            ? (float) ($singleStockMap[$pid] ?? 0.0)
                            : (float) $product->stock_quantity;
                        $pStockStr = $formatNum($pStockQty);

                        fputcsv($file, [
                            'Single',
                            $pCodeFormatted,
                            $pNameSafe,
                            $altNameSafe,
                            $catSafe,
                            $brandSafe,
                            $baseUnitSafe,
                            $purchUnitSafe,
                            $saleUnitSafe,
                            $purchLinksSafe,
                            $saleLinksSafe,
                            $pCostStr,
                            $pRetailStr,
                            $pWholesaleStr,
                            $alertStr,
                            '',
                            '',
                            $pCodeFormatted,
                            $pStockStr,
                            $status,
                        ], ',', '"', '');
                    }
                }
                flush();
            }, 'products.id', 'id');

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function bulkImport(Request $request, ProductCreateService $createService)
    {
        $items    = $request->input('products', []);
        $strategy = $request->input('duplicate_strategy', 'update');

        if (empty($items) || !is_array($items)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'No products provided for import',
            ], 400);
        }

        $cleanBarcode = static function ($val) {
            $val = trim((string) $val);
            if (str_starts_with($val, '="') && str_ends_with($val, '"')) {
                return substr($val, 2, -1);
            }
            if (str_starts_with($val, '=')) {
                return trim(ltrim($val, '='), '"\'');
            }
            return $val;
        };

        $accounting = app(\App\Services\PurchaseAccountingService::class);
        $canViewCost = $accounting->canViewCost($request);
        $allowedOutlets = $accounting->extractAllowedOutletIds($request);
        if (!empty($allowedOutlets) && in_array(-1, $allowedOutlets, true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized outlet access.',
            ], 403);
        }

        // Pre-validate every item before touching the DB (strict All-or-Nothing atomicity)
        $validationErrors = [];
        foreach ($items as $idx => $item) {
            $rowNo = $idx + 1;
            $code = $cleanBarcode($item['code'] ?? '');
            $name = trim((string) ($item['name'] ?? ''));
            if ($code === '') {
                $validationErrors[] = [
                    'row' => $rowNo,
                    'code' => '(Blank)',
                    'field' => 'Product Code',
                    'message' => "Row {$rowNo}: Product Code is required.",
                ];
            }
            if ($name === '') {
                $validationErrors[] = [
                    'row' => $rowNo,
                    'code' => $code ?: '(Blank)',
                    'field' => 'Product Name',
                    'message' => "Row {$rowNo}: Product Name is required.",
                ];
            }
            if (!empty($item['warehouse_id'])) {
                $accounting->assertOutletAccess($request, (int) $item['warehouse_id'], null);
            }
            if (!empty($item['opening_stocks']) && is_array($item['opening_stocks'])) {
                foreach ($item['opening_stocks'] as $osEntry) {
                    if (!empty($osEntry['warehouse_id'])) {
                        $accounting->assertOutletAccess($request, (int) $osEntry['warehouse_id'], null);
                    }
                }
            }
            if ($code !== '') {
                $trashed = Product::onlyTrashed()
                    ->where(function ($q) use ($code) {
                        $q->where('code', $code)->orWhere('sku', $code);
                    })
                    ->first();
                if ($trashed && !in_array($strategy, ['skip', 'auto_code'], true)) {
                    $validationErrors[] = [
                        'row' => $rowNo,
                        'code' => $code,
                        'field' => 'Product Code',
                        'message' => "Product code '{$code}' belongs to a deleted (archived) product and cannot be overwritten via bulk import. Use skip or auto_code strategy, or restore the product first.",
                    ];
                }
            }
        }

        if (!empty($validationErrors)) {
            return response()->json([
                'status' => 'error',
                'message' => $validationErrors[0]['message'],
                'error_count' => count($validationErrors),
                'errors' => $validationErrors,
            ], 422);
        }

        $imported = 0;
        $updated  = 0;
        $skipped  = 0;

        DB::transaction(function () use (
            $items,
            $strategy,
            $cleanBarcode,
            $canViewCost,
            $allowedOutlets,
            $createService,
            &$imported,
            &$updated,
            &$skipped
        ) {
            foreach ($items as $item) {
                $code = $cleanBarcode($item['code'] ?? '');
                if (empty($item['warehouse_id']) && !empty($allowedOutlets)) {
                    $item['warehouse_id'] = (int) $allowedOutlets[0];
                }
                if (!empty($item['opening_stocks']) && is_array($item['opening_stocks'])) {
                    foreach ($item['opening_stocks'] as &$osEntry) {
                        if (empty($osEntry['warehouse_id']) && !empty($allowedOutlets)) {
                            $osEntry['warehouse_id'] = (int) $allowedOutlets[0];
                        }
                    }
                    unset($osEntry);
                }

                $item['code'] = $code;
                if (!empty($item['sku'])) {
                    $item['sku'] = $cleanBarcode($item['sku']);
                }
                if (!empty($item['barcode'])) {
                    $item['barcode'] = $cleanBarcode($item['barcode']);
                }
                if (!empty($item['variants']) && is_array($item['variants'])) {
                    foreach ($item['variants'] as &$v) {
                        if (!empty($v['sku'])) $v['sku'] = $cleanBarcode($v['sku']);
                        if (!empty($v['barcode'])) $v['barcode'] = $cleanBarcode($v['barcode']);
                        if (!$canViewCost) {
                            unset($v['cost_price'], $v['purchase_price']);
                        }
                    }
                    unset($v);
                }

                if (!$canViewCost) {
                    unset($item['cost_price'], $item['purchase_price']);
                }

                $existing = Product::withTrashed()
                    ->where(function ($q) use ($code) {
                        $q->where('code', $code)->orWhere('sku', $code);
                    })
                    ->first();

                if ($existing && $existing->trashed()) {
                    if ($strategy === 'skip') {
                        $skipped++;
                        continue;
                    }
                    $item['code'] = $createService->generateNextSku();
                    $item['sku'] = $item['code'];
                    $createService->create($item);
                    $imported++;
                    continue;
                }

                if ($existing) {
                    if ($strategy === 'skip') {
                        $skipped++;
                        continue;
                    }
                    if ($strategy === 'auto_code') {
                        $item['code'] = $createService->generateNextSku();
                        $item['sku'] = $item['code'];
                        $createService->create($item);
                        $imported++;
                        continue;
                    }
                    if (!$canViewCost) {
                        $item['cost_price'] = (float) $existing->cost_price;
                        $item['purchase_price'] = (float) $existing->purchase_price;
                    }
                    $createService->update($existing, $item);
                    $updated++;
                } else {
                    $createService->create($item);
                    $imported++;
                }
            }
        });

        $this->invalidateProductCaches();

        return response()->json([
            'status'  => 'success',
            'message' => "Bulk import completed. Imported: {$imported}, Updated: {$updated}, Skipped: {$skipped}",
            'summary' => [
                'imported' => $imported,
                'updated'  => $updated,
                'skipped'  => $skipped,
            ],
        ]);
    }
}
