<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesMasterList;
use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\Brand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class BrandController extends Controller
{
    use PaginatesMasterList;
    use ValidatesUniqueMasterName;

    private const CACHE_KEY = 'api_brands_list';
    private const ALLOWED_SORTS = ['id', 'name', 'code', 'status', 'created_at'];

    /**
     * Shared query builder joining aggregated product counts in one pass
     * instead of correlated Eloquent withCount subqueries.
     */
    private function buildListingQuery()
    {
        $productCountsSub = DB::table('products')
            ->select('brand_id', DB::raw('COUNT(*) as cnt'))
            ->whereNull('deleted_at')
            ->whereNotNull('brand_id')
            ->groupBy('brand_id');

        return DB::table('brands as b')
            ->leftJoinSub($productCountsSub, 'pc', function ($join) {
                $join->on('pc.brand_id', '=', 'b.id');
            })
            ->select([
                'b.id',
                'b.name',
                'b.code',
                'b.image_url',
                'b.description',
                'b.status',
                'b.created_at',
                'b.updated_at',
                DB::raw('COALESCE(pc.cnt, 0) as products_count'),
            ]);
    }

    /**
     * Normalize integer and nullable string fields for API consumers.
     */
    private function formatListingRows($rows): array
    {
        return $rows->map(function ($row) {
            return [
                'id' => (int) $row->id,
                'name' => $row->name,
                'code' => $row->code ?? '',
                'image_url' => $row->image_url,
                'description' => $row->description ?? '',
                'status' => $row->status ?? 'Active',
                'products_count' => (int) $row->products_count,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ];
        })->all();
    }

    private function clearListCache(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget('tg_bot_active_brands_v2');
        Cache::forget('tg_bot_active_brands');
    }

    public function index(Request $request)
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';

        if ($request->boolean('compact')) {
            $compactQuery = DB::table('brands')
                ->select(['id', 'name', 'code', 'status']);

            if ($request->filled('search')) {
                $this->applyMasterTokenSearch($compactQuery, (string) $request->input('search'), ['name', 'code', 'description']);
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
                $this->applyMasterTokenSearch($query, (string) $request->input('search'), ['b.name', 'b.code', 'b.description']);
            }
            if ($hasStatus) {
                $this->applyMasterStatusFilter($query, $request->input('status'), 'b.status');
            }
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
                    $q = DB::table('brands as b');
                    return $withSelect
                        ? $q->select([
                            'b.id',
                            'b.name',
                            'b.code',
                            'b.image_url',
                            'b.description',
                            'b.status',
                            'b.created_at',
                            'b.updated_at',
                        ])
                        : $q;
                },
                $applyFilters,
                'b',
                $sortBy,
                $sortOrder,
                self::ALLOWED_SORTS
            );

            $pageRows = $result['rows'];
            if ($sortBy !== 'products_count' && $pageRows->isNotEmpty()) {
                $pageIds = $pageRows->pluck('id')->all();
                $counts = DB::table('products')
                    ->selectRaw('brand_id, COUNT(*) as products_count')
                    ->whereNull('deleted_at')
                    ->whereIn('brand_id', $pageIds)
                    ->groupBy('brand_id')
                    ->pluck('products_count', 'brand_id');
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

        if (!$hasSearch && !$hasStatus && $sortBy === 'id' && $sortOrder === 'desc') {
            $brands = $this->formatListingRows(
                $this->buildListingQuery()
                    ->orderBy('b.id', 'desc')
                    ->get()
            );

            return response()->json([
                'status' => 'success',
                'data' => $brands,
            ])->header('Cache-Control', $noStoreHeader);
        }

        $query = $this->buildListingQuery();
        $applyFilters($query);

        if (in_array($sortBy, self::ALLOWED_SORTS, true)) {
            $query->orderBy("b.{$sortBy}", $sortOrder);
            if ($sortBy !== 'id') {
                $query->orderBy('b.id', $sortOrder);
            }
        } elseif ($sortBy === 'products_count') {
            $query->orderBy('products_count', $sortOrder)->orderBy('b.id', 'desc');
        } else {
            $query->orderBy('b.id', 'desc');
        }

        $brands = $this->formatListingRows($query->get());

        return response()->json([
            'status' => 'success',
            'data' => $brands,
        ])->header('Cache-Control', $noStoreHeader);
    }

    public function toggleStatus($id)
    {
        $brand = Brand::find($id);
        if (!$brand) {
            return response()->json(['status' => 'error', 'message' => 'Brand not found'], 404);
        }

        $brand->status = ($brand->status === 'Active') ? 'Inactive' : 'Active';
        $brand->save();
        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Brand status toggled successfully',
            'data' => $brand,
        ]);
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
            'code' => 'nullable|string|max:100',
            'image_url' => 'nullable|string',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if ($dup = $this->ensureUniqueMasterName('brands', $validated['name'], 'Brand')) {
            return $dup;
        }

        $brand = Brand::create([
            'name' => $validated['name'],
            'code' => $validated['code'] ?? strtoupper(substr($validated['name'], 0, 3)),
            'image_url' => $validated['image_url'] ?? null,
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'Active',
        ]);
        $brand->setAttribute('products_count', 0);
        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Brand created successfully',
            'data' => $brand,
        ], 201);
    }

    public function show($id)
    {
        $brand = Brand::withCount('products')->find($id);
        if (!$brand) {
            return response()->json(['status' => 'error', 'message' => 'Brand not found'], 404);
        }
        return response()->json(['status' => 'success', 'data' => $brand]);
    }

    public function update(Request $request, $id)
    {
        $brand = Brand::find($id);
        if (!$brand) {
            return response()->json(['status' => 'error', 'message' => 'Brand not found'], 404);
        }

        if ($request->has('name')) {
            $request->merge([
                'name' => $this->normalizeMasterName((string) $request->input('name')),
            ]);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'code' => 'nullable|string|max:100',
            'image_url' => 'nullable|string',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if (array_key_exists('name', $validated)) {
            if ($dup = $this->ensureUniqueMasterName('brands', $validated['name'], 'Brand', (int) $brand->id)) {
                return $dup;
            }
        }

        $oldName = $brand->name;
        $previousImageUrl = trim((string) ($brand->image_url ?? ''));
        $brand->update($validated);
        if (array_key_exists('image_url', $validated)) {
            $nextImageUrl = trim((string) ($brand->image_url ?? ''));
            if ($previousImageUrl !== '' && $previousImageUrl !== $nextImageUrl) {
                app(\App\Services\ImageCleanupService::class)->deleteIfUnreferenced($previousImageUrl);
            }
        }
        if (array_key_exists('name', $validated) && $oldName !== $brand->name) {
            DB::table('products')
                ->where('brand_id', $brand->id)
                ->update(['brand_name' => $brand->name]);
        }
        $brand->loadCount('products');
        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Brand updated successfully',
            'data' => $brand,
        ]);
    }

    public function destroy($id)
    {
        $brand = Brand::withCount('products')->find($id);
        if (!$brand) {
            return response()->json(['status' => 'error', 'message' => 'Brand not found'], 404);
        }

        if ($brand->products_count > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot delete brand '{$brand->name}' because it contains {$brand->products_count} active product(s). Please reassign or delete these products first to preserve accounting and inventory integrity.",
            ], 422);
        }

        $oldImageUrl = trim((string) ($brand->image_url ?? ''));
        $brand->delete();
        if ($oldImageUrl !== '') {
            app(\App\Services\ImageCleanupService::class)->deleteIfUnreferenced($oldImageUrl);
        }
        $this->clearListCache();
        return response()->json(['status' => 'success', 'message' => 'Brand deleted successfully']);
    }
}
