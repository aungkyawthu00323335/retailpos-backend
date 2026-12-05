<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesMasterList;
use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\ProductCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ProductCategoryController extends Controller
{
    use PaginatesMasterList;
    use ValidatesUniqueMasterName;

    private const CACHE_KEY = 'api_product_categories_list';
    private const CACHE_TTL_SECONDS = 300;
    private const ALLOWED_SORTS = ['id', 'name', 'status', 'created_at'];

    public function index(Request $request)
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';

        if ($request->boolean('compact')) {
            $compactQuery = DB::table('product_categories')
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
                $this->applyMasterTokenSearch($query, (string) $request->input('search'), ['pc.name', 'pc.description']);
            }
            if ($hasStatus) {
                $this->applyMasterStatusFilter($query, $request->input('status'), 'pc.status');
            }
        };

        $isAll = $request->boolean('all') || $request->input('per_page') === 'all';
        $wantsPagination = !$isAll && ($request->has('per_page') || $request->has('page') || $request->has('cursor'));

        if ($wantsPagination) {
            $result = $this->executeMasterListPagination(
                $request,
                function (bool $withSelect) use ($sortBy) {
                    if ($withSelect && $sortBy === 'products_count') {
                        return $this->buildListingQuery()->reorder();
                    }
                    $q = DB::table('product_categories as pc');
                    return $withSelect
                        ? $q->select(['pc.id', 'pc.name', 'pc.description', 'pc.status', 'pc.created_at', 'pc.updated_at'])
                        : $q;
                },
                $applyFilters,
                'pc',
                $sortBy,
                $sortOrder,
                self::ALLOWED_SORTS
            );

            $pageRows = $result['rows'];
            if ($sortBy !== 'products_count' && $pageRows->isNotEmpty()) {
                $pageIds = $pageRows->pluck('id')->all();
                $counts = DB::table('products')
                    ->selectRaw('category_id, COUNT(*) as products_count')
                    ->whereNull('deleted_at')
                    ->whereIn('category_id', $pageIds)
                    ->groupBy('category_id')
                    ->pluck('products_count', 'category_id');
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

        if (! $hasSearch && ! $hasStatus && $sortBy === 'id' && $sortOrder === 'desc') {
            $categories = $this->formatListingRows(
                $this->buildListingQuery()->get()
            );

            return response()->json([
                'status' => 'success',
                'data' => $categories,
            ])->header('Cache-Control', $noStoreHeader);
        }

        $query = $this->buildListingQuery()->reorder();
        $applyFilters($query);
        if (in_array($sortBy, self::ALLOWED_SORTS, true)) {
            $query->orderBy("pc.{$sortBy}", $sortOrder);
            if ($sortBy !== 'id') {
                $query->orderBy('pc.id', $sortOrder);
            }
        } else {
            $query->orderBy('products_count', $sortOrder)->orderByDesc('pc.id');
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->formatListingRows($query->get()),
        ])->header('Cache-Control', $noStoreHeader);
    }

    private function buildListingQuery()
    {
        $productCountsSub = DB::table('products')
            ->selectRaw('category_id, COUNT(*) as products_count')
            ->whereNull('deleted_at')
            ->whereNotNull('category_id')
            ->groupBy('category_id');

        return DB::table('product_categories as pc')
            ->leftJoinSub($productCountsSub, 'pc_counts', function ($join) {
                $join->on('pc.id', '=', 'pc_counts.category_id');
            })
            ->select([
                'pc.id',
                'pc.name',
                'pc.description',
                'pc.status',
                'pc.created_at',
                'pc.updated_at',
                DB::raw('COALESCE(pc_counts.products_count, 0) as products_count'),
            ])
            ->orderByDesc('pc.id');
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
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ];
        })->all();
    }

    private function clearListCache(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget('api_sub_categories_list');
        Cache::forget('tg_bot_active_categories_v2');
        Cache::forget('tg_bot_active_categories');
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

        if ($dup = $this->ensureUniqueMasterName('product_categories', $validated['name'], 'Product category')) {
            return $dup;
        }

        $category = ProductCategory::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'Active',
        ]);
        $category->setAttribute('products_count', 0);

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Product category created successfully',
            'data' => $category,
        ], 201);
    }

    public function show($id)
    {
        $category = ProductCategory::withCount('products')->find($id);

        if (!$category) {
            return response()->json([
                'status' => 'error',
                'message' => 'Product category not found',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $category,
        ]);
    }

    public function update(Request $request, $id)
    {
        $category = ProductCategory::find($id);

        if (!$category) {
            return response()->json([
                'status' => 'error',
                'message' => 'Product category not found',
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
            if ($dup = $this->ensureUniqueMasterName('product_categories', $validated['name'], 'Product category', (int) $category->id)) {
                return $dup;
            }
        }

        $oldName = $category->name;
        $category->update($validated);
        if (array_key_exists('name', $validated) && $oldName !== $category->name) {
            DB::table('sub_categories')
                ->where('parent_category_id', $category->id)
                ->orWhere('parent_category_name', $oldName)
                ->update(['parent_category_name' => $category->name]);
            DB::table('products')
                ->where('category_id', $category->id)
                ->update(['category_name' => $category->name]);
        }
        $category->loadCount('products');

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Product category updated successfully',
            'data' => $category,
        ]);
    }

    public function destroy($id)
    {
        $category = ProductCategory::withCount('products')->find($id);

        if (!$category) {
            return response()->json([
                'status' => 'error',
                'message' => 'Product category not found',
            ], 404);
        }

        $subCategoriesCount = DB::table('sub_categories')
            ->where(function ($q) use ($category) {
                $q->where('parent_category_id', $category->id)
                    ->orWhereRaw('LOWER(TRIM(COALESCE(parent_category_name, ""))) = ?', [mb_strtolower(trim((string) $category->name), 'UTF-8')]);
            })
            ->count();

        if ($category->products_count > 0 || $subCategoriesCount > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot delete category '{$category->name}' because it contains {$category->products_count} active product(s) and {$subCategoriesCount} sub-category record(s). Please reassign or delete these dependencies first to preserve accounting and catalog integrity.",
                'products_count' => (int) $category->products_count,
                'sub_categories_count' => (int) $subCategoriesCount,
            ], 422);
        }

        $category->delete();

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Product category deleted successfully',
        ]);
    }
}
