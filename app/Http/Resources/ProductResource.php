<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if ($request->attributes->has('_can_view_cost')) {
            $canViewCost = (bool) $request->attributes->get('_can_view_cost');
        } else {
            $canViewCost = app(\App\Services\PurchaseAccountingService::class)->canViewCost($request);
            $request->attributes->set('_can_view_cost', $canViewCost);
        }

        $primaryImgUrl = (string)($this->image_url ?? '');
        if ($this->relationLoaded('primaryImage') && $this->primaryImage) {
            $primaryImgUrl = $this->primaryImage->url;
        } elseif ($this->relationLoaded('images')) {
            $primaryImg = $this->images->firstWhere('is_primary', true);
            if ($primaryImg) {
                $primaryImgUrl = $primaryImg->url;
            }
        }

        $unitLinks = $this->relationLoaded('unitLinks')
            ? $this->unitLinks->where('is_active', true)->values()
            : collect();
        $serializedUnitLinks = $unitLinks->map(function ($link) {
            return [
                'id' => is_array($link) ? ($link['id'] ?? null) : $link->id,
                'product_variant_id' => is_array($link) ? ($link['product_variant_id'] ?? null) : $link->product_variant_id,
                'unit_type' => is_array($link) ? ($link['unit_type'] ?? '') : $link->unit_type,
                'unit_id' => is_array($link) ? ($link['unit_id'] ?? null) : $link->unit_id,
                'unit_name' => is_array($link) ? ($link['unit_name'] ?? '') : $link->unit_name,
                'conversion_rate' => (float)(is_array($link) ? ($link['conversion_rate'] ?? 1) : $link->conversion_rate),
                'is_default' => (bool)(is_array($link) ? ($link['is_default'] ?? false) : $link->is_default),
                'is_active' => (bool)(is_array($link) ? ($link['is_active'] ?? true) : $link->is_active),
            ];
        })->values();

        // Details/Edit loads the relation and receives the actual links. The
        // list endpoint omits it to avoid transferring two links per row.
        if ($this->relationLoaded('unitLinks') && $serializedUnitLinks->isEmpty()) {
            $serializedUnitLinks = collect([
                [
                    'id' => null,
                    'product_variant_id' => null,
                    'unit_type' => 'purchase',
                    'unit_id' => $this->purchase_unit_id,
                    'unit_name' => $this->purchase_unit ?: ($this->unit_name ?: 'Piece'),
                    'conversion_rate' => 1.0,
                    'is_default' => true,
                    'is_active' => true,
                ],
                [
                    'id' => null,
                    'product_variant_id' => null,
                    'unit_type' => 'sale',
                    'unit_id' => $this->sale_unit_id,
                    'unit_name' => $this->sale_unit ?: ($this->unit_name ?: 'Piece'),
                    'conversion_rate' => 1.0,
                    'is_default' => true,
                    'is_active' => true,
                ],
            ]);
        }

        $stockBalancesLoaded = $this->relationLoaded('stockBalances');
        $variantsLoaded = $this->relationLoaded('variants');
        $variantsMap = $variantsLoaded
            ? $this->variants->pluck('name', 'id')->toArray()
            : [];

        // Reconcile authoritative stock quantity strictly from stock_balances when loaded.
        $authoritativeStock = (float) $this->stock_quantity;
        if ($stockBalancesLoaded) {
            if ($this->has_variants && $variantsLoaded && $this->variants->isNotEmpty()) {
                $validVariantIds = $this->variants->pluck('id')->map(fn ($id) => (int) $id)->flip();
                $authoritativeStock = round((float) $this->stockBalances
                    ->filter(fn ($sb) => $sb->product_variant_id !== null && $validVariantIds->has((int) $sb->product_variant_id))
                    ->sum('quantity'), 4);
            } else {
                $authoritativeStock = round((float) $this->stockBalances->sum('quantity'), 4);
            }
        }

        // Resolve warehouse stocks using eager-loaded warehouse relation (zero extra SQL, no static cache leaks).
        $warehouseStocks = [];
        if ($stockBalancesLoaded) {
            $outletsMap = null;
            $warehouseStocks = $this->stockBalances
                ->sortBy('warehouse_id')
                ->map(function ($sb) use ($request, $variantsMap, &$outletsMap) {
                    $warehouseName = $sb->relationLoaded('warehouse') && $sb->warehouse
                        ? (string) $sb->warehouse->name
                        : null;
                    if ($warehouseName === null || $warehouseName === '') {
                        if ($outletsMap === null) {
                            $outletsMap = $request->attributes->get('_product_outlets_map');
                            if ($outletsMap === null) {
                                $outletsMap = \App\Models\Outlet::pluck('name', 'id')->toArray();
                                $request->attributes->set('_product_outlets_map', $outletsMap);
                            }
                        }
                        $warehouseName = $outletsMap[$sb->warehouse_id] ?? ('Warehouse #' . $sb->warehouse_id);
                    }
                    return [
                        'warehouse_id' => (int) $sb->warehouse_id,
                        'warehouse_name' => $warehouseName,
                        'product_variant_id' => $sb->product_variant_id ? (int) $sb->product_variant_id : null,
                        'variant_name' => $sb->product_variant_id ? ($variantsMap[$sb->product_variant_id] ?? '') : '',
                        'quantity' => (float) $sb->quantity,
                    ];
                })
                ->values()
                ->all();
        } elseif ((float) $this->stock_quantity > 0) {
            $defOutlet = $request->attributes->get('_product_default_outlet');
            if ($defOutlet === null) {
                $defOutlet = \App\Models\Outlet::where('is_active', true)->orderBy('id')->first() ?? false;
                $request->attributes->set('_product_default_outlet', $defOutlet);
            }
            $outletObj = $defOutlet ?: null;
            $warehouseStocks = [[
                'warehouse_id' => (int) ($outletObj?->id ?? 1),
                'warehouse_name' => (string) ($outletObj?->name ?? 'Main Branch Outlet'),
                'product_variant_id' => null,
                'variant_name' => '',
                'quantity' => (float) $this->stock_quantity,
            ]];
        }

        // Authoritative inventory cost valuation (RBAC-gated behind products.view_cost).
        $inventoryCostValue = null;
        $averageUnitCost = null;
        $valuationMethod = null;
        if ($canViewCost) {
            $attrs = $this->resource->getAttributes();
            if (array_key_exists('_inventory_cost_value', $attrs) && $attrs['_inventory_cost_value'] !== null) {
                $inventoryCostValue = round((float) $attrs['_inventory_cost_value'], 2);
                $averageUnitCost = round((float) ($attrs['_average_unit_cost'] ?? 0.0), 4);
                $valuationMethod = (string) ($attrs['_valuation_method'] ?? 'standard_cost');
            } else {
                $stdUnitCost = (float) ($this->cost_price ?: $this->purchase_price ?: 0.0);
                if ($this->has_variants && $variantsLoaded && $this->variants->isNotEmpty() && $stockBalancesLoaded) {
                    $sumVal = 0.0;
                    foreach ($this->variants as $v) {
                        $vQty = (float) $this->stockBalances->where('product_variant_id', $v->id)->sum('quantity');
                        $vCost = (float) ($v->cost_price ?: $stdUnitCost);
                        $sumVal += max(0.0, $vQty) * $vCost;
                    }
                    $inventoryCostValue = round($sumVal, 2);
                } else {
                    $inventoryCostValue = round(max(0.0, $authoritativeStock) * $stdUnitCost, 2);
                }
                $averageUnitCost = $authoritativeStock > 0.0001
                    ? round($inventoryCostValue / $authoritativeStock, 4)
                    : round($stdUnitCost, 4);
                $valuationMethod = 'standard_cost';
            }
        }

        $primaryRetailPrice = (float) ($this->retail_price ?: $this->selling_price ?: 0.0);
        if ($primaryRetailPrice <= 0 && is_array($this->retail_prices) && !empty($this->retail_prices)) {
            $primaryRetailPrice = (float) $this->retail_prices[0];
        }
        $primaryWholesalePrice = (float) ($this->wholesale_price ?? 0.0);
        if ($primaryWholesalePrice <= 0 && is_array($this->wholesale_prices) && !empty($this->wholesale_prices)) {
            $primaryWholesalePrice = (float) $this->wholesale_prices[0];
        }

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'name' => $this->name,
            'alternative_name' => $this->alternative_name,
            'sku' => $this->sku ?? $this->code,
            'code' => $this->code ?? $this->sku,
            'barcode' => $this->barcode,
            'barcode_symbology' => $this->barcode_symbology ?? 'CODE128',
            'category_id' => $this->category_id,
            'category_name' => $this->category_name,
            'sub_category_id' => $this->sub_category_id,
            'sub_category_name' => $this->sub_category_name,
            'brand_id' => $this->brand_id,
            'brand_name' => $this->brand_name,
            'supplier_id' => $this->supplier_id,
            'supplier_name' => $this->supplier_name,
            'base_unit_id' => $this->base_unit_id,
            'unit_name' => $this->unit_name,
            'sale_unit_id' => $this->sale_unit_id,
            'sale_unit' => $this->sale_unit,
            'purchase_unit_id' => $this->purchase_unit_id,
            'purchase_unit' => $this->purchase_unit,
            'unit_links' => $this->when(
                $this->relationLoaded('unitLinks'),
                fn () => $serializedUnitLinks,
            ),
            'cost_price' => $canViewCost ? (float) ($this->cost_price ?: $this->purchase_price) : null,
            'selling_price' => $primaryRetailPrice,
            'purchase_price' => $canViewCost ? (float) ($this->purchase_price ?: $this->cost_price) : null,
            'retail_price' => $primaryRetailPrice,
            'retail_prices' => $primaryRetailPrice > 0 ? [$primaryRetailPrice] : [],
            'selling_prices' => $primaryRetailPrice > 0 ? [$primaryRetailPrice] : [],
            'wholesale_price' => $primaryWholesalePrice,
            'wholesale_prices' => $primaryWholesalePrice > 0 ? [$primaryWholesalePrice] : [],
            'stock_quantity' => $authoritativeStock,
            'inventory_cost_value' => $inventoryCostValue,
            'average_unit_cost' => $averageUnitCost,
            'valuation_method' => $valuationMethod,
            'alert_quantity' => (float) ($this->alert_quantity ?: $this->stock_alert),
            'stock_alert' => (float) ($this->stock_alert ?: $this->alert_quantity),
            'has_variants' => (bool) $this->has_variants,
            'variants_count' => array_key_exists('variants_count', $this->attributes ?? [])
                ? (int) ($this->attributes['variants_count'] ?? 0)
                : ($variantsLoaded ? $this->variants->count() : 0),
            'variants' => $this->whenLoaded(
                'variants',
                fn () => ProductVariantResource::collection($this->variants),
            ),
            'images' => $this->whenLoaded(
                'images',
                fn () => $this->images->map(function ($img) {
                    return [
                        'id' => $img->id,
                        'url' => $img->url,
                        'is_primary' => (bool) $img->is_primary,
                        'sort_order' => $img->sort_order,
                    ];
                }),
            ),
            'image_url' => $primaryImgUrl,
            'primary_image_url' => $primaryImgUrl,
            'warehouse_stocks' => $warehouseStocks,
            'note' => $this->note ?? $this->description,
            'description' => $this->description ?? $this->note,
            'status' => $this->status ?? ($this->is_active ? 'Active' : 'Inactive'),
            'is_active' => (bool) $this->is_active,
            'added_by' => $this->added_by,
            'total_dependencies' => (int)($this->total_dependencies ?? 0),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
