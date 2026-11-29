<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use Illuminate\Http\Request;

class OutletController extends Controller
{
    /**
     * Display a listing of outlets with summary statistics.
     */
    public function index(Request $request)
    {
        if ($request->boolean('compact')) {
            $outlets = Outlet::query()
                ->select(['id', 'name', 'is_active'])
                ->orderBy('id', 'desc')
                ->get();

            return response()->json([
                'status' => 'success',
                'data' => $outlets,
            ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        }

        $outlets = Outlet::orderBy('id', 'desc')->get();

        $totalOutlets = $outlets->count();
        $activeOutlets = $outlets->where('is_active', true)->count();
        $inactiveOutlets = $outlets->where('is_active', false)->count();

        return response()->json([
            'status' => 'success',
            'summary' => [
                'total_outlets' => $totalOutlets,
                'active_outlets' => $activeOutlets,
                'inactive_outlets' => $inactiveOutlets,
            ],
            'data' => $outlets,
        ]);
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

        $outlet->update($validated);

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

        $outlet->delete();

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
