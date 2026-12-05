<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesMasterList;
use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\CustomerGroup;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerGroupController extends Controller
{
    use PaginatesMasterList;
    use ValidatesUniqueMasterName;

    private const ALLOWED_CURSOR_SORTS = ['id', 'name', 'discount_percentage', 'status', 'created_at'];

    /**
     * Display a listing of customer groups.
     */
    public function index(Request $request)
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';

        if ($request->boolean('compact')) {
            $compactQuery = DB::table('customer_groups')
                ->select(['id', 'name', 'discount_percentage', 'color', 'status']);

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
        if ($sortBy === 'discount') {
            $sortBy = 'discount_percentage';
        } elseif ($sortBy === 'members') {
            $sortBy = 'members_count';
        }
        $allowedAllSorts = [...self::ALLOWED_CURSOR_SORTS, 'members_count'];
        if (!in_array($sortBy, $allowedAllSorts, true)) {
            $sortBy = 'id';
        }
        $defaultOrder = $sortBy === 'id' ? 'desc' : 'asc';
        $sortOrder = strtolower((string) $request->input('sort_order', $defaultOrder)) === 'desc' ? 'desc' : 'asc';

        $applyFilters = static function ($query) use ($request): void {
            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $query->where(function ($q) use ($search) {
                    $q->where('cg.name', 'like', "%{$search}%")
                        ->orWhere('cg.description', 'like', "%{$search}%");
                });
            }

            if ($request->filled('status') && $request->input('status') !== 'All') {
                $query->where('cg.status', $request->input('status'));
            }

            if ($request->filled('discount') && strtolower((string) $request->input('discount')) !== 'all') {
                $discNorm = strtolower(trim((string) $request->input('discount')));
                if (in_array($discNorm, ['has discount', 'has_discount'], true)) {
                    $query->where('cg.discount_percentage', '>', 0);
                } elseif (in_array($discNorm, ['no discount', 'no_discount', 'zero discount', 'zero_discount'], true)) {
                    $query->where('cg.discount_percentage', '=', 0);
                }
            }
        };

        $summaryData = CustomerGroup::selectRaw("
            COUNT(*) as total_groups,
            SUM(CASE WHEN status = 'Active' THEN 1 ELSE 0 END) as active_groups,
            SUM(CASE WHEN discount_percentage > 0 THEN 1 ELSE 0 END) as discounted_groups
        ")->first();
        $summary = [
            'total_groups' => (int) ($summaryData->total_groups ?? 0),
            'active_groups' => (int) ($summaryData->active_groups ?? 0),
            'discounted_groups' => (int) ($summaryData->discounted_groups ?? 0),
        ];

        $isAll = $request->boolean('all') || $request->input('per_page') === 'all';
        $wantsPagination = !$isAll && ($request->has('per_page') || $request->has('page') || $request->has('cursor'));

        if ($wantsPagination) {
            $usesMembersSort = $sortBy === 'members_count';
            $baseQueryFactory = function (bool $withSelect) use ($usesMembersSort) {
                $q = DB::table('customer_groups as cg');
                if ($withSelect && $usesMembersSort) {
                    $memberCountsSub = DB::table('customers')
                        ->selectRaw('tier, COUNT(*) as members_count')
                        ->groupBy('tier');
                    $q->leftJoinSub($memberCountsSub, 'mc', function ($join) {
                        $join->on('mc.tier', '=', 'cg.name');
                    });
                }
                if (!$withSelect) {
                    return $q;
                }
                $cols = [
                    'cg.id',
                    'cg.name',
                    'cg.discount_percentage',
                    'cg.color',
                    'cg.description',
                    'cg.status',
                    'cg.created_at',
                    'cg.updated_at',
                ];
                if ($usesMembersSort) {
                    $cols[] = DB::raw('COALESCE(mc.members_count, 0) as members_count');
                }
                return $q->select($cols);
            };

            $result = $this->executeMasterListPagination(
                $request,
                $baseQueryFactory,
                $applyFilters,
                'cg',
                $sortBy,
                $sortOrder,
                self::ALLOWED_CURSOR_SORTS,
                50,
                200,
                ['id'],
                ['discount_percentage']
            );

            $pageRows = $result['rows'];
            if (!$usesMembersSort && $pageRows->isNotEmpty()) {
                $pageNames = $pageRows->pluck('name')->all();
                $memberCounts = DB::table('customers')
                    ->selectRaw('tier, COUNT(*) as cnt')
                    ->whereIn('tier', $pageNames)
                    ->groupBy('tier')
                    ->pluck('cnt', 'tier');

                foreach ($pageRows as $row) {
                    $row->members_count = (int) ($memberCounts[$row->name] ?? 0);
                }
            }

            $formatted = $pageRows->map(static function ($row) {
                return [
                    'id' => (int) $row->id,
                    'name' => $row->name,
                    'discount_percentage' => (float) ($row->discount_percentage ?? 0),
                    'color' => $row->color ?? '#2563EB',
                    'description' => $row->description,
                    'status' => $row->status ?? 'Active',
                    'members_count' => (int) ($row->members_count ?? 0),
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ];
            })->all();

            return response()->json([
                'status' => 'success',
                'summary' => $summary,
                'data' => $formatted,
                'total' => $result['total'],
                'pagination' => $result['pagination'],
            ])->header('Cache-Control', $noStoreHeader);
        }

        $query = DB::table('customer_groups as cg')->select([
            'cg.id',
            'cg.name',
            'cg.discount_percentage',
            'cg.color',
            'cg.description',
            'cg.status',
            'cg.created_at',
            'cg.updated_at',
        ]);
        $applyFilters($query);
        $groups = $query->orderBy('cg.id', 'desc')->get();

        // Calculate member counts for each group in 1 single fast query
        $memberCounts = Customer::selectRaw('tier, count(*) as count')
            ->groupBy('tier')
            ->pluck('count', 'tier');

        $mapped = $groups->map(static function ($g) use ($memberCounts) {
            return [
                'id' => (int) $g->id,
                'name' => $g->name,
                'discount_percentage' => (float) ($g->discount_percentage ?? 0),
                'color' => $g->color ?? '#2563EB',
                'description' => $g->description,
                'status' => $g->status ?? 'Active',
                'members_count' => (int) ($memberCounts[$g->name] ?? 0),
                'created_at' => $g->created_at,
                'updated_at' => $g->updated_at,
            ];
        })->all();

        return response()->json([
            'status' => 'success',
            'summary' => $summary,
            'data' => $mapped,
        ])->header('Cache-Control', $noStoreHeader);
    }

    /**
     * Store a newly created customer group.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'discount_percentage' => 'nullable|numeric|min:0|max:100',
            'color' => 'nullable|string|max:50',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        $cleanName = $this->normalizeMasterName($validated['name']);
        $dup = $this->ensureUniqueMasterName('customer_groups', $cleanName, 'Customer group');
        if ($dup) {
            return $dup;
        }

        $group = CustomerGroup::create([
            'name' => $cleanName,
            'discount_percentage' => $validated['discount_percentage'] ?? 0.00,
            'color' => $validated['color'] ?? '#2563EB',
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'Active',
        ]);

        $group->members_count = 0;

        return response()->json([
            'status' => 'success',
            'message' => 'Customer group created successfully',
            'data' => $group,
        ], 201);
    }

    /**
     * Display the specified customer group.
     */
    public function show($id)
    {
        $group = CustomerGroup::find($id);

        if (!$group) {
            return response()->json([
                'status' => 'error',
                'message' => 'Customer group not found',
            ], 404);
        }

        $group->members_count = Customer::where('tier', $group->name)->count();

        return response()->json([
            'status' => 'success',
            'data' => $group,
        ]);
    }

    /**
     * Update the specified customer group.
     */
    public function update(Request $request, $id)
    {
        $group = CustomerGroup::find($id);

        if (!$group) {
            return response()->json([
                'status' => 'error',
                'message' => 'Customer group not found',
            ], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'discount_percentage' => 'nullable|numeric|min:0|max:100',
            'color' => 'nullable|string|max:50',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if (isset($validated['name'])) {
            $validated['name'] = $this->normalizeMasterName($validated['name']);
            $dup = $this->ensureUniqueMasterName('customer_groups', $validated['name'], 'Customer group', (int) $group->id);
            if ($dup) {
                return $dup;
            }
        }

        $oldName = $group->name;
        $group->update($validated);

        if (isset($validated['name']) && $validated['name'] !== $oldName) {
            Customer::where('tier', $oldName)->update(['tier' => $validated['name']]);
        }

        $group->members_count = Customer::where('tier', $group->name)->count();

        return response()->json([
            'status' => 'success',
            'message' => 'Customer group updated successfully',
            'data' => $group,
        ]);
    }

    /**
     * Toggle active/inactive status of the customer group.
     */
    public function toggleStatus($id)
    {
        $group = CustomerGroup::find($id);

        if (!$group) {
            return response()->json([
                'status' => 'error',
                'message' => 'Customer group not found',
            ], 404);
        }

        $group->status = ($group->status === 'Active') ? 'Inactive' : 'Active';
        $group->save();
        $group->members_count = Customer::where('tier', $group->name)->count();

        return response()->json([
            'status' => 'success',
            'message' => 'Customer group status updated to ' . $group->status,
            'data' => $group,
        ]);
    }

    /**
     * Remove the specified customer group with Senior Accountant safeguards.
     */
    public function destroy($id)
    {
        $group = CustomerGroup::find($id);

        if (!$group) {
            return response()->json([
                'status' => 'error',
                'message' => 'Customer group not found',
            ], 404);
        }

        $membersCount = Customer::where('tier', $group->name)->count();

        if ($membersCount > 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot delete customer group "' . $group->name . '" because it currently has ' . $membersCount . ' active registered customer member(s). Deleting this group would create orphaned customer membership tiers and break POS discount automation. Please reassign the customers or deactivate the group instead.',
                'members_count' => $membersCount,
            ], 422);
        }

        $group->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Customer group deleted successfully',
        ]);
    }
}
