<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesLinkedUnits;
use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\ProductUnit;
use App\Models\SaleUnit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SaleUnitController extends Controller
{
    use PaginatesLinkedUnits;
    use ValidatesUniqueMasterName;

    private const CACHE_KEY = 'api_sale_units_list';
    private const CACHE_TTL_SECONDS = 300;
    private const LISTING_CONFIG = [
        'table' => 'sale_units',
        'alias' => 'su',
        'productFk' => 'sale_unit_id',
        'linkType' => 'sale',
        'itemsTable' => 'sale_items',
        'itemsCountField' => 'sales_count',
        'legacyItemsCountField' => 'sale_items_count',
        'usageSortKey' => 'sales',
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

        if ($dup = $this->ensureUniqueMasterName('sale_units', $validated['name'], 'Sale unit')) {
            return $dup;
        }

        if (empty($validated['base_unit_name']) && !empty($validated['base_unit_id'])) {
            $baseUnit = ProductUnit::find($validated['base_unit_id']);
            if ($baseUnit) {
                $validated['base_unit_name'] = $baseUnit->name;
            }
        }

        $unit = SaleUnit::create([
            'name' => $validated['name'],
            'base_unit_id' => $validated['base_unit_id'],
            'base_unit_name' => $validated['base_unit_name'] ?? null,
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'Active',
        ]);

        $unit->load('baseUnit');
        $unit->setAttribute('products_count', 0);
        $unit->setAttribute('sales_count', 0);

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Sale unit created successfully',
            'data' => $unit,
        ], 201);
    }

    public function show($id)
    {
        $unit = SaleUnit::with('baseUnit')->withCount(['products', 'saleItems'])->find($id);

        if (!$unit) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sale unit not found',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $unit,
        ]);
    }

    public function update(Request $request, $id)
    {
        $unit = SaleUnit::find($id);

        if (!$unit) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sale unit not found',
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
            if ($dup = $this->ensureUniqueMasterName('sale_units', $validated['name'], 'Sale unit', (int) $unit->id)) {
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
                    ->where('sale_unit_id', $unit->id)
                    ->update(['sale_unit' => $unit->name]);
                DB::table('product_unit_links')
                    ->where('unit_type', 'sale')
                    ->where('unit_id', $unit->id)
                    ->update(['unit_name' => $unit->name]);
            }
        });
        $unit->load('baseUnit');
        $liveLinkCount = DB::table('product_unit_links as pul')
            ->join('products as p', 'pul.product_id', '=', 'p.id')
            ->where('pul.unit_type', 'sale')
            ->where('pul.unit_id', $unit->id)
            ->where('pul.is_active', true)
            ->whereNull('p.deleted_at')
            ->distinct('pul.product_id')
            ->count('pul.product_id');
        $liveSalesCount = DB::table('sale_items as li')
            ->join('sales as s', 'li.sale_id', '=', 's.id')
            ->where('li.unit_id', $unit->id)
            ->whereNotIn('s.status', ['Cancelled', 'Void', 'Voided'])
            ->count();
        $unit->setAttribute('products_count', max($unit->products()->count(), (int) $liveLinkCount));
        $unit->setAttribute('sales_count', (int) $liveSalesCount);

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Sale unit updated successfully',
            'data' => $unit,
        ]);
    }

    public function toggleStatus($id)
    {
        $unit = SaleUnit::find($id);

        if (!$unit) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sale unit not found',
            ], 404);
        }

        $nextStatus = strtolower($unit->status) === 'active' ? 'Inactive' : 'Active';
        $unit->status = $nextStatus;
        $unit->save();
        $unit->load('baseUnit');

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => "Sale unit status updated to {$nextStatus}",
            'data' => $unit,
        ]);
    }

    public function destroy($id)
    {
        $unit = SaleUnit::find($id);

        if (!$unit) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sale unit not found',
            ], 404);
        }

        // Senior Accountant & Business Analyst Safeguard:
        // Check active non-deleted product dependencies and non-cancelled sales ledger items.
        $liveLinkCount = DB::table('product_unit_links as pul')
            ->join('products as p', 'pul.product_id', '=', 'p.id')
            ->where('pul.unit_type', 'sale')
            ->where('pul.unit_id', $unit->id)
            ->where('pul.is_active', true)
            ->whereNull('p.deleted_at')
            ->distinct('pul.product_id')
            ->count('pul.product_id');
        $productsCount = max($unit->products()->count(), (int) $liveLinkCount);
        $salesCount = (int) DB::table('sale_items as li')
            ->join('sales as s', 'li.sale_id', '=', 's.id')
            ->where('li.unit_id', $unit->id)
            ->whereNotIn('s.status', ['Cancelled', 'Void', 'Voided'])
            ->count();

        if ($productsCount > 0 || $salesCount > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot delete sale unit '{$unit->name}'. It is currently linked to {$productsCount} product(s) and {$salesCount} sales transaction line item(s). Please reassign or remove these dependencies first to preserve revenue audit trails, sales invoices, and inventory deduction ledgers.",
                'products_count' => $productsCount,
                'sales_count' => $salesCount,
            ], 422);
        }

        $unit->delete();

        $this->clearListCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Sale unit deleted successfully',
        ]);
    }
}

