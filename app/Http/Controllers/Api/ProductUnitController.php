<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesMasterList;
use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\ProductUnit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ProductUnitController extends Controller
{
    use PaginatesMasterList;
    use ValidatesUniqueMasterName;

    private const CACHE_KEY = 'api_product_units_list';
    private const CACHE_TTL_SECONDS = 300;
    private const ALLOWED_SORTS = ['id', 'name', 'status', 'created_at'];

    public function index(Request $request)
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';

        if ($request->boolean('compact')) {
            $compactQuery = DB::table('product_units')
                ->select(['id', 'name', 'status']);

            if ($request->filled('search')) {
                $this->applyMasterTokenSearch($compactQuery, (string) $request->input('search'), ['name', 'description']);
            }
            $this->applyMasterStatusFilter($compactQuery, $request->input('status'), 'status');

            return response()->json([
                'status' => 'success',
                'data' => $compactQuery->orderBy('id', 'desc')->get(),
            ])->header('Cache-Control', $noStoreHeader);
        }

        $hasSearch = $request->filled('search');
        $hasStatus = $request->filled('status') && strcasecmp(trim((string) $request->input('status')), 'All') !== 0;
        $sortBy = (string) $request->input('sort_by', 'id');
        if ($sortBy === 'products') {
            $sortBy = 'products_count';
        }
        if (!in_array($sortBy, [...self::ALLOWED_SORTS, 'products_count'], true)) {
            $sortBy = 'id';
        }
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';

        $applyFilters = function ($query) use ($request, $hasSearch, $hasStatus): void {
            if ($hasSearch) {
                $this->applyMasterTokenSearch($query, (string) $request->input('search'), ['pu.name', 'pu.description']);
            }

            if ($hasStatus) {
                $this->applyMasterStatusFilter($query, $request->input('status'), 'pu.status');
            }
        };

        $isAll = $request->boolean('all') || $request->input('per_page') === 'all';
        $wantsPagination = !$isAll && ($request->has('per_page') || $request->has('page') || $request->has('cursor'));

        if ($wantsPagination) {
            $result = $this->executeMasterListPagination(
                $request,
                function (bool $withSelect) use ($sortBy) {
                    if ($withSelect && $sortBy === 'products_count') {
                        return $this->buildListingQuery(false);
                    }
                    $q = DB::table('product_units as pu');
                    return $withSelect
                        ? $q->select([
                            'pu.id',
                            'pu.name',
                            'pu.description',
                            'pu.status',
                            'pu.created_at',
                            'pu.updated_at',
                        ])
                        : $q;
                },
                $applyFilters,
                'pu',
                $sortBy,
                $sortOrder,
                self::ALLOWED_SORTS
            );

            $pageRows = $result['rows'];
            if ($sortBy !== 'products_count' && $pageRows->isNotEmpty()) {
                $pageIds = $pageRows->pluck('id')->all();

                $productCounts = DB::table('products')
                    ->selectRaw('base_unit_id, COUNT(*) as cnt')
                    ->whereNull('deleted_at')
                    ->whereIn('base_unit_id', $pageIds)
                    ->groupBy('base_unit_id')
                    ->pluck('cnt', 'base_unit_id');

                $saleCounts = DB::table('sale_units')
                    ->selectRaw('base_unit_id, COUNT(*) as cnt')
                    ->whereIn('base_unit_id', $pageIds)
                    ->groupBy('base_unit_id')
                    ->pluck('cnt', 'base_unit_id');

                $purchaseCounts = DB::table('purchase_units')
                    ->selectRaw('base_unit_id, COUNT(*) as cnt')
                    ->whereIn('base_unit_id', $pageIds)
                    ->groupBy('base_unit_id')
                    ->pluck('cnt', 'base_unit_id');

                foreach ($pageRows as $row) {
                    $row->products_count = (int) ($productCounts[$row->id] ?? 0);
                    $row->sale_units_count = (int) ($saleCounts[$row->id] ?? 0);
                    $row->purchase_units_count = (int) ($purchaseCounts[$row->id] ?? 0);
                }
            }

            return response()->json([
                'status' => 'success',
                'data' => $this->formatListingRows($pageRows),
                'total' => $result['total'],
                'pagination' => $result['pagination'],
            ])->header('Cache-Control', $noStoreHeader);
        }

        if (!$hasSearch && !$hasStatus && $sortBy === 'id' && $sortOrder === 'desc') {
            $units = $this->formatListingRows(
                $this->buildListingQuery()->get()
            );

            return response()->json([
                'status' => 'success',
                'data' => $units,
            ])->header('Cache-Control', $noStoreHeader);
        }

        $query = $this->buildListingQuery(false);
        $applyFilters($query);

        if (in_array($sortBy, self::ALLOWED_SORTS, true)) {
            $query->orderBy("pu.{$sortBy}", $sortOrder);
            if ($sortBy !== 'id') {
                $query->orderBy("pu.id", $sortOrder);
            }
        } else {
            $query->orderBy('products_count', $sortOrder)->orderByDesc('pu.id');
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->formatListingRows($query->get()),
        ])->header('Cache-Control', $noStoreHeader);
    }

    private function buildListingQuery(bool $defaultOrder = true)
    {
        $productCountsSub = DB::table('products')
            ->selectRaw('base_unit_id, COUNT(*) as products_count')
            ->whereNull('deleted_at')
            ->whereNotNull('base_unit_id')
            ->groupBy('base_unit_id');

        $saleUnitCountsSub = DB::table('sale_units')
            ->selectRaw('base_unit_id, COUNT(*) as sale_units_count')
            ->whereNotNull('base_unit_id')
            ->groupBy('base_unit_id');

        $purchaseUnitCountsSub = DB::table('purchase_units')
            ->selectRaw('base_unit_id, COUNT(*) as purchase_units_count')
            ->whereNotNull('base_unit_id')
            ->groupBy('base_unit_id');

        $q = DB::table('product_units as pu')
            ->leftJoinSub($productCountsSub, 'p_counts', function ($join) {
                $join->on('pu.id', '=', 'p_counts.base_unit_id');
            })
            ->leftJoinSub($saleUnitCountsSub, 'su_counts', function ($join) {
                $join->on('pu.id', '=', 'su_counts.base_unit_id');
            })
            ->leftJoinSub($purchaseUnitCountsSub, 'pu_counts', function ($join) {
                $join->on('pu.id', '=', 'pu_counts.base_unit_id');
            })
            ->select([
                'pu.id',
                'pu.name',
                'pu.description',
                'pu.status',
                'pu.created_at',
                'pu.updated_at',
                DB::raw('COALESCE(p_counts.products_count, 0) as products_count'),
                DB::raw('COALESCE(su_counts.sale_units_count, 0) as sale_units_count'),
                DB::raw('COALESCE(pu_counts.purchase_units_count, 0) as purchase_units_count'),
            ]);

        return $defaultOrder ? $q->orderByDesc('pu.id') : $q;
    }

    private function formatListingRows($rows): array
    {
        return collect($rows)->map(static function ($row) {
            return [
                'id' => (int) $row->id,
                'name' => $row->name,
                'description' => $row->description,
                'status' => $row->status,
                'products_count' => (int) ($row->products_count ?? 0),
                'sale_units_count' => (int) ($row->sale_units_count ?? 0),
                'purchase_units_count' => (int) ($row->purchase_units_count ?? 0),
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ];
        })->all();
    }

    private function clearListCache(bool $clearLinkedUnits = false): void
    {
        Cache::forget(self::CACHE_KEY);
        if ($clearLinkedUnits) {
            Cache::forget('api_sale_units_list');
            Cache::forget('api_purchase_units_list');
        }
    }

    public function store(Request $request)
    {
        if ($request->has('name')) {
            $request->merge([
                'name' => $this->normalizeMasterName((string) $request->input('name')),
            ]);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if ($dup = $this->ensureUniqueMasterName('product_units', $validated['name'], 'Base unit')) {
            return $dup;
        }

        $unit = ProductUnit::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'Active',
        ]);
        $unit->setAttribute('products_count', 0);
        $unit->setAttribute('sale_units_count', 0);
        $unit->setAttribute('purchase_units_count', 0);

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Base unit created successfully',
            'data' => $unit,
        ], 201);
    }

    public function show($id)
    {
        $unit = ProductUnit::withCount(['products', 'saleUnits', 'purchaseUnits'])->find($id);

        if (!$unit) {
            return response()->json([
                'status' => 'error',
                'message' => 'Base unit not found',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $unit,
        ]);
    }

    public function update(Request $request, $id)
    {
        $unit = ProductUnit::find($id);

        if (!$unit) {
            return response()->json([
                'status' => 'error',
                'message' => 'Base unit not found',
            ], 404);
        }

        if ($request->has('name')) {
            $request->merge([
                'name' => $this->normalizeMasterName((string) $request->input('name')),
            ]);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if (array_key_exists('name', $validated)) {
            if ($dup = $this->ensureUniqueMasterName('product_units', $validated['name'], 'Base unit', (int) $unit->id)) {
                return $dup;
            }
        }

        $oldName = $unit->name;
        DB::transaction(function () use ($unit, $validated, $oldName): void {
            $unit->update($validated);
            if (array_key_exists('name', $validated) && $oldName !== $unit->name) {
                DB::table('sale_units')->where('base_unit_id', $unit->id)->update(['base_unit_name' => $unit->name]);
                DB::table('purchase_units')->where('base_unit_id', $unit->id)->update(['base_unit_name' => $unit->name]);
                DB::table('products')->where('base_unit_id', $unit->id)->update(['unit_name' => $unit->name]);
                DB::table('product_unit_links')
                    ->where('unit_id', $unit->id)
                    ->where('unit_name', $oldName)
                    ->update(['unit_name' => $unit->name]);
            }
        });
        $unit->loadCount(['products', 'saleUnits', 'purchaseUnits']);

        $this->clearListCache(true);

        return response()->json([
            'status' => 'success',
            'message' => 'Base unit updated successfully',
            'data' => $unit,
        ]);
    }

    public function toggleStatus($id)
    {
        $unit = ProductUnit::find($id);

        if (!$unit) {
            return response()->json([
                'status' => 'error',
                'message' => 'Base unit not found',
            ], 404);
        }

        $nextStatus = strtolower($unit->status) === 'active' ? 'Inactive' : 'Active';
        $unit->status = $nextStatus;
        $unit->save();

        $this->clearListCache(true);

        return response()->json([
            'status' => 'success',
            'message' => "Base unit status updated to {$nextStatus}",
            'data' => $unit,
        ]);
    }

    public function destroy($id)
    {
        $unit = ProductUnit::find($id);

        if (!$unit) {
            return response()->json([
                'status' => 'error',
                'message' => 'Base unit not found',
            ], 404);
        }

        // Senior Accountant & Business Analyst Safeguard:
        // Check active dependencies before allowing deletion.
        $productsCount = $unit->products()->count();
        $saleUnitsCount = $unit->saleUnits()->count();
        $purchaseUnitsCount = $unit->purchaseUnits()->count();

        if ($productsCount > 0 || $saleUnitsCount > 0 || $purchaseUnitsCount > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot delete base unit '{$unit->name}'. It is currently linked to {$productsCount} product(s), {$saleUnitsCount} sale unit(s), and {$purchaseUnitsCount} purchase unit(s). Please reassign or remove these dependencies first to preserve inventory audit trails and valuation ledgers.",
                'products_count' => $productsCount,
                'sale_units_count' => $saleUnitsCount,
                'purchase_units_count' => $purchaseUnitsCount,
            ], 422);
        }

        $unit->delete();

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Base unit deleted successfully',
        ]);
    }
}
