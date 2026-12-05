<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductVariantResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if ($request->attributes->has('_can_view_cost')) {
            $canViewCost = (bool)$request->attributes->get('_can_view_cost');
        } else {
            $canViewCost = app(\App\Services\PurchaseAccountingService::class)->canViewCost($request);
        }

        $isCompactList = $request->boolean('compact_list')
            && !$request->boolean('is_pos')
            && !$request->filled('for_pos')
            && !$request->boolean('all_pages');

        $warehouseParam = $request->input('warehouse_id') ?? $request->input('outlet_id');
        $warehouseId = ($warehouseParam && $warehouseParam !== 'All' && $warehouseParam !== 'all')
            ? (int)$warehouseParam
            : null;

        $stockQty = 0.0;
        if (array_key_exists('warehouse_stock', $this->resource->getAttributes()) && $this->warehouse_stock !== null) {
            $stockQty = (float) $this->warehouse_stock;
        } elseif ($this->relationLoaded('stockBalances')) {
            if ($warehouseId !== null) {
                $stockQty = (float) $this->stockBalances->where('warehouse_id', $warehouseId)->sum('quantity');
            } else {
                $stockQty = (float) $this->stockBalances->sum('quantity');
            }
        }

        $base = [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'name' => $this->name,
            'sku' => $this->sku,
            'barcode' => $this->barcode,
            'cost_price' => $canViewCost ? (float) $this->cost_price : null,
            'selling_price' => (float) $this->selling_price,
            'wholesale_price' => (float) ($this->wholesale_price ?? 0.0),
            'is_active' => (bool) $this->is_active,
            'sort_order' => $this->sort_order,
            'image_url' => $this->image_url,
            'stock_quantity' => $stockQty,
            'values' => $this->relationLoaded('values') && $this->values ? $this->values->map(function ($val) {
                return [
                    'attribute_name' => $val->attribute_name,
                    'attribute_value' => $val->attribute_value,
                ];
            }) : [],
        ];

        if ($isCompactList) {
            return $base;
        }

        $attrs = $this->resource->getAttributes();
        $variantCostValue = null;
        $variantFifoUnitCost = null;
        if ($canViewCost) {
            if (array_key_exists('_inventory_cost_value', $attrs) && $attrs['_inventory_cost_value'] !== null) {
                $variantCostValue = round((float) $attrs['_inventory_cost_value'], 2);
                $variantFifoUnitCost = round((float) ($attrs['_fifo_unit_cost'] ?? $this->cost_price), 4);
            } else {
                $variantCostValue = round(max(0.0, $stockQty) * (float) $this->cost_price, 2);
                $variantFifoUnitCost = round((float) $this->cost_price, 4);
            }
        }

        $primaryRetail = (float) ($this->selling_price ?? 0.0);
        if ($primaryRetail <= 0 && is_array($this->retail_prices) && !empty($this->retail_prices)) {
            $primaryRetail = (float) $this->retail_prices[0];
        }
        $primaryWholesale = (float) ($this->wholesale_price ?? 0.0);
        if ($primaryWholesale <= 0 && is_array($this->wholesale_prices) && !empty($this->wholesale_prices)) {
            $primaryWholesale = (float) $this->wholesale_prices[0];
        }

        return array_merge($base, [
            'selling_price' => $primaryRetail,
            'retail_price' => $primaryRetail,
            'retail_prices' => $primaryRetail > 0 ? [$primaryRetail] : [],
            'selling_prices' => $primaryRetail > 0 ? [$primaryRetail] : [],
            'wholesale_price' => $primaryWholesale,
            'wholesale_prices' => $primaryWholesale > 0 ? [$primaryWholesale] : [],
            'inventory_cost_value' => $variantCostValue,
            'fifo_unit_cost' => $variantFifoUnitCost,
            'imageUrl' => $this->image_url,
            'stockQuantity' => $stockQty,
            'warehouse_stocks' => $this->relationLoaded('stockBalances')
                ? $this->stockBalances->sortBy('warehouse_id')->map(fn ($sb) => [
                    'warehouse_id' => (int)$sb->warehouse_id,
                    'warehouse_name' => ($sb->relationLoaded('warehouse') && $sb->warehouse)
                        ? (string)$sb->warehouse->name
                        : '',
                    'product_variant_id' => (int)$this->id,
                    'quantity' => (float)$sb->quantity,
                ])->values()
                : [],
        ]);
    }
}