<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesMasterList;
use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Services\PurchaseAccountingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierCategoryController extends Controller
{
    use PaginatesMasterList;
    use ValidatesUniqueMasterName;

    private const ALLOWED_CURSOR_SORTS = ['id', 'name', 'status', 'created_at'];

    /**
     * Display a listing of supplier categories with suppliers count.
     */
    public function index(Request $request)
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';
        $canViewCost = app(PurchaseAccountingService::class)->canViewCost($request);

        if ($request->boolean('compact')) {
            $compactQuery = DB::table('supplier_categories')
                ->select(['id', 'name', 'color', 'status']);

            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $compactQuery->where('name', 'like', "%{$search}%");
            }
            if ($request->filled('status') && $request->input('status') !== 'All') {
                $compactQuery->where('status', $request->input('status'));
            }

            return response()->json([
                'status' => 'success',
                'data' => $compactQuery->orderBy('id', 'desc')->get(),
            ])->header('Cache-Control', $noStoreHeader);
        }

        $sortBy = (string) $request->input('sort_by', 'id');
        if ($sortBy === 'suppliers') {
            $sortBy = 'suppliers_count';
        } elseif ($sortBy === 'ap_due' || $sortBy === 'due') {
            $sortBy = 'total_due';
        }
        $allowedAllSorts = [...self::ALLOWED_CURSOR_SORTS, 'suppliers_count'];
        if ($canViewCost) {
            $allowedAllSorts[] = 'total_due';
        }
        $isAllowedSort = in_array($sortBy, $allowedAllSorts, true);
        if (!$isAllowedSort) {
            $sortBy = 'id';
        }
        $defaultOrder = $sortBy === 'id' ? 'desc' : 'asc';
        $sortOrder = !$isAllowedSort
            ? 'desc'
            : (strtolower((string) $request->input('sort_order', $defaultOrder)) === 'desc' ? 'desc' : 'asc');
        $dueFilter = $canViewCost ? (string) $request->input('due', 'All') : 'All';
        $needsStatsJoin = in_array($sortBy, ['suppliers_count', 'total_due'], true) ||
            ($dueFilter !== '' && strtolower($dueFilter) !== 'all');

        $applyFilters = static function ($query) use ($request, $dueFilter): void {
            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $query->where(function ($q) use ($search) {
                    $q->where('sc.name', 'like', "%{$search}%")
                        ->orWhere('sc.description', 'like', "%{$search}%");
                });
            }

            if ($request->filled('status') && $request->input('status') !== 'All') {
                $query->where('sc.status', $request->input('status'));
            }

            $dueNorm = strtolower(trim($dueFilter));
            if (in_array($dueNorm, ['has due', 'has_due', 'with_due'], true)) {
                $query->whereRaw('COALESCE(st.total_due, 0) > 0');
            } elseif (in_array($dueNorm, ['zero due', 'zero_due', 'no due', 'no_due'], true)) {
                $query->whereRaw('COALESCE(st.total_due, 0) = 0');
            }
        };

        $summaryData = SupplierCategory::selectRaw("
            COUNT(*) as total_categories,
            SUM(CASE WHEN status = 'Active' THEN 1 ELSE 0 END) as active_categories
        ")->first();
        $totalApDue = $canViewCost ? (float) Supplier::sum('balance_due') : null;
        $summary = [
            'total_categories' => (int) ($summaryData->total_categories ?? 0),
            'active_categories' => (int) ($summaryData->active_categories ?? 0),
            'total_suppliers' => Supplier::count(),
            'total_ap_due' => $totalApDue,
            'cost_masked' => !$canViewCost,
        ];

        $isAll = $request->boolean('all') || $request->input('per_page') === 'all';
        $wantsPagination = !$isAll && ($request->has('per_page') || $request->has('page') || $request->has('cursor'));

        if ($wantsPagination) {
            $baseQueryFactory = function (bool $withSelect) use ($needsStatsJoin) {
                $q = DB::table('supplier_categories as sc');
                if ($needsStatsJoin) {
                    $statsSub = DB::table('suppliers')
                        ->selectRaw('category, COUNT(*) as suppliers_count, COALESCE(SUM(balance_due), 0) as total_due')
                        ->whereNotNull('category')
                        ->groupBy('category');
                    $q->leftJoinSub($statsSub, 'st', function ($join) {
                        $join->on('st.category', '=', 'sc.name');
                    });
                }
                if (!$withSelect) {
                    return $q;
                }
                $cols = [
                    'sc.id',
                    'sc.name',
                    'sc.color',
                    'sc.description',
                    'sc.status',
                    'sc.created_at',
                    'sc.updated_at',
                ];
                if ($needsStatsJoin) {
                    $cols[] = DB::raw('COALESCE(st.suppliers_count, 0) as suppliers_count');
                    $cols[] = DB::raw('COALESCE(st.total_due, 0) as total_due');
                }
                return $q->select($cols);
            };

            $result = $this->executeMasterListPagination(
                $request,
                $baseQueryFactory,
                $applyFilters,
                'sc',
                $sortBy,
                $sortOrder,
                self::ALLOWED_CURSOR_SORTS
            );

            $pageRows = $result['rows'];
            if (!$needsStatsJoin && $pageRows->isNotEmpty()) {
                $pageNames = $pageRows->pluck('name')->all();
                $stats = DB::table('suppliers')
                    ->selectRaw('category, COUNT(*) as cnt, COALESCE(SUM(balance_due), 0) as total_due')
                    ->whereIn('category', $pageNames)
                    ->groupBy('category')
                    ->get()
                    ->keyBy('category');

                foreach ($pageRows as $row) {
                    $stat = $stats->get($row->name);
                    $row->suppliers_count = $stat ? (int) $stat->cnt : 0;
                    $row->total_due = $stat ? (float) $stat->total_due : 0.0;
                }
            }

            $formatted = $pageRows->map(static function ($row) use ($canViewCost) {
                $item = [
                    'id' => (int) $row->id,
                    'name' => $row->name,
                    'color' => $row->color ?? '#2563EB',
                    'description' => $row->description,
                    'status' => $row->status ?? 'Active',
                    'suppliers_count' => (int) ($row->suppliers_count ?? 0),
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ];
                if ($canViewCost) {
                    $item['total_due'] = (float) ($row->total_due ?? 0.0);
                } else {
                    $item['total_due'] = null;
                    $item['cost_masked'] = true;
                }
                return $item;
            })->all();

            return response()->json([
                'status' => 'success',
                'cost_masked' => !$canViewCost,
                'summary' => $summary,
                'data' => $formatted,
                'total' => $result['total'],
                'pagination' => $result['pagination'],
            ])->header('Cache-Control', $noStoreHeader);
        }

        $query = DB::table('supplier_categories as sc')->select([
            'sc.id',
            'sc.name',
            'sc.color',
            'sc.description',
            'sc.status',
            'sc.created_at',
            'sc.updated_at',
        ]);
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('sc.name', 'like', "%{$search}%")
                    ->orWhere('sc.description', 'like', "%{$search}%");
            });
        }
        if ($request->filled('status') && $request->input('status') !== 'All') {
            $query->where('sc.status', $request->input('status'));
        }
        $categories = $query->orderBy('sc.id', 'desc')->get();

        // Calculate mapped supplier counts and total AP balance due per category in 1 single fast query
        $supplierStats = Supplier::selectRaw('category, count(*) as count, coalesce(sum(balance_due), 0) as total_due')
            ->whereNotNull('category')
            ->groupBy('category')
            ->get()
            ->keyBy('category');

        $mapped = $categories->map(static function ($cat) use ($supplierStats, $canViewCost) {
            $stat = $supplierStats->get($cat->name);
            $item = [
                'id' => (int) $cat->id,
                'name' => $cat->name,
                'color' => $cat->color ?? '#2563EB',
                'description' => $cat->description,
                'status' => $cat->status ?? 'Active',
                'suppliers_count' => $stat ? (int) $stat->count : 0,
                'created_at' => $cat->created_at,
                'updated_at' => $cat->updated_at,
            ];
            if ($canViewCost) {
                $item['total_due'] = $stat ? (float) $stat->total_due : 0.00;
            } else {
                $item['total_due'] = null;
                $item['cost_masked'] = true;
            }
            return $item;
        })->all();

        return response()->json([
            'status' => 'success',
            'cost_masked' => !$canViewCost,
            'summary' => $summary,
            'data' => $mapped,
        ])->header('Cache-Control', $noStoreHeader);
    }

    /**
     * Store a newly created supplier category.
     */
    public function store(Request $request)
    {
        $canViewCost = app(PurchaseAccountingService::class)->canViewCost($request);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'color' => 'nullable|string|max:20',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        $cleanName = $this->normalizeMasterName($validated['name']);
        $dup = $this->ensureUniqueMasterName('supplier_categories', $cleanName, 'Supplier group');
        if ($dup) {
            return $dup;
        }

        $category = SupplierCategory::create([
            'name' => $cleanName,
            'color' => $validated['color'] ?? '#2563EB',
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'Active',
        ]);

        $category->suppliers_count = 0;
        if ($canViewCost) {
            $category->total_due = 0.00;
        } else {
            $category->total_due = null;
            $category->cost_masked = true;
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Supplier category created successfully',
            'data' => $category,
        ], 201);
    }

    /**
     * Display the specified supplier category.
     */
    public function show(Request $request, $id)
    {
        $canViewCost = app(PurchaseAccountingService::class)->canViewCost($request);
        $category = SupplierCategory::find($id);

        if (!$category) {
            return response()->json([
                'status' => 'error',
                'message' => 'Supplier category not found',
            ], 404);
        }

        $supplierStat = Supplier::where('category', $category->name)
            ->selectRaw('count(*) as count, coalesce(sum(balance_due), 0) as total_due')
            ->first();
        $category->suppliers_count = (int)($supplierStat->count ?? 0);
        if ($canViewCost) {
            $category->total_due = (float)($supplierStat->total_due ?? 0.00);
        } else {
            $category->total_due = null;
            $category->cost_masked = true;
        }

        return response()->json([
            'status' => 'success',
            'data' => $category,
        ]);
    }

    /**
     * Update the specified supplier category.
     */
    public function update(Request $request, $id)
    {
        $canViewCost = app(PurchaseAccountingService::class)->canViewCost($request);
        $category = SupplierCategory::find($id);

        if (!$category) {
            return response()->json([
                'status' => 'error',
                'message' => 'Supplier category not found',
            ], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'color' => 'nullable|string|max:20',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if (isset($validated['name'])) {
            $validated['name'] = $this->normalizeMasterName($validated['name']);
            $dup = $this->ensureUniqueMasterName('supplier_categories', $validated['name'], 'Supplier group', (int) $category->id);
            if ($dup) {
                return $dup;
            }
        }

        $oldName = $category->name;
        $category->update($validated);

        // If category name was renamed, update linked suppliers
        if (isset($validated['name']) && $validated['name'] !== $oldName) {
            Supplier::where('category', $oldName)->update(['category' => $validated['name']]);
        }

        $supplierStat = Supplier::where('category', $category->name)
            ->selectRaw('count(*) as count, coalesce(sum(balance_due), 0) as total_due')
            ->first();
        $category->suppliers_count = (int)($supplierStat->count ?? 0);
        if ($canViewCost) {
            $category->total_due = (float)($supplierStat->total_due ?? 0.00);
        } else {
            $category->total_due = null;
            $category->cost_masked = true;
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Supplier category updated successfully',
            'data' => $category,
        ]);
    }

    /**
     * Toggle the active status of a supplier category.
     */
    public function toggleStatus(Request $request, $id)
    {
        $canViewCost = app(PurchaseAccountingService::class)->canViewCost($request);
        $category = SupplierCategory::find($id);

        if (!$category) {
            return response()->json([
                'status' => 'error',
                'message' => 'Supplier category not found',
            ], 404);
        }

        $newStatus = ($category->status === 'Active') ? 'Inactive' : 'Active';
        $category->status = $newStatus;
        $category->save();

        $supplierStat = Supplier::where('category', $category->name)
            ->selectRaw('count(*) as count, coalesce(sum(balance_due), 0) as total_due')
            ->first();
        $category->suppliers_count = (int)($supplierStat->count ?? 0);
        if ($canViewCost) {
            $category->total_due = (float)($supplierStat->total_due ?? 0.00);
        } else {
            $category->total_due = null;
            $category->cost_masked = true;
        }

        return response()->json([
            'status' => 'success',
            'cost_masked' => !$canViewCost,
            'message' => "Supplier category marked as {$newStatus}",
            'data' => $category,
        ]);
    }

    /**
     * Remove the specified supplier category.
     * Senior Accountant Safeguard: Protects against orphaned vendor classifications and AP ledger corruption.
     */
    public function destroy(Request $request, $id)
    {
        $canViewCost = app(PurchaseAccountingService::class)->canViewCost($request);
        $category = SupplierCategory::find($id);

        if (!$category) {
            return response()->json([
                'status' => 'error',
                'message' => 'Supplier category not found',
            ], 404);
        }

        $supplierCount = Supplier::where('category', $category->name)->count();
        $totalDue = (float) Supplier::where('category', $category->name)->sum('balance_due');

        if ($supplierCount > 0 || $totalDue > 0) {
            $dueStr = number_format($totalDue, 2);
            $msg = $canViewCost
                ? "Cannot delete supplier category '{$category->name}'. It is currently assigned to {$supplierCount} supplier(s) with an outstanding Accounts Payable liability of \${$dueStr}. Please reassign suppliers or settle outstanding liabilities before deletion."
                : "Cannot delete supplier category '{$category->name}'. It is currently assigned to {$supplierCount} supplier(s) or has linked Accounts Payable liabilities. Please reassign suppliers before deletion.";
            return response()->json([
                'status' => 'error',
                'message' => $msg,
            ], 422);
        }

        $category->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Supplier category deleted successfully',
        ]);
    }
}
