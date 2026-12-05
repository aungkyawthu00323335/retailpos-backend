<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesMasterList;
use App\Http\Controllers\Controller;
use App\Models\Outlet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OutletController extends Controller
{
    use PaginatesMasterList;

    private const ALLOWED_CURSOR_SORTS = [
        'id',
        'name',
        'phone',
        'email',
        'manager_name',
        'is_active',
        'created_at',
    ];

    /**
     * Display a listing of outlets with summary statistics.
     */
    public function index(Request $request)
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';

        if ($request->boolean('compact')) {
            $compactQuery = Outlet::query()->select(['id', 'name', 'is_active']);
            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $compactQuery->where('name', 'like', "%{$search}%");
            }
            if ($request->filled('status') && strtolower((string) $request->input('status')) !== 'all') {
                $statusNorm = strtolower((string) $request->input('status'));
                if ($statusNorm === 'active') {
                    $compactQuery->where('is_active', true);
                } elseif ($statusNorm === 'inactive') {
                    $compactQuery->where('is_active', false);
                }
            }

            if (!$request->boolean('all_destinations')) {
                $authUser = \App\Models\User::resolveFromRequest($request);
                if ($authUser && !$authUser->isSuperAdmin()) {
                    $hasOutletAssignments = $authUser->outlets()->exists();
                    $canViewAllOutlets = $authUser->hasPermission('outlets.view') && !$hasOutletAssignments;
                    if (!$canViewAllOutlets) {
                        $statusParam = strtolower((string) $request->input('status', ''));
                        if ($statusParam === 'active') {
                            $allowedOutletIds = app(\App\Services\PurchaseAccountingService::class)
                                ->extractAllowedOutletIds($request);
                        } else {
                            $assignedIds = $authUser->outlets()->pluck('outlets.id')
                                ->map(static fn ($id) => (int) $id)
                                ->filter(static fn ($id) => $id > 0)
                                ->values()
                                ->all();
                            $allowedOutletIds = !empty($assignedIds) ? $assignedIds : [-1];
                        }
                        if (is_array($allowedOutletIds) && !empty($allowedOutletIds)) {
                            $compactQuery->whereIn('id', $allowedOutletIds);
                        }
                    }
                }
            }

            return response()->json([
                'status' => 'success',
                'data' => $compactQuery->orderBy('id', 'desc')->get(),
            ])->header('Cache-Control', $noStoreHeader);
        }

        $summaryRow = DB::table('outlets')
            ->selectRaw("
                COUNT(*) as total_outlets,
                SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_outlets,
                SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) as inactive_outlets
            ")
            ->first();
        $summary = [
            'total_outlets' => (int) ($summaryRow->total_outlets ?? 0),
            'active_outlets' => (int) ($summaryRow->active_outlets ?? 0),
            'inactive_outlets' => (int) ($summaryRow->inactive_outlets ?? 0),
        ];

        $isAll = $request->boolean('all') || $request->input('per_page') === 'all';
        $wantsPagination = !$isAll && ($request->has('per_page') || $request->has('page') || $request->has('cursor'));

        if ($wantsPagination) {
            $sortBy = (string) $request->input('sort_by', 'id');
            if ($sortBy === 'manager') {
                $sortBy = 'manager_name';
            } elseif ($sortBy === 'status') {
                $sortBy = 'is_active';
            }
            if (!in_array($sortBy, self::ALLOWED_CURSOR_SORTS, true)) {
                $sortBy = 'id';
            }
            $defaultOrder = $sortBy === 'id' ? 'desc' : 'asc';
            $sortOrder = strtolower((string) $request->input('sort_order', $defaultOrder)) === 'desc' ? 'desc' : 'asc';

            $applyFilters = static function ($query) use ($request): void {
                if ($request->filled('search')) {
                    $search = trim((string) $request->input('search'));
                    $query->where(function ($q) use ($search) {
                        $q->where('o.name', 'like', "%{$search}%")
                            ->orWhere('o.phone', 'like', "%{$search}%")
                            ->orWhere('o.email', 'like', "%{$search}%")
                            ->orWhere('o.address', 'like', "%{$search}%")
                            ->orWhere('o.manager_name', 'like', "%{$search}%");
                    });
                }
                if ($request->filled('status') && strtolower((string) $request->input('status')) !== 'all') {
                    $statusNorm = strtolower((string) $request->input('status'));
                    if ($statusNorm === 'active') {
                        $query->where('o.is_active', 1);
                    } elseif ($statusNorm === 'inactive') {
                        $query->where('o.is_active', 0);
                    }
                }
            };

            $baseQueryFactory = static function (bool $withSelect) {
                $q = DB::table('outlets as o');
                return $withSelect
                    ? $q->select([
                        'o.id',
                        'o.name',
                        'o.phone',
                        'o.email',
                        'o.address',
                        'o.manager_name',
                        'o.logo',
                        'o.is_active',
                        'o.created_at',
                        'o.updated_at',
                    ])
                    : $q;
            };

            $result = $this->executeMasterListPagination(
                $request,
                $baseQueryFactory,
                $applyFilters,
                'o',
                $sortBy,
                $sortOrder,
                self::ALLOWED_CURSOR_SORTS,
                50,
                200,
                ['id', 'is_active']
            );

            $formatted = $result['rows']->map(static fn ($row) => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'phone' => $row->phone,
                'email' => $row->email,
                'address' => $row->address,
                'manager_name' => $row->manager_name,
                'logo' => $row->logo,
                'is_active' => (bool) $row->is_active,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])->all();

            return response()->json([
                'status' => 'success',
                'summary' => $summary,
                'data' => $formatted,
                'total' => $result['total'],
                'pagination' => $result['pagination'],
            ])->header('Cache-Control', $noStoreHeader);
        }

        $outlets = Outlet::orderBy('id', 'desc')->get();

        return response()->json([
            'status' => 'success',
            'summary' => $summary,
            'data' => $outlets,
        ])->header('Cache-Control', $noStoreHeader);
    }

    /**
     * Store a newly created outlet.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string',
            'manager_name' => 'nullable|string|max:255',
            'logo' => 'nullable|string',
            'is_active' => 'nullable|boolean',
        ]);

        $outlet = Outlet::create([
            'name' => $validated['name'],
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'address' => $validated['address'] ?? null,
            'manager_name' => $validated['manager_name'] ?? null,
            'logo' => $validated['logo'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Outlet created successfully',
            'data' => $outlet,
        ], 201);
    }

    /**
     * Display the specified outlet.
     */
    public function show($id)
    {
        $outlet = Outlet::find($id);

        if (!$outlet) {
            return response()->json([
                'status' => 'error',
                'message' => 'Outlet not found',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $outlet,
        ]);
    }

    /**
     * Update the specified outlet.
     */
    public function update(Request $request, $id)
    {
        $outlet = Outlet::find($id);

        if (!$outlet) {
            return response()->json([
                'status' => 'error',
                'message' => 'Outlet not found',
            ], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string',
            'manager_name' => 'nullable|string|max:255',
            'logo' => 'nullable|string',
            'is_active' => 'nullable|boolean',
        ]);

        $previousLogo = trim((string) ($outlet->logo ?? ''));
        $outlet->update($validated);
        if (array_key_exists('logo', $validated)) {
            $nextLogo = trim((string) ($outlet->logo ?? ''));
            if ($previousLogo !== '' && $previousLogo !== $nextLogo) {
                app(\App\Services\ImageCleanupService::class)->deleteIfUnreferenced($previousLogo);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Outlet updated successfully',
            'data' => $outlet,
        ]);
    }

    /**
     * Remove the specified outlet.
     */
    public function destroy($id)
    {
        $outlet = Outlet::find($id);

        if (!$outlet) {
            return response()->json([
                'status' => 'error',
                'message' => 'Outlet not found',
            ], 404);
        }

        if (Outlet::count() <= 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot delete the only remaining outlet/warehouse in the system.',
            ], 422);
        }

        if ($outlet->id === 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'The primary central warehouse and head store cannot be deleted.',
            ], 422);
        }

        // BUG-027: Prevent deleting outlets with active stock balances, batches, registers, or transaction history
        $dependencyChecks = [
            ['table' => 'stock_balances', 'col' => 'warehouse_id', 'label' => 'inventory stock balances', 'nonzero_col' => 'quantity'],
            ['table' => 'inventory_batches', 'col' => 'warehouse_id', 'label' => 'FIFO inventory batches'],
            ['table' => 'stock_movements', 'col' => 'warehouse_id', 'label' => 'stock movement ledger entries'],
            ['table' => 'sales', 'col' => 'warehouse_id', 'label' => 'sales invoices'],
            ['table' => 'sale_returns', 'col' => 'warehouse_id', 'label' => 'sale returns'],
            ['table' => 'purchases', 'col' => 'warehouse_id', 'label' => 'purchase orders'],
            ['table' => 'purchase_returns', 'col' => 'warehouse_id', 'label' => 'purchase returns'],
            ['table' => 'stock_adjustments', 'col' => 'warehouse_id', 'label' => 'stock adjustments'],
            ['table' => 'expenses', 'col' => 'warehouse_id', 'label' => 'expenses'],
            ['table' => 'cash_registers', 'col' => 'warehouse_id', 'label' => 'cash register shifts'],
            ['table' => 'quotations', 'col' => 'warehouse_id', 'label' => 'quotations'],
        ];
        $linkedLabels = [];
        foreach ($dependencyChecks as $chk) {
            if (!\Illuminate\Support\Facades\Schema::hasTable($chk['table'])) {
                continue;
            }
            $q = \Illuminate\Support\Facades\DB::table($chk['table'])->where($chk['col'], $outlet->id);
            if (!empty($chk['nonzero_col'])) {
                $q->whereRaw("ABS(COALESCE({$chk['nonzero_col']}, 0)) > 0.0001");
            }
            if ($q->exists()) {
                $linkedLabels[] = $chk['label'];
            }
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('stock_transfers')) {
            $hasTransfers = \Illuminate\Support\Facades\DB::table('stock_transfers')
                ->where('from_warehouse_id', $outlet->id)
                ->orWhere('to_warehouse_id', $outlet->id)
                ->exists();
            if ($hasTransfers) {
                $linkedLabels[] = 'stock transfers';
            }
        }
        if (!empty($linkedLabels)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot delete outlet "' . $outlet->name . '" because it has linked ' . implode(', ', array_slice($linkedLabels, 0, 4)) . '. Please deactivate the outlet instead to preserve accounting history.',
                'linked_modules' => $linkedLabels,
            ], 422);
        }

        $oldLogo = trim((string) ($outlet->logo ?? ''));
        $outlet->delete();
        if ($oldLogo !== '') {
            app(\App\Services\ImageCleanupService::class)->deleteIfUnreferenced($oldLogo);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Outlet deleted successfully',
        ]);
    }

    /**
     * Toggle active/inactive status.
     */
    public function toggleStatus($id)
    {
        $outlet = Outlet::find($id);

        if (!$outlet) {
            return response()->json([
                'status' => 'error',
                'message' => 'Outlet not found',
            ], 404);
        }

        $outlet->is_active = !$outlet->is_active;
        $outlet->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Outlet status toggled successfully',
            'data' => $outlet,
        ]);
    }
}
