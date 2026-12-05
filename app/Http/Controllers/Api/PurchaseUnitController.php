<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesLinkedUnits;
use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\ProductUnit;
use App\Models\PurchaseUnit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PurchaseUnitController extends Controller
{
    use PaginatesLinkedUnits;
    use ValidatesUniqueMasterName;

    private const CACHE_KEY = 'api_purchase_units_list';
    private const CACHE_TTL_SECONDS = 300;
    private const LISTING_CONFIG = [
        'table' => 'purchase_units',
        'alias' => 'pu',
        'productFk' => 'purchase_unit_id',
        'linkType' => 'purchase',
        'itemsTable' => 'purchase_items',
        'itemsCountField' => 'purchases_count',
        'legacyItemsCountField' => 'purchase_items_count',
        'usageSortKey' => 'purchases',
    ];

    public function index(Request $request)
    {
        return $this->executeLinkedUnitIndex($request, self::LISTING_CONFIG);
    }

    private function clearListCache(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget('api_product_units_list');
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
            'base_unit_id' => 'required|integer|exists:product_units,id',
            'base_unit_name' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if ($dup = $this->ensureUniqueMasterName('purchase_units', $validated['name'], 'Purchase unit')) {
            return $dup;
        }

        if (empty($validated['base_unit_name']) && !empty($validated['base_unit_id'])) {
            $baseUnit = ProductUnit::find($validated['base_unit_id']);
            if ($baseUnit) {
                $validated['base_unit_name'] = $baseUnit->name;
            }
        }

        $unit = PurchaseUnit::create([
            'name' => $validated['name'],
            'base_unit_id' => $validated['base_unit_id'],
            'base_unit_name' => $validated['base_unit_name'] ?? null,
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'Active',
        ]);

        $unit->load('baseUnit');
        $unit->setAttribute('products_count', 0);
        $unit->setAttribute('purchases_count', 0);

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase unit created successfully',
            'data' => $unit,
        ], 201);
    }

    public function show($id)
    {
        $unit = PurchaseUnit::with('baseUnit')->withCount(['products', 'purchaseItems'])->find($id);

        if (!$unit) {
            return response()->json([
                'status' => 'error',
                'message' => 'Purchase unit not found',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $unit,
        ]);
    }

    public function update(Request $request, $id)
    {
        $unit = PurchaseUnit::find($id);

        if (!$unit) {
            return response()->json([
                'status' => 'error',
                'message' => 'Purchase unit not found',
            ], 404);
        }

        if ($request->has('name')) {
            $request->merge([
                'name' => $this->normalizeMasterName((string) $request->input('name')),
            ]);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'base_unit_id' => 'sometimes|required|integer|exists:product_units,id',
            'base_unit_name' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if (array_key_exists('name', $validated)) {
            if ($dup = $this->ensureUniqueMasterName('purchase_units', $validated['name'], 'Purchase unit', (int) $unit->id)) {
                return $dup;
            }
        }

        if (array_key_exists('base_unit_id', $validated)) {
            if (!empty($validated['base_unit_id']) && empty($validated['base_unit_name'])) {
                $baseUnit = ProductUnit::find($validated['base_unit_id']);
                if ($baseUnit) {
                    $validated['base_unit_name'] = $baseUnit->name;
                }
            }
        }

        $oldName = $unit->name;
        DB::transaction(function () use ($unit, $validated, $oldName): void {
            $unit->update($validated);
            if (array_key_exists('name', $validated) && $oldName !== $unit->name) {
                DB::table('products')
                    ->where('purchase_unit_id', $unit->id)
                    ->update(['purchase_unit' => $unit->name]);
                DB::table('product_unit_links')
                    ->where('unit_type', 'purchase')
                    ->where('unit_id', $unit->id)
                    ->update(['unit_name' => $unit->name]);
            }
        });
        $unit->load('baseUnit');
        $liveLinkCount = DB::table('product_unit_links as pul')
            ->join('products as p', 'pul.product_id', '=', 'p.id')
            ->where('pul.unit_type', 'purchase')
            ->where('pul.unit_id', $unit->id)
            ->where('pul.is_active', true)
            ->whereNull('p.deleted_at')
            ->distinct('pul.product_id')
            ->count('pul.product_id');
        $livePurchasesCount = DB::table('purchase_items as li')
            ->join('purchases as p', 'li.purchase_id', '=', 'p.id')
            ->where('li.unit_id', $unit->id)
            ->whereNotIn('p.status', ['Cancelled', 'Void', 'Voided'])
            ->count();
        $unit->setAttribute('products_count', max($unit->products()->count(), (int) $liveLinkCount));
        $unit->setAttribute('purchases_count', (int) $livePurchasesCount);

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase unit updated successfully',
            'data' => $unit,
        ]);
    }

    public function toggleStatus($id)
    {
        $unit = PurchaseUnit::find($id);

        if (!$unit) {
            return response()->json([
                'status' => 'error',
                'message' => 'Purchase unit not found',
            ], 404);
        }

        $nextStatus = strtolower($unit->status) === 'active' ? 'Inactive' : 'Active';
        $unit->status = $nextStatus;
        $unit->save();
        $unit->load('baseUnit');

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => "Purchase unit status updated to {$nextStatus}",
            'data' => $unit,
        ]);
    }

    public function destroy($id)
    {
        $unit = PurchaseUnit::find($id);

        if (!$unit) {
            return response()->json([
                'status' => 'error',
                'message' => 'Purchase unit not found',
            ], 404);
        }

        // Senior Accountant & Business Analyst Safeguard:
        // Check active non-deleted product dependencies and non-cancelled purchase ledger items.
        $liveLinkCount = DB::table('product_unit_links as pul')
            ->join('products as p', 'pul.product_id', '=', 'p.id')
            ->where('pul.unit_type', 'purchase')
            ->where('pul.unit_id', $unit->id)
            ->where('pul.is_active', true)
            ->whereNull('p.deleted_at')
            ->distinct('pul.product_id')
            ->count('pul.product_id');
        $productsCount = max($unit->products()->count(), (int) $liveLinkCount);
        $purchasesCount = (int) DB::table('purchase_items as li')
            ->join('purchases as p', 'li.purchase_id', '=', 'p.id')
            ->where('li.unit_id', $unit->id)
            ->whereNotIn('p.status', ['Cancelled', 'Void', 'Voided'])
            ->count();

        if ($productsCount > 0 || $purchasesCount > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot delete purchase unit '{$unit->name}'. It is currently linked to {$productsCount} active product(s) and {$purchasesCount} purchase invoice line item(s). Please reassign or remove these dependencies first to preserve procurement audit trails, accounts payable ledgers, and inventory valuation formulas.",
                'products_count' => $productsCount,
                'purchases_count' => $purchasesCount,
            ], 422);
        }

        $unit->delete();

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase unit deleted successfully',
        ]);
    }
}

