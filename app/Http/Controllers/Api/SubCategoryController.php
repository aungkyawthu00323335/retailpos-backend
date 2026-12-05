<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesMasterList;
use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\SubCategory;
use App\Models\ProductCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SubCategoryController extends Controller
{
    use PaginatesMasterList;
    use ValidatesUniqueMasterName;

    private const ALLOWED_SORTS = ['id', 'name', 'parent_category_name', 'status', 'created_at'];
    /**
     * Shared query builder joining aggregated product counts in one pass
     * instead of correlated Eloquent withCount subqueries.
     */
    private function buildListingQuery()
    {
        $productCountsSub = DB::table('products')
            ->select('sub_category_id', DB::raw('COUNT(*) as cnt'))
            ->whereNull('deleted_at')
            ->whereNotNull('sub_category_id')
            ->groupBy('sub_category_id');

        return DB::table('sub_categories as sc')
            ->leftJoinSub($productCountsSub, 'pc', function ($join) {
                $join->on('pc.sub_category_id', '=', 'sc.id');
            })
            ->select([
                'sc.id',
                'sc.parent_category_id',
                'sc.parent_category_name',
                'sc.name',
                'sc.description',
                'sc.status',
                'sc.created_at',
                DB::raw('COALESCE(pc.cnt, 0) as products_count'),
            ]);
    }

    /**
     * Normalize integer types cleanly for JSON serialization.
     */
    private function formatListingRows($rows): array
    {
        return $rows->map(function ($row) {
            return [
                'id' => (int) $row->id,
                'parent_category_id' => $row->parent_category_id !== null ? (int) $row->parent_category_id : null,
                'parent_category_name' => $row->parent_category_name ?? 'General',
                'name' => $row->name,
                'description' => $row->description ?? '',
                'status' => $row->status ?? 'Active',
                'products_count' => (int) $row->products_count,
                'created_at' => $row->created_at,
            ];
        })->all();
    }

    /**
     * Display a listing of sub categories (optionally scoped by /{category}/subcategories route param — BUG-029).
     */
    public function index(Request $request, $category = null)
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';
        $categoryFilter = $category ?? $request->route('category') ?? $request->input('parent_category_id');
        $hasCategoryParam = $categoryFilter !== null && trim((string)$categoryFilter) !== '' && strtolower(trim((string)$categoryFilter)) !== 'all';

        if ($request->boolean('compact')) {
            $compactQuery = DB::table('sub_categories as sc')
                ->select(['sc.id', 'sc.parent_category_id', 'sc.parent_category_name', 'sc.name', 'sc.status']);
            if ($hasCategoryParam) {
                $catRaw = trim((string) $categoryFilter);
                if (is_numeric($catRaw)) {
                    $compactQuery->where('sc.parent_category_id', (int) $catRaw);
                } else {
                    $compactQuery->where('sc.parent_category_name', $catRaw);
                }
            }
            if ($request->filled('parent_category') && strcasecmp(trim((string) $request->input('parent_category')), 'All') !== 0) {
                $compactQuery->where('sc.parent_category_name', trim((string) $request->input('parent_category')));
            }
            if ($request->filled('search')) {
                $this->applyMasterTokenSearch($compactQuery, (string) $request->input('search'), ['sc.name', 'sc.parent_category_name', 'sc.description']);
            }
            $this->applyMasterStatusFilter($compactQuery, $request->input('status'), 'sc.status');

            return response()->json([
                'status' => 'success',
                'data' => $compactQuery->orderBy('sc.id', 'desc')->get(),
            ])->header('Cache-Control', $noStoreHeader);
        }

        $sortBy = (string) $request->input('sort_by', 'id');
        if ($sortBy === 'parent') {
            $sortBy = 'parent_category_name';
        } elseif ($sortBy === 'products') {
            $sortBy = 'products_count';
        }
        if (!in_array($sortBy, [...self::ALLOWED_SORTS, 'products_count'], true)) {
            $sortBy = 'id';
        }
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';

        $applyFilters = function ($query) use ($request, $hasCategoryParam, $categoryFilter): void {
            if ($hasCategoryParam) {
                $catRaw = trim((string) $categoryFilter);
                if (is_numeric($catRaw)) {
                    $query->where('sc.parent_category_id', (int) $catRaw);
                } else {
                    $query->where('sc.parent_category_name', $catRaw);
                }
            }

            if ($request->filled('search')) {
                $this->applyMasterTokenSearch(
                    $query,
                    (string) $request->input('search'),
                    ['sc.name', 'sc.parent_category_name', 'sc.description']
                );
            }

            if ($request->filled('parent_category') && strcasecmp(trim((string) $request->input('parent_category')), 'All') !== 0) {
                $parentRaw = trim((string) $request->input('parent_category'));
                if (is_numeric($parentRaw)) {
                    $query->where('sc.parent_category_id', (int) $parentRaw);
                } else {
                    $query->where('sc.parent_category_name', $parentRaw);
                }
            }

            $this->applyMasterStatusFilter($query, $request->input('status'), 'sc.status');
        };

        $isAll = $request->boolean('all') || $request->input('per_page') === 'all';
        $wantsPagination = !$isAll && ($request->has('per_page') || $request->has('page') || $request->has('cursor'));

        if ($wantsPagination) {
            $result = $this->executeMasterListPagination(
                $request,
                function (bool $withSelect) use ($sortBy) {
                    if ($withSelect && $sortBy === 'products_count') {
                        return $this->buildListingQuery();
                    }
                    $q = DB::table('sub_categories as sc');
                    return $withSelect
                        ? $q->select([
                            'sc.id',
                            'sc.parent_category_id',
                            'sc.parent_category_name',
                            'sc.name',
                            'sc.description',
                            'sc.status',
                            'sc.created_at',
                        ])
                        : $q;
                },
                $applyFilters,
                'sc',
                $sortBy,
                $sortOrder,
                self::ALLOWED_SORTS
            );

            $pageRows = $result['rows'];
            if ($sortBy !== 'products_count' && $pageRows->isNotEmpty()) {
                $pageIds = $pageRows->pluck('id')->all();
                $counts = DB::table('products')
                    ->selectRaw('sub_category_id, COUNT(*) as products_count')
                    ->whereNull('deleted_at')
                    ->whereIn('sub_category_id', $pageIds)
                    ->groupBy('sub_category_id')
                    ->pluck('products_count', 'sub_category_id');
                foreach ($pageRows as $row) {
                    $row->products_count = (int) ($counts[$row->id] ?? 0);
                }
            }

            return response()->json([
                'status' => 'success',
                'data' => $this->formatListingRows($pageRows),
                'total' => $result['total'],
                'pagination' => $result['pagination'],
            ])->header('Cache-Control', $noStoreHeader);
        }

        $hasFilters = $hasCategoryParam ||
            $request->filled('search') ||
            ($request->filled('parent_category') && $request->input('parent_category') !== 'All') ||
            ($request->filled('status') && $request->input('status') !== 'All') ||
            $request->filled('sort_by');

        if (!$hasFilters) {
            $items = $this->formatListingRows(
                $this->buildListingQuery()
                    ->orderByDesc('sc.id')
                    ->get()
            );

            return response()->json([
                'status' => 'success',
                'data' => $items,
            ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        }

        $query = $this->buildListingQuery();
        $applyFilters($query);

        if (in_array($sortBy, self::ALLOWED_SORTS, true)) {
            $query->orderBy("sc.{$sortBy}", $sortOrder);
            if ($sortBy !== 'id') {
                $query->orderBy('sc.id', $sortOrder);
            }
        } elseif ($sortBy === 'products_count') {
            $query->orderBy('products_count', $sortOrder)->orderByDesc('sc.id');
        } else {
            $query->orderByDesc('sc.id');
        }

        $items = $this->formatListingRows($query->get());

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ])->header('Cache-Control', $noStoreHeader);
    }

    /**
     * Toggle the status of the specified sub category.
     */
    public function toggleStatus($id)
    {
        $subCategory = SubCategory::find($id);
        if (!$subCategory) {
            return response()->json(['status' => 'error', 'message' => 'Sub category not found'], 404);
        }

        $subCategory->status = ($subCategory->status === 'Active') ? 'Inactive' : 'Active';
        $subCategory->save();

        Cache::forget('api_sub_categories_list');

        return response()->json([
            'status' => 'success',
            'message' => 'Sub category status toggled successfully',
            'data' => $subCategory,
        ]);
    }

    /**
     * Store a newly created sub category.
     */
    public function store(Request $request)
    {
        if ($request->has('name')) {
            $request->merge([
                'name' => $this->normalizeMasterName((string) $request->input('name')),
            ]);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'parent_category_name' => 'required|string|max:255',
            'parent_category_id' => 'nullable|integer',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if ($dup = $this->ensureUniqueMasterName('sub_categories', $validated['name'], 'Sub category')) {
            return $dup;
        }

        $parentName = $this->normalizeMasterName($validated['parent_category_name']);
        $parentId = $validated['parent_category_id'] ?? null;
        if ($parentId !== null) {
            $parentModel = ProductCategory::find((int) $parentId);
            if ($parentModel) {
                $parentName = $parentModel->name;
            }
        } else {
            $parentModel = ProductCategory::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($parentName, 'UTF-8')])->first();
            if ($parentModel) {
                $parentId = $parentModel->id;
                $parentName = $parentModel->name;
            }
        }

        $subCategory = SubCategory::create([
            'name' => $validated['name'],
            'parent_category_name' => $parentName,
            'parent_category_id' => $parentId,
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'Active',
        ]);
        $subCategory->setAttribute('products_count', 0);

        Cache::forget('api_sub_categories_list');

        return response()->json([
            'status' => 'success',
            'message' => 'Sub category created successfully',
            'data' => $subCategory,
        ], 201);
    }

    /**
     * Display the specified sub category.
     */
    public function show($id)
    {
        $subCategory = SubCategory::withCount('products')->find($id);

        if (!$subCategory) {
            return response()->json(['status' => 'error', 'message' => 'Sub category not found'], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $subCategory,
        ]);
    }

    /**
     * Update the specified sub category.
     */
    public function update(Request $request, $id)
    {
        $subCategory = SubCategory::find($id);

        if (!$subCategory) {
            return response()->json(['status' => 'error', 'message' => 'Sub category not found'], 404);
        }

        if ($request->has('name')) {
            $request->merge([
                'name' => $this->normalizeMasterName((string) $request->input('name')),
            ]);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'parent_category_name' => 'sometimes|required|string|max:255',
            'parent_category_id' => 'nullable|integer',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if (array_key_exists('name', $validated)) {
            if ($dup = $this->ensureUniqueMasterName('sub_categories', $validated['name'], 'Sub category', (int) $subCategory->id)) {
                return $dup;
            }
        }
        if (array_key_exists('parent_category_name', $validated)) {
            $validated['parent_category_name'] = $this->normalizeMasterName($validated['parent_category_name']);
            if (empty($validated['parent_category_id'])) {
                $parentModel = ProductCategory::whereRaw(
                    'LOWER(TRIM(name)) = ?',
                    [mb_strtolower($validated['parent_category_name'], 'UTF-8')]
                )->first();
                if ($parentModel) {
                    $validated['parent_category_id'] = $parentModel->id;
                    $validated['parent_category_name'] = $parentModel->name;
                }
            }
        } elseif (!empty($validated['parent_category_id'])) {
            $parentModel = ProductCategory::find((int) $validated['parent_category_id']);
            if ($parentModel) {
                $validated['parent_category_name'] = $parentModel->name;
            }
        }

        $oldName = $subCategory->name;
        $subCategory->update($validated);
        if (array_key_exists('name', $validated) && $oldName !== $subCategory->name) {
            DB::table('products')
                ->where('sub_category_id', $subCategory->id)
                ->update(['sub_category_name' => $subCategory->name]);
        }
        $subCategory->loadCount('products');

        Cache::forget('api_sub_categories_list');

        return response()->json([
            'status' => 'success',
            'message' => 'Sub category updated successfully',
            'data' => $subCategory,
        ]);
    }

    /**
     * Remove the specified sub category.
     */
    public function destroy($id)
    {
        $subCategory = SubCategory::withCount('products')->find($id);

        if (!$subCategory) {
            return response()->json(['status' => 'error', 'message' => 'Sub category not found'], 404);
        }

        if ($subCategory->products_count > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot delete sub category '{$subCategory->name}' because it contains {$subCategory->products_count} active product(s). Please reassign or delete these products first to preserve accounting and inventory integrity.",
            ], 422);
        }

        $subCategory->delete();

        Cache::forget('api_sub_categories_list');

        return response()->json([
            'status' => 'success',
            'message' => 'Sub category deleted successfully',
        ]);
    }
}
