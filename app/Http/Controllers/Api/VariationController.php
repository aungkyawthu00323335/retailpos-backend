<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesMasterList;
use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\ProductVariant;
use App\Models\ProductVariantValue;
use App\Models\Variation;
use App\Support\ListCursorHelper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class VariationController extends Controller
{
    use PaginatesMasterList;
    use ValidatesUniqueMasterName;
    private const CACHE_KEY = 'api_variations_list';
    private const CACHE_TTL_SECONDS = 300;
    private const ALLOWED_SORTS = ['id', 'name', 'status', 'created_at'];

    /**
     * Display a listing of variations.
     * Supports paginated & keyset-cursor mode when `per_page`, `page`, or `cursor` is provided,
     * while preserving legacy full-list response for compact/dropdown consumers.
     */
    public function index(Request $request)
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';
        $hasSearch = $request->filled('search');
        $hasStatus = $request->filled('status') && strcasecmp(trim((string) $request->input('status')), 'All') !== 0;

        // Fast lightweight dropdown mode: skip expensive product_variant_values JOIN aggregation
        if ($request->boolean('compact')) {
            $compactQuery = DB::table('variations as v')
                ->select(['v.id', 'v.name', 'v.variation_types', 'v.status']);

            if ($hasSearch) {
                $this->applyMasterTokenSearch($compactQuery, (string) $request->input('search'), ['v.name', 'v.variation_types']);
            }

            if ($hasStatus) {
                $this->applyMasterStatusFilter($compactQuery, $request->input('status'), 'v.status');
            }

            $rows = $compactQuery
                ->orderBy('v.id', 'desc')
                ->get()
                ->map(static function ($row) {
                    return [
                        'id' => (int) $row->id,
                        'name' => trim((string) $row->name),
                        'variation_types' => self::parseVariationTypes($row->variation_types),
                        'status' => (string) ($row->status ?: 'Active'),
                    ];
                })
                ->filter(static fn (array $v) => $v['name'] !== '')
                ->values()
                ->all();

            return response()->json([
                'status' => 'success',
                'data' => $rows,
            ])->header('Cache-Control', $noStoreHeader);
        }

        $sortBy = (string) $request->input('sort_by', 'id');
        if (!in_array($sortBy, [...self::ALLOWED_SORTS, 'products_count'], true)) {
            $sortBy = 'id';
        }
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';

        $isAll = $request->boolean('all') || $request->input('per_page') === 'all';
        $wantsPagination = !$isAll && ($request->has('per_page') || $request->has('page') || $request->has('cursor'));

        if ($wantsPagination) {
            return $this->paginatedIndex($request, $hasSearch, $hasStatus, $sortBy, $sortOrder, $noStoreHeader);
        }

        $isDefaultSort = $sortBy === 'id' && $sortOrder === 'desc';

        if (! $hasSearch && ! $hasStatus && $isDefaultSort) {
            $variations = $this->formatListingRows(
                $this->buildListingQuery('id', 'desc')->get()
            );

            return response()->json([
                'status' => 'success',
                'data' => $variations,
            ])->header('Cache-Control', $noStoreHeader);
        }

        $query = $this->buildListingQuery($sortBy, $sortOrder);
        $this->applyIndexFilters($query, $request, $hasSearch, $hasStatus);

        return response()->json([
            'status' => 'success',
            'data' => $this->formatListingRows($query->get()),
        ])->header('Cache-Control', $noStoreHeader);
    }

    private function paginatedIndex(
        Request $request,
        bool $hasSearch,
        bool $hasStatus,
        string $sortBy,
        string $sortOrder,
        string $noStoreHeader
    ) {
        $perPage = min(max((int) $request->input('per_page', 50), 1), 200);
        $currentPage = max(1, (int) $request->input('page', 1));
        $supportsCursor = in_array($sortBy, self::ALLOWED_SORTS, true);
        $cursorData = $supportsCursor
            ? ListCursorHelper::decode((string) $request->input('cursor', ''), $sortBy, $sortOrder, self::ALLOWED_SORTS, ['id'])
            : null;

        $knownTotal = $request->filled('known_total') ? max(0, (int) $request->input('known_total')) : null;
        if (($currentPage > 1 || $cursorData !== null) && $knownTotal !== null) {
            $totalCount = $knownTotal;
        } else {
            $countQuery = DB::table('variations as v');
            $this->applyIndexFilters($countQuery, $request, $hasSearch, $hasStatus);
            $totalCount = (int) $countQuery->count();
        }

        // Fast path: when not sorting by aggregate products_count, paginate ONLY the
        // lightweight `variations` table first and resolve products_count for the 50 page rows.
        if ($sortBy === 'products_count') {
            $listQuery = $this->buildListingQuery($sortBy, $sortOrder);
            $this->applyIndexFilters($listQuery, $request, $hasSearch, $hasStatus);
            $offset = ($currentPage - 1) * $perPage;
            $fetched = $listQuery->offset($offset)->limit($perPage + 1)->get();
        } else {
            $listQuery = DB::table('variations as v')->select([
                'v.id',
                'v.name',
                'v.variation_types',
                'v.status',
                'v.created_at',
                'v.updated_at',
            ]);
            $this->applyIndexFilters($listQuery, $request, $hasSearch, $hasStatus);
            if ($cursorData !== null) {
                ListCursorHelper::apply($listQuery, "v.{$sortBy}", $sortOrder, $cursorData, 'v.id');
            }
            $listQuery->orderBy("v.{$sortBy}", $sortOrder);
            if ($sortBy !== 'id') {
                $listQuery->orderBy('v.id', $sortOrder);
            }
            $offset = $cursorData !== null ? 0 : (($currentPage - 1) * $perPage);
            $fetched = $listQuery->offset($offset)->limit($perPage + 1)->get();
        }

        $hasMore = $fetched->count() > $perPage;
        $pageRows = $hasMore ? $fetched->slice(0, $perPage)->values() : $fetched;

        if ($sortBy !== 'products_count' && $pageRows->isNotEmpty()) {
            $pageNames = $pageRows->pluck('name')->unique()->values()->all();
            $countsByName = DB::table('product_variant_values as pvv')
                ->join('product_variants as pv', 'pvv.product_variant_id', '=', 'pv.id')
                ->join('products as p', 'pv.product_id', '=', 'p.id')
                ->selectRaw('pvv.attribute_name, COUNT(DISTINCT pv.product_id) as products_count')
                ->whereNull('pv.deleted_at')
                ->whereNull('p.deleted_at')
                ->whereIn('pvv.attribute_name', $pageNames)
                ->groupBy('pvv.attribute_name')
                ->pluck('products_count', 'attribute_name');
            foreach ($pageRows as $row) {
                $row->products_count = (int) ($countsByName[$row->name] ?? 0);
            }
        }

        if ($totalCount === 0 && $pageRows->isNotEmpty()) {
            $totalCount = $offset + $pageRows->count() + ($hasMore ? 1 : 0);
        }

        $lastRowObj = $pageRows->last();
        $nextCursor = ($hasMore && $supportsCursor && $lastRowObj !== null)
            ? ListCursorHelper::encode((object) $lastRowObj, $sortBy, $sortOrder, self::ALLOWED_SORTS, 'id')
            : null;
        $lastPage = max(1, (int) ceil($totalCount / max(1, $perPage)));

        $pagination = [
            'current_page' => $currentPage,
            'per_page' => $perPage,
            'total' => $totalCount,
            'last_page' => $lastPage,
            'has_more' => $hasMore,
        ];
        if ($nextCursor !== null) {
            $pagination['next_cursor'] = $nextCursor;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->formatListingRows($pageRows),
            'total' => $totalCount,
            'pagination' => $pagination,
        ])->header('Cache-Control', $noStoreHeader);
    }

    private function applyIndexFilters($query, Request $request, bool $hasSearch, bool $hasStatus): void
    {
        if ($hasSearch) {
            $this->applyMasterTokenSearch($query, (string) $request->input('search'), ['v.name', 'v.variation_types']);
        }

        if ($hasStatus) {
            $this->applyMasterStatusFilter($query, $request->input('status'), 'v.status');
        }
    }

    private function buildListingQuery(string $sortBy, string $sortOrder)
    {
        $productCountsSub = DB::table('product_variant_values as pvv')
            ->join('product_variants as pv', 'pvv.product_variant_id', '=', 'pv.id')
            ->join('products as p', 'pv.product_id', '=', 'p.id')
            ->selectRaw('pvv.attribute_name, COUNT(DISTINCT pv.product_id) as products_count')
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->groupBy('pvv.attribute_name');

        $query = DB::table('variations as v')
            ->leftJoinSub($productCountsSub, 'var_counts', function ($join) {
                $join->on('v.name', '=', 'var_counts.attribute_name');
            })
            ->select([
                'v.id',
                'v.name',
                'v.variation_types',
                'v.status',
                'v.created_at',
                'v.updated_at',
                DB::raw('COALESCE(var_counts.products_count, 0) as products_count'),
            ]);

        if (in_array($sortBy, self::ALLOWED_SORTS, true)) {
            $query->orderBy("v.{$sortBy}", $sortOrder);
            if ($sortBy !== 'id') {
                $query->orderBy('v.id', $sortOrder);
            }
        } elseif ($sortBy === 'products_count') {
            $query->orderBy('products_count', $sortOrder)->orderBy('v.id', $sortOrder);
        } else {
            $query->orderByDesc('v.id');
        }

        return $query;
    }

    private static function parseVariationTypes(mixed $raw): array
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

    private function formatListingRows($rows): array
    {
        return collect($rows)->map(static function ($row) {
            return [
                'id' => (int) $row->id,
                'name' => $row->name,
                'variation_types' => self::parseVariationTypes($row->variation_types),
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
    }

    private function deduplicateVariationTypes(array $rawTypes): array
    {
        $seen = [];
        $clean = [];
        foreach ($rawTypes as $type) {
            $norm = $this->normalizeMasterName((string) $type);
            if ($norm === '') {
                continue;
            }
            $key = mb_strtolower($norm, 'UTF-8');
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $clean[] = $norm;
            }
        }

        return $clean;
    }

    /**
     * Store a newly created variation.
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
            'variation_types' => 'required|array|min:1',
            'variation_types.*' => 'required|string|max:100',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if ($dup = $this->ensureUniqueMasterName('variations', $validated['name'], 'Variation')) {
            return $dup;
        }

        $cleanTypes = $this->deduplicateVariationTypes($validated['variation_types']);
        if (empty($cleanTypes)) {
            return response()->json([
                'status' => 'error',
                'message' => 'At least one variation value is required.',
                'errors' => ['variation_types' => ['At least one variation value is required.']],
            ], 422);
        }

        $variation = Variation::create([
            'name' => $validated['name'],
            'variation_types' => $cleanTypes,
            'status' => $validated['status'] ?? 'Active',
        ]);
        $variation->setAttribute('products_count', 0);

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Variation created successfully',
            'data' => $variation,
        ], 201);
    }

    /**
     * Display the specified variation.
     */
    public function show($id)
    {
        $variation = Variation::find($id);

        if (!$variation) {
            return response()->json(['status' => 'error', 'message' => 'Variation not found'], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $variation,
        ]);
    }

    /**
     * Update the specified variation.
     */
    public function update(Request $request, $id)
    {
        $variation = Variation::find($id);

        if (!$variation) {
            return response()->json(['status' => 'error', 'message' => 'Variation not found'], 404);
        }

        $oldName = $variation->name;
        $oldTypes = is_array($variation->variation_types) ? $variation->variation_types : [];

        if ($request->has('name')) {
            $request->merge([
                'name' => $this->normalizeMasterName((string) $request->input('name')),
            ]);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'variation_types' => 'sometimes|required|array|min:1',
            'variation_types.*' => 'required|string|max:100',
            'type_renames' => 'nullable|array',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if (array_key_exists('name', $validated)) {
            if ($dup = $this->ensureUniqueMasterName('variations', $validated['name'], 'Variation', (int) $variation->id)) {
                return $dup;
            }
        }

        $newName = isset($validated['name']) ? $validated['name'] : $oldName;
        $newTypes = isset($validated['variation_types'])
            ? $this->deduplicateVariationTypes($validated['variation_types'])
            : $oldTypes;

        $validated['name'] = $newName;
        $validated['variation_types'] = $newTypes;

        // 1. Detect / Collect Type Renames
        $renames = [];
        if ($request->filled('type_renames') && is_array($request->input('type_renames'))) {
            foreach ($request->input('type_renames') as $k => $v) {
                if (!empty($k) && !empty($v) && $k !== $v) {
                    $renames[trim($k)] = trim($v);
                }
            }
        }

        // Auto-detect positional renames if same count
        if (empty($renames) && count($oldTypes) === count($newTypes)) {
            for ($i = 0; $i < count($oldTypes); $i++) {
                if ($oldTypes[$i] !== $newTypes[$i]) {
                    $renames[$oldTypes[$i]] = $newTypes[$i];
                }
            }
        }

        // Auto-detect single replacement if 1 removed and 1 added
        if (empty($renames)) {
            $removed = array_values(array_diff($oldTypes, $newTypes));
            $added = array_values(array_diff($newTypes, $oldTypes));
            if (count($removed) === 1 && count($added) === 1) {
                $renames[$removed[0]] = $added[0];
            }
        }

        \DB::transaction(function () use ($variation, $validated, $oldName, $newName, $renames) {
            // Update variation record
            $variation->update([
                'name' => $validated['name'],
                'variation_types' => $validated['variation_types'],
                'status' => $validated['status'] ?? $variation->status,
            ]);

            // Synchronize ProductVariantValue and ProductVariant records across all combinations
            foreach ($renames as $oldVal => $newVal) {
                // 1. Find all variant value records matching this old value
                $variantValues = \App\Models\ProductVariantValue::where(function ($q) use ($oldName, $newName) {
                    $q->where('attribute_name', $oldName)
                      ->orWhere('attribute_name', $newName);
                })
                ->where('attribute_value', (string)$oldVal)
                ->get();

                $variantIds = $variantValues->pluck('product_variant_id')->unique()->filter()->toArray();

                // 2. Also find any ProductVariant having this value in name across any color/prefix/suffix
                $directVariants = \App\Models\ProductVariant::where('name', (string)$oldVal)
                    ->orWhere('name', 'like', "% - {$oldVal}")
                    ->orWhere('name', 'like', "{$oldVal} - %")
                    ->orWhere('name', 'like', "% - {$oldVal} - %")
                    ->orWhere('name', 'like', "% / {$oldVal}%")
                    ->orWhere('name', 'like', "%{$oldVal} / %")
                    ->get();

                $allVariantIds = array_unique(array_merge($variantIds, $directVariants->pluck('id')->toArray()));

                $variants = \App\Models\ProductVariant::whereIn('id', $allVariantIds)->get();

                foreach ($variants as $variant) {
                    $originalName = $variant->name;
                    $parts = explode(' - ', $originalName);
                    $modified = false;
                    for ($p = 0; $p < count($parts); $p++) {
                        if (trim($parts[$p]) === (string)$oldVal) {
                            $parts[$p] = (string)$newVal;
                            $modified = true;
                        }
                    }
                    if ($modified) {
                        $variant->update(['name' => implode(' - ', $parts)]);
                    } else if ($originalName === (string)$oldVal) {
                        $variant->update(['name' => (string)$newVal]);
                    } else if (str_contains($originalName, (string)$oldVal)) {
                        $variant->update(['name' => str_replace((string)$oldVal, (string)$newVal, $originalName)]);
                    }
                }

                // 3. Update the variant values records
                \App\Models\ProductVariantValue::where(function ($q) use ($oldName, $newName) {
                    $q->where('attribute_name', $oldName)
                      ->orWhere('attribute_name', $newName);
                })
                ->where('attribute_value', (string)$oldVal)
                ->update(['attribute_value' => (string)$newVal]);
            }

            // If variation name itself changed (e.g. blue -> navy_blue, or Size -> Shoe Size)
            if ($oldName !== $newName) {
                \App\Models\ProductVariantValue::where('attribute_name', $oldName)
                    ->update(['attribute_name' => $newName]);

                $variantsWithNamePrefix = \App\Models\ProductVariant::where('name', 'like', "{$oldName} - %")->get();
                foreach ($variantsWithNamePrefix as $variant) {
                    $rest = substr($variant->name, strlen("{$oldName} - "));
                    $variant->update(['name' => "{$newName} - {$rest}"]);
                }
            }
        });

        $this->clearListCache();

        $freshVariation = $variation->fresh();
        if ($freshVariation) {
            $productsCount = DB::table('product_variant_values as pvv')
                ->join('product_variants as pv', 'pvv.product_variant_id', '=', 'pv.id')
                ->join('products as p', 'pv.product_id', '=', 'p.id')
                ->whereNull('pv.deleted_at')
                ->whereNull('p.deleted_at')
                ->where('pvv.attribute_name', $freshVariation->name)
                ->distinct('pv.product_id')
                ->count('pv.product_id');
            $freshVariation->setAttribute('products_count', (int) $productsCount);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Variation and connected product variants updated successfully',
            'data' => $freshVariation,
        ]);
    }

    /**
     * Toggle the status of the specified variation.
     */
    public function toggleStatus($id)
    {
        $variation = Variation::find($id);
        if (!$variation) {
            return response()->json(['status' => 'error', 'message' => 'Variation not found'], 404);
        }

        $variation->status = ($variation->status === 'Active') ? 'Inactive' : 'Active';
        $variation->save();

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Variation status toggled successfully',
            'data' => $variation,
        ]);
    }

    /**
     * Remove the specified variation.
     */
    public function destroy($id)
    {
        $variation = Variation::find($id);

        if (!$variation) {
            return response()->json(['status' => 'error', 'message' => 'Variation not found'], 404);
        }

        $linkedCount = DB::table('product_variant_values as pvv')
            ->join('product_variants as pv', 'pvv.product_variant_id', '=', 'pv.id')
            ->join('products as p', 'pv.product_id', '=', 'p.id')
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->where('pvv.attribute_name', $variation->name)
            ->distinct('pv.product_id')
            ->count('pv.product_id');
        if ($linkedCount > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot delete variation '{$variation->name}' because it is currently assigned to {$linkedCount} active product(s). Please reassign or remove these variants first to preserve accounting and inventory integrity.",
                'products_count' => (int) $linkedCount,
            ], 422);
        }

        $variation->delete();

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Variation deleted successfully',
        ]);
    }
}