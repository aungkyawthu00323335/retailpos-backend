<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductVariantValue;
use App\Models\ProductImage;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Outlet;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Setting;
use App\Models\InventoryBatch;
use App\Models\SaleItem;
use App\Models\StockAdjustmentItem;
use App\Models\StockTransferItem;
use App\Services\FifoInventoryService;
use App\Services\ImageCleanupService;
use App\Services\ProductUnitConversionService;
use App\Services\PurchaseAccountingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductCreateService
{
    /**
     * Create product with atomic transaction.
     */
    public function create(array $data, array $uploadedFiles = []): Product
    {
        $savedFilePaths = [];

        try {
            return DB::transaction(function () use ($data, $uploadedFiles, &$savedFilePaths) {
                // 1. Resolve & Auto-generate SKU & Barcode
                $sku = $data['sku'] ?? $data['code'] ?? null;
                if (is_string($sku)) {
                    $sku = trim($sku);
                    if (str_starts_with($sku, '="') && str_ends_with($sku, '"')) {
                        $sku = substr($sku, 2, -1);
                    } elseif (str_starts_with($sku, '=')) {
                        $sku = trim(ltrim($sku, '='), '"\'');
                    }
                }
                if (empty($sku) || !empty($data['auto_generate_sku'])) {
                    $sku = $this->generateNextSku();
                }

                $barcode = $data['barcode'] ?? null;
                if (is_string($barcode)) {
                    $barcode = trim($barcode);
                    if (str_starts_with($barcode, '="') && str_ends_with($barcode, '"')) {
                        $barcode = substr($barcode, 2, -1);
                    } elseif (str_starts_with($barcode, '=')) {
                        $barcode = trim(ltrim($barcode, '='), '"\'');
                    }
                }
                if (empty($barcode) && !empty($data['auto_generate_barcode'])) {
                    $barcode = $this->generateNextBarcode();
                }

                $costPrice = isset($data['cost_price']) ? (float)$data['cost_price'] : (isset($data['purchase_price']) ? (float)$data['purchase_price'] : 0.0);
                $sellingPrice = isset($data['selling_price']) ? (float)$data['selling_price'] : (isset($data['retail_price']) ? (float)$data['retail_price'] : 0.0);
                $rawRetailPrices = $data['retail_prices'] ?? $data['selling_prices'] ?? null;
                $parsedRetailPrices = is_array($rawRetailPrices)
                    ? array_values(array_filter(array_map('floatval', $rawRetailPrices), fn($p) => $p > 0))
                    : [];
                if ($sellingPrice <= 0 && !empty($parsedRetailPrices)) {
                    $sellingPrice = (float)$parsedRetailPrices[0];
                }
                // Strictly single retail price per product (no multi-tier 2nd/3rd prices)
                $retailPrices = $sellingPrice > 0 ? [$sellingPrice] : [];

                $wholesalePrice = isset($data['wholesale_price']) ? (float)$data['wholesale_price'] : 0.0;
                $parsedWholesalePrices = isset($data['wholesale_prices']) && is_array($data['wholesale_prices'])
                    ? array_values(array_filter(array_map('floatval', $data['wholesale_prices']), fn($p) => $p > 0))
                    : [];
                if ($wholesalePrice <= 0 && !empty($parsedWholesalePrices)) {
                    $wholesalePrice = (float)$parsedWholesalePrices[0];
                }
                // Strictly single wholesale price per product
                $wholesalePrices = $wholesalePrice > 0 ? [$wholesalePrice] : [];

                $stockAlert = isset($data['stock_alert']) ? (float)$data['stock_alert'] : (isset($data['alert_quantity']) ? (float)$data['alert_quantity'] : 10.0);
                $hasVariants = !empty($data['has_variants']);
                $isActive = isset($data['is_active']) ? (bool)$data['is_active'] : (isset($data['status']) ? $data['status'] === 'Active' : true);
                $refs = $this->reconcileMasterReferences($data);

                // 2. Create Base Product
                $product = Product::create([
                    'uuid' => (string) Str::uuid(),
                    'code' => $sku,
                    'sku' => $sku,
                    'barcode' => $barcode,
                    'barcode_symbology' => $data['barcode_symbology'] ?? 'CODE128',
                    'name' => $data['name'],
                    'alternative_name' => $data['alternative_name'] ?? null,
                    'category_id' => $refs['category_id'],
                    'category_name' => $refs['category_name'] ?? 'General',
                    'sub_category_id' => $refs['sub_category_id'],
                    'sub_category_name' => $refs['sub_category_name'],
                    'brand_id' => $refs['brand_id'],
                    'brand_name' => $refs['brand_name'] ?? 'Generic',
                    'supplier_id' => $refs['supplier_id'],
                    'supplier_name' => $refs['supplier_name'],
                    'base_unit_id' => $refs['base_unit_id'],
                    'unit_name' => $refs['unit_name'] ?? 'Piece',
                    'sale_unit_id' => $refs['sale_unit_id'],
                    'sale_unit' => $refs['sale_unit'] ?? ($refs['unit_name'] ?? 'Piece'),
                    'purchase_unit_id' => $refs['purchase_unit_id'],
                    'purchase_unit' => $refs['purchase_unit'] ?? ($refs['unit_name'] ?? 'Piece'),
                    'cost_price' => $costPrice,
                    'purchase_price' => $costPrice,
                    'selling_price' => $sellingPrice,
                    'retail_price' => $sellingPrice,
                    'retail_prices' => $retailPrices,
                    'wholesale_price' => $wholesalePrice,
                    'wholesale_prices' => $wholesalePrices,
                    'dine_in_price' => $sellingPrice,
                    'take_away_price' => $sellingPrice,
                    'delivery_price' => $sellingPrice,
                    'stock_quantity' => 0.0,
                    'alert_quantity' => $stockAlert,
                    'stock_alert' => $stockAlert,
                    'low_qty' => $stockAlert,
                    'has_variants' => $hasVariants,
                    'image_url' => $data['image_url'] ?? '',
                    'description' => $data['note'] ?? $data['description'] ?? '',
                    'note' => $data['note'] ?? $data['description'] ?? '',
                    'status' => $isActive ? 'Active' : 'Inactive',
                    'is_active' => $isActive,
                    'added_by' => $data['added_by'] ?? auth()->user()?->name ?? 'System',
                    'created_by' => auth()->id(),
                ]);
                $this->recordHighWaterSku((string) $sku);

                // 3. Process Product Variants if Variable Product
                $createdVariants = [];
                if ($hasVariants && !empty($data['variants']) && is_array($data['variants'])) {
                    $sortOrder = 0;
                    foreach ($data['variants'] as $vData) {
                        $vSku = $vData['sku'] ?? ($sku . '-' . Str::slug($vData['name']));
                        if (empty($vSku)) {
                            $vSku = $this->generateNextSku();
                        }
                        $vBarcode = $vData['barcode'] ?? null;
                        if (empty($vBarcode) && !empty($vData['auto_generate_barcode'])) {
                            $vBarcode = $this->generateNextBarcode();
                        }
                        $vCost = isset($vData['cost_price']) ? (float)$vData['cost_price'] : $costPrice;
                        $vPrice = isset($vData['selling_price']) ? (float)$vData['selling_price'] : (isset($vData['retail_price']) ? (float)$vData['retail_price'] : $sellingPrice);
                        $vRawRetailPrices = $vData['retail_prices'] ?? $vData['selling_prices'] ?? null;
                        $vParsedRetail = is_array($vRawRetailPrices)
                            ? array_values(array_filter(array_map('floatval', $vRawRetailPrices), fn($p) => $p > 0))
                            : [];
                        if ($vPrice <= 0 && !empty($vParsedRetail)) {
                            $vPrice = (float)$vParsedRetail[0];
                        }
                        $vRetailPrices = $vPrice > 0 ? [$vPrice] : [];

                        $vWholesale = isset($vData['wholesale_price']) ? (float)$vData['wholesale_price'] : $wholesalePrice;
                        $vParsedWholesale = isset($vData['wholesale_prices']) && is_array($vData['wholesale_prices'])
                            ? array_values(array_filter(array_map('floatval', $vData['wholesale_prices']), fn($p) => $p > 0))
                            : [];
                        if ($vWholesale <= 0 && !empty($vParsedWholesale)) {
                            $vWholesale = (float)$vParsedWholesale[0];
                        }
                        $vWholesalePrices = $vWholesale > 0 ? [$vWholesale] : [];
                        $vActive = isset($vData['is_active']) ? (bool)$vData['is_active'] : true;

                        $variant = ProductVariant::create([
                            'product_id' => $product->id,
                            'name' => $vData['name'],
                            'sku' => $vSku,
                            'barcode' => $vBarcode,
                            'cost_price' => $vCost,
                            'selling_price' => $vPrice,
                            'retail_prices' => $vRetailPrices,
                            'wholesale_price' => $vWholesale,
                            'wholesale_prices' => $vWholesalePrices,
                            'is_active' => $vActive,
                            'sort_order' => $sortOrder++,
                            'image_url' => $vData['image_url'] ?? null,
                        ]);

                        // Link attribute values
                        $rawAttrVals = $vData['attribute_values'] ?? $vData['values'] ?? [];
                        if (!empty($rawAttrVals) && is_array($rawAttrVals)) {
                            foreach ($rawAttrVals as $attrVal) {
                                ProductVariantValue::create([
                                    'product_variant_id' => $variant->id,
                                    'attribute_name' => is_array($attrVal) ? ($attrVal['attribute_name'] ?? 'Variation') : 'Variation',
                                    'attribute_value' => is_array($attrVal) ? ($attrVal['attribute_value'] ?? '') : (string)$attrVal,
                                ]);
                            }
                        }

                        $createdVariants[$vSku] = $variant;
                    }
                }

                $unitLinks = $data['unit_links'] ?? [];
                if (!is_array($unitLinks) || empty($unitLinks)) {
                    $unitLinks = [
                        [
                            'unit_type' => 'purchase',
                            'unit_id' => $data['purchase_unit_id'] ?? null,
                            'unit_name' => $data['purchase_unit'] ?? ($data['unit_name'] ?? 'Piece'),
                            'conversion_rate' => 1,
                            'is_default' => true,
                        ],
                        [
                            'unit_type' => 'sale',
                            'unit_id' => $data['sale_unit_id'] ?? null,
                            'unit_name' => $data['sale_unit'] ?? ($data['unit_name'] ?? 'Piece'),
                            'conversion_rate' => 1,
                            'is_default' => true,
                        ],
                    ];
                }
                app(ProductUnitConversionService::class)->syncProductLinks($product, $unitLinks, $createdVariants);

                // 4. Process Images
                $primaryIdx = (int) ($data['primary_image_index'] ?? 0);
                $imgSort = 0;

                // Handle file uploads if any
                if (!empty($uploadedFiles)) {
                    foreach ($uploadedFiles as $idx => $file) {
                        if ($file && $file->isValid()) {
                            $path = $file->store('products', 'public');
                            $savedFilePaths[] = $path;

                            ProductImage::create([
                                'product_id' => $product->id,
                                'disk' => 'public',
                                'path' => $path,
                                'original_name' => $file->getClientOriginalName(),
                                'is_primary' => ($idx === $primaryIdx),
                                'sort_order' => $imgSort++,
                            ]);
                        }
                    }
                } elseif (!empty($data['images']) && is_array($data['images'])) {
                    foreach (array_values($data['images']) as $idx => $image) {
                        $url = is_array($image) ? ($image['url'] ?? '') : (string)$image;
                        $url = trim((string)$url);
                        if ($url === '') continue;
                        ProductImage::create([
                            'product_id' => $product->id,
                            'disk' => 'public',
                            'path' => $url,
                            'original_name' => 'remote_image',
                            'is_primary' => $idx === (int)($data['primary_image_index'] ?? 0),
                            'sort_order' => $idx,
                        ]);
                    }
                } elseif (!empty($data['image_url'])) {
                    ProductImage::create([
                        'product_id' => $product->id,
                        'disk' => 'public',
                        'path' => $data['image_url'],
                        'original_name' => 'remote_image',
                        'is_primary' => true,
                        'sort_order' => 0,
                    ]);
                }

                // 5. Process Opening Stocks, Stock Movements & Auto-Create Purchases
                $totalStock = 0.0;
                $defaultWarehouse = Outlet::orderBy('id')->first();
                $defaultWarehouseId = $defaultWarehouse?->id;
                $unitService = app(ProductUnitConversionService::class);

                // Group entries by warehouse
                $warehouseGroups = [];

                if (!empty($data['opening_stocks']) && is_array($data['opening_stocks'])) {
                    foreach ($data['opening_stocks'] as $stockEntry) {
                        $qty = (float) ($stockEntry['quantity'] ?? 0);
                        if ($qty <= 0) continue;

                        $wId = !empty($stockEntry['warehouse_id'])
                            ? (int)$stockEntry['warehouse_id']
                            : $defaultWarehouseId;
                        if (!$wId) {
                            throw new \RuntimeException('A warehouse is required for opening stock.');
                        }

                        $variantSku = $stockEntry['variant_sku'] ?? null;
                        $vId = null;
                        $variantModel = null;

                        if ($variantSku && isset($createdVariants[$variantSku])) {
                            $variantModel = $createdVariants[$variantSku];
                            $vId = $variantModel->id;
                        }

                        $resolvedUnit = $unitService->resolve(
                            $product,
                            $stockEntry['unit_type'] ?? 'purchase',
                            isset($stockEntry['unit_id']) ? (int)$stockEntry['unit_id'] : null,
                            $stockEntry['unit_name'] ?? null,
                            $vId
                        );
                        $conversionRate = (float)($resolvedUnit['conversion_rate'] > 0 ? $resolvedUnit['conversion_rate'] : 1.0);
                        $baseQty = $unitService->baseQuantity($qty, $conversionRate);

                        // Determine base unit cost & packaging unit cost:
                        // Product/variant cost_price is ALWAYS stored in canonical base unit.
                        // Never divide base cost_price by conversion_rate (only divide an explicit packaging unit_cost).
                        if (isset($stockEntry['unit_cost']) && (float)$stockEntry['unit_cost'] > 0) {
                            $purchaseUnitCost = (float)$stockEntry['unit_cost'];
                            $baseUnitCost = $conversionRate > 0 ? round($purchaseUnitCost / $conversionRate, 8) : $purchaseUnitCost;
                        } else {
                            $baseUnitCost = $variantModel && $variantModel->cost_price > 0
                                ? (float)$variantModel->cost_price
                                : (float)$costPrice;
                            $purchaseUnitCost = round($baseUnitCost * $conversionRate, 4);
                        }

                        if (!isset($warehouseGroups[$wId])) {
                            $warehouseObj = Outlet::find($wId);
                            $wName = $stockEntry['warehouse_name'] ?? ($warehouseObj?->name ?? 'Main Warehouse');
                            $warehouseGroups[$wId] = [
                                'warehouse_id' => $wId,
                                'warehouse_name' => $wName,
                                'items' => [],
                            ];
                        }

                        // Create/Update StockBalance in the canonical base unit.
                        $balance = StockBalance::where('warehouse_id', $wId)
                            ->where('product_id', $product->id)
                            ->where('product_variant_id', $vId)
                            ->first();

                        if ($balance) {
                            $balance->quantity = round((float)$balance->quantity + $baseQty, 4);
                            $balance->save();
                        } else {
                            $balance = StockBalance::create([
                                'warehouse_id' => $wId,
                                'product_id' => $product->id,
                                'product_variant_id' => $vId,
                                'quantity' => $baseQty,
                            ]);
                        }

                        $warehouseGroups[$wId]['items'][] = [
                            'product_id' => $product->id,
                            'product_variant_id' => $vId,
                            'variant_sku' => $variantSku,
                            'product_code' => $variantModel?->sku ?? $product->code,
                            'product_name' => $variantModel ? ($product->name . ' (' . $variantModel->name . ')') : $product->name,
                            'unit_id' => $resolvedUnit['unit_id'],
                            'unit_name' => $resolvedUnit['unit_name'],
                            'conversion_rate' => $conversionRate,
                            'quantity' => $qty,
                            'base_quantity' => $baseQty,
                            'unit_cost' => $purchaseUnitCost,
                            'base_unit_cost' => $baseUnitCost,
                            'subtotal' => round($baseUnitCost * $baseQty, 2),
                            'balance_after' => (float)$balance->quantity,
                        ];

                        $totalStock += $baseQty;
                    }
                } elseif (!empty($data['stock_quantity'])) {
                    $qty = (float) $data['stock_quantity'];
                    if ($qty > 0) {
                        $wId = !empty($data['warehouse_id']) ? (int)$data['warehouse_id'] : $defaultWarehouseId;
                        if (!$wId) {
                            throw new \RuntimeException('A warehouse is required for opening stock.');
                        }
                        $warehouseObj = Outlet::find($wId);
                        $wName = $data['warehouse_name'] ?? ($warehouseObj?->name ?? 'Main Warehouse');

                        $stockUnitType = strtolower(trim((string)($data['stock_unit_type'] ?? 'base')));
                        $resolvedUnit = $unitService->resolve(
                            $product,
                            in_array($stockUnitType, ['base', 'purchase', 'sale'], true) ? $stockUnitType : 'base',
                            $stockUnitType === 'purchase' && isset($data['purchase_unit_id']) ? (int)$data['purchase_unit_id'] : $product->base_unit_id,
                            $stockUnitType === 'purchase' ? ($data['purchase_unit'] ?? null) : ($product->unit_name ?: 'Piece'),
                            null
                        );
                        $conversionRate = (float)($resolvedUnit['conversion_rate'] > 0 ? $resolvedUnit['conversion_rate'] : 1.0);
                        $baseQty = $unitService->baseQuantity($qty, $conversionRate);
                        $baseUnitCost = (float)$costPrice;
                        $purchaseUnitCost = round($baseUnitCost * $conversionRate, 4);

                        $warehouseGroups[$wId] = [
                            'warehouse_id' => $wId,
                            'warehouse_name' => $wName,
                            'items' => [],
                        ];

                        if ($hasVariants && !empty($createdVariants)) {
                            $vCount = count($createdVariants);
                            $qtyPerVar = round($qty / $vCount, 4);
                            $baseQtyPerVar = round($baseQty / $vCount, 4);
                            $vIdx = 0;
                            foreach ($createdVariants as $vSku => $vModel) {
                                $isLast = ($vIdx === $vCount - 1);
                                $vBaseQty = $isLast ? ($baseQty - ($baseQtyPerVar * ($vCount - 1))) : $baseQtyPerVar;
                                $vQty = $isLast ? ($qty - ($qtyPerVar * ($vCount - 1))) : $qtyPerVar;
                                $vIdx++;
                                $vBaseCost = $vModel->cost_price > 0 ? (float)$vModel->cost_price : $baseUnitCost;
                                $vUnitCost = round($vBaseCost * $conversionRate, 4);

                                $warehouseGroups[$wId]['items'][] = [
                                    'product_id' => $product->id,
                                    'product_variant_id' => $vModel->id,
                                    'variant_sku' => $vModel->sku,
                                    'product_code' => $vModel->sku,
                                    'product_name' => $product->name . ' (' . $vModel->name . ')',
                                    'unit_id' => $resolvedUnit['unit_id'],
                                    'unit_name' => $resolvedUnit['unit_name'],
                                    'conversion_rate' => $conversionRate,
                                    'quantity' => $vQty,
                                    'base_quantity' => $vBaseQty,
                                    'unit_cost' => $vUnitCost,
                                    'base_unit_cost' => $vBaseCost,
                                    'subtotal' => round($vBaseCost * $vBaseQty, 2),
                                    'balance_after' => $vBaseQty,
                                ];

                                StockBalance::create([
                                    'warehouse_id' => $wId,
                                    'product_id' => $product->id,
                                    'product_variant_id' => $vModel->id,
                                    'quantity' => $vBaseQty,
                                ]);
                            }
                        } else {
                            $warehouseGroups[$wId]['items'][] = [
                                'product_id' => $product->id,
                                'product_variant_id' => null,
                                'variant_sku' => null,
                                'product_code' => $product->code,
                                'product_name' => $product->name,
                                'unit_id' => $resolvedUnit['unit_id'],
                                'unit_name' => $resolvedUnit['unit_name'],
                                'conversion_rate' => $conversionRate,
                                'quantity' => $qty,
                                'base_quantity' => $baseQty,
                                'unit_cost' => $purchaseUnitCost,
                                'base_unit_cost' => $baseUnitCost,
                                'subtotal' => round($baseUnitCost * $baseQty, 2),
                                'balance_after' => $baseQty,
                            ];

                            StockBalance::create([
                                'warehouse_id' => $wId,
                                'product_id' => $product->id,
                                'product_variant_id' => null,
                                'quantity' => $baseQty,
                            ]);
                        }

                        $totalStock = $baseQty;
                    }
                }

                // Auto-create Purchase Order and StockMovements per warehouse
                foreach ($warehouseGroups as $wId => $wGroup) {
                    if (empty($wGroup['items'])) continue;

                    $grandTotal = 0.0;
                    foreach ($wGroup['items'] as $item) {
                        $grandTotal += (float)$item['subtotal'];
                    }

                    $refNo = Purchase::generateNextNumericReference();

                    $supplierName = !empty($product->supplier_name) ? $product->supplier_name : 'Opening Stock';

                    $openingTimestamp = now()->format('Y-m-d H:i:s');
                    $purchase = Purchase::create([
                        'reference_no'   => $refNo,
                        'supplier_id'    => $product->supplier_id,
                        'supplier_name'  => $supplierName,
                        'warehouse_id'   => $wGroup['warehouse_id'],
                        'warehouse_name' => $wGroup['warehouse_name'],
                        'date'           => $openingTimestamp,
                        'status'         => 'Received',
                        'tax_rate'       => 0.0,
                        'tax_amount'     => 0.0,
                        'discount'       => 0.0,
                        'shipping'       => 0.0,
                        'grand_total'    => $grandTotal,
                        'paid_amount'    => $grandTotal,
                        'due_amount'     => 0.0,
                        'payment_status' => 'Paid',
                        'payment_type'   => 'Opening Stock',
                        'notes'          => 'Initial Opening Stock from Product Creation: ' . $product->name,
                        'created_by'     => $product->added_by ?: (auth()->user()?->name ?: 'Admin User'),
                    ]);

                    $fifoService = app(FifoInventoryService::class);
                    foreach ($wGroup['items'] as $itemData) {
                        $purchaseItem = PurchaseItem::create([
                            'purchase_id'        => $purchase->id,
                            'product_id'         => $itemData['product_id'],
                            'product_variant_id' => $itemData['product_variant_id'],
                            'unit_id'            => $itemData['unit_id'],
                            'unit_name'          => $itemData['unit_name'],
                            'conversion_rate'    => $itemData['conversion_rate'],
                            'product_code'       => $itemData['product_code'],
                            'product_name'       => $itemData['product_name'],
                            'unit_cost'          => $itemData['unit_cost'],
                            'base_unit_cost'     => $itemData['base_unit_cost'],
                            'quantity'           => $itemData['quantity'],
                            'base_quantity'      => $itemData['base_quantity'],
                            'tax'                => 0.0,
                            'discount'           => 0.0,
                            'subtotal'           => $itemData['subtotal'],
                        ]);

                        if ((float)$itemData['base_quantity'] > 0.0001) {
                            $fifoService->recordBatch(
                                warehouseId:     (int)$wGroup['warehouse_id'],
                                productId:       (int)$itemData['product_id'],
                                variantId:       !empty($itemData['product_variant_id']) ? (int)$itemData['product_variant_id'] : null,
                                baseQuantity:    (float)$itemData['base_quantity'],
                                baseUnitCost:    (float)$itemData['base_unit_cost'],
                                sourceType:      'opening_stock',
                                sourceReference: $refNo,
                                receivedDate:    $openingTimestamp,
                                purchaseItemId:  (int)$purchaseItem->id,
                                createdBy:       auth()->id(),
                                notes:           'Initial Opening Stock from Product Creation: ' . $product->name
                            );
                        }

                        $smData = [
                            'warehouse_id'       => $wGroup['warehouse_id'],
                            'product_id'         => $itemData['product_id'],
                            'product_variant_id' => $itemData['product_variant_id'],
                            'movement_type'      => 'opening_stock',
                            'reference_type'     => 'purchase',
                            'reference_id'       => (string) $purchase->id,
                            'quantity_in'        => $itemData['base_quantity'],
                            'quantity_out'       => 0.0,
                            'balance_after'      => $itemData['balance_after'] ?? $itemData['base_quantity'],
                            'created_by'         => auth()->id(),
                            'note'               => 'Initial Opening Stock from Product Create (PO: ' . $refNo . ')',
                            'created_at'         => now(),
                        ];
                        if (Schema::hasColumn('stock_movements', 'unit_cost')) {
                            $smData['unit_cost'] = round((float)$itemData['base_unit_cost'], 4);
                        }
                        StockMovement::create($smData);
                    }
                }

                $product->stock_quantity = $totalStock;
                $product->save();

                if (!empty($warehouseGroups)) {
                    DB::afterCommit(static function () {
                        app(PurchaseAccountingService::class)->invalidateAllCaches();
                    });
                }

                return $product->load([
                    'variants.values',
                    'images',
                    'unitLinks',
                    'stockBalances:id,product_id,product_variant_id,warehouse_id,quantity',
                    'stockBalances.warehouse:id,name,is_active',
                ]);
            });
        } catch (\Throwable $e) {
            // Clean up any uploaded files on transaction rollback
            foreach ($savedFilePaths as $path) {
                try {
                    Storage::disk('public')->delete($path);
                } catch (\Throwable $ignored) {}
            }
            throw $e;
        }
    }

    /**
     * Update a product and its complete product graph atomically.
     *
     * The Flutter edit form sends the current variants, prices, values and
     * unit links together. Keeping this operation in the same service as
     * create prevents partial updates when one child record fails.
     */
    public function update(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);

            $previousImageUrl = trim((string)($product->image_url ?? ''));
            $oldImageCandidates = [];
            if ($previousImageUrl !== '') {
                $oldImageCandidates[] = $previousImageUrl;
            }
            foreach ($product->images()->pluck('path') as $existingPath) {
                $existingPath = trim((string)$existingPath);
                if ($existingPath !== '') {
                    $oldImageCandidates[] = $existingPath;
                }
            }
            $fillable = [
                'code', 'sku', 'barcode', 'barcode_symbology', 'name',
                'alternative_name', 'category_id', 'category_name',
                'sub_category_id', 'sub_category_name', 'brand_id', 'brand_name',
                'supplier_id', 'supplier_name', 'base_unit_id', 'unit_name',
                'purchase_unit_id', 'purchase_unit', 'sale_unit_id', 'sale_unit',
                'cost_price', 'selling_price', 'purchase_price', 'retail_price',
                'retail_prices', 'wholesale_price', 'wholesale_prices', 'alert_quantity',
                'stock_alert', 'low_qty', 'has_variants', 'description', 'note',
                'image_url', 'status', 'is_active', 'added_by',
            ];
            $updates = array_intersect_key($data, array_flip($fillable));
            $refKeys = [
                'category_id', 'category_name', 'sub_category_id', 'sub_category_name',
                'subcategory_id', 'subcategory_name', 'brand_id', 'brand_name',
                'supplier_id', 'supplier_name', 'base_unit_id', 'unit_name',
                'sale_unit_id', 'sale_unit', 'purchase_unit_id', 'purchase_unit',
            ];
            if (!empty(array_intersect(array_keys($data), $refKeys))) {
                $mergedForRefs = array_merge([
                    'category_id' => $product->category_id,
                    'category_name' => $product->category_name,
                    'sub_category_id' => $product->sub_category_id,
                    'sub_category_name' => $product->sub_category_name,
                    'brand_id' => $product->brand_id,
                    'brand_name' => $product->brand_name,
                    'supplier_id' => $product->supplier_id,
                    'supplier_name' => $product->supplier_name,
                    'base_unit_id' => $product->base_unit_id,
                    'unit_name' => $product->unit_name,
                    'sale_unit_id' => $product->sale_unit_id,
                    'sale_unit' => $product->sale_unit,
                    'purchase_unit_id' => $product->purchase_unit_id,
                    'purchase_unit' => $product->purchase_unit,
                ], $data);
                $refs = $this->reconcileMasterReferences($mergedForRefs);
                foreach (['category_id', 'category_name', 'sub_category_id', 'sub_category_name', 'brand_id', 'brand_name', 'supplier_id', 'supplier_name', 'base_unit_id', 'unit_name', 'sale_unit_id', 'sale_unit', 'purchase_unit_id', 'purchase_unit'] as $rk) {
                    if (array_key_exists($rk, $data) || array_key_exists('subcategory_id', $data) || array_key_exists('subcategory_name', $data)) {
                        $updates[$rk] = $refs[$rk];
                    }
                }
            }

            if (array_key_exists('cost_price', $data)) {
                $updates['cost_price'] = (float)$data['cost_price'];
                $updates['purchase_price'] = (float)($data['purchase_price'] ?? $data['cost_price']);
            } elseif (array_key_exists('purchase_price', $data)) {
                $updates['purchase_price'] = (float)$data['purchase_price'];
                $updates['cost_price'] = (float)$data['purchase_price'];
            }
            if (array_key_exists('selling_price', $data)) {
                $updates['selling_price'] = (float)$data['selling_price'];
                $updates['retail_price'] = (float)($data['retail_price'] ?? $data['selling_price']);
            } elseif (array_key_exists('retail_price', $data)) {
                $updates['retail_price'] = (float)$data['retail_price'];
                $updates['selling_price'] = (float)$data['retail_price'];
            }
            if (array_key_exists('retail_prices', $data) && is_array($data['retail_prices'])) {
                $rPrices = array_values(array_filter(
                    array_map('floatval', $data['retail_prices']),
                    fn ($price) => $price > 0,
                ));
                $primaryRetail = (float)($updates['selling_price'] ?? ($rPrices[0] ?? 0));
                if ($primaryRetail <= 0 && !empty($rPrices)) {
                    $primaryRetail = (float)$rPrices[0];
                }
                $updates['retail_prices'] = $primaryRetail > 0 ? [$primaryRetail] : [];
                if ($primaryRetail > 0) {
                    $updates['selling_price'] = $primaryRetail;
                    $updates['retail_price'] = $primaryRetail;
                }
            } elseif (array_key_exists('selling_prices', $data) && is_array($data['selling_prices'])) {
                $rPrices = array_values(array_filter(
                    array_map('floatval', $data['selling_prices']),
                    fn ($price) => $price > 0,
                ));
                $primaryRetail = (float)($updates['selling_price'] ?? ($rPrices[0] ?? 0));
                if ($primaryRetail <= 0 && !empty($rPrices)) {
                    $primaryRetail = (float)$rPrices[0];
                }
                $updates['retail_prices'] = $primaryRetail > 0 ? [$primaryRetail] : [];
                if ($primaryRetail > 0) {
                    $updates['selling_price'] = $primaryRetail;
                    $updates['retail_price'] = $primaryRetail;
                }
            } elseif (isset($updates['selling_price'])) {
                $primaryRetail = (float)$updates['selling_price'];
                $updates['retail_prices'] = $primaryRetail > 0 ? [$primaryRetail] : [];
            }
            if (array_key_exists('wholesale_prices', $data) && is_array($data['wholesale_prices'])) {
                $prices = array_values(array_filter(
                    array_map('floatval', $data['wholesale_prices']),
                    fn ($price) => $price > 0,
                ));
                $primaryWholesale = (float)($data['wholesale_price'] ?? ($prices[0] ?? 0));
                if ($primaryWholesale <= 0 && !empty($prices)) {
                    $primaryWholesale = (float)$prices[0];
                }
                $updates['wholesale_price'] = $primaryWholesale;
                $updates['wholesale_prices'] = $primaryWholesale > 0 ? [$primaryWholesale] : [];
            } elseif (isset($updates['wholesale_price'])) {
                $primaryWholesale = (float)$updates['wholesale_price'];
                $updates['wholesale_prices'] = $primaryWholesale > 0 ? [$primaryWholesale] : [];
            }
            if (array_key_exists('stock_alert', $data)) {
                $alert = (float)$data['stock_alert'];
                $updates['stock_alert'] = $alert;
                $updates['alert_quantity'] = (float)($data['alert_quantity'] ?? $alert);
                $updates['low_qty'] = $alert;
            } elseif (array_key_exists('alert_quantity', $data)) {
                $alert = (float)$data['alert_quantity'];
                $updates['stock_alert'] = $alert;
                $updates['alert_quantity'] = $alert;
                $updates['low_qty'] = $alert;
            }

            // Never overwrite authoritative warehouse stock_balances or stock_quantity on product metadata edits.
            // Stock changes must go through Purchases, Sales, Returns, Adjustments, Transfers, or new-variant opening_stocks.
            unset($updates['stock_quantity']);
            $updates['updated_by'] = auth()->id() ?? $product->updated_by;
            $product->fill($updates);
            $product->save();

            $createdVariants = [];
            if (array_key_exists('variants', $data)) {
                $rawVariants = is_array($data['variants']) ? $data['variants'] : [];
                $keptVariantIds = [];
                $hasVariants = (bool)($data['has_variants'] ?? $product->has_variants);

                foreach ($rawVariants as $sortOrder => $variantData) {
                    if (!is_array($variantData) || trim((string)($variantData['name'] ?? '')) === '') {
                        continue;
                    }

                    $variant = null;
                    $variantId = (int)($variantData['id'] ?? 0);
                    if ($variantId > 0) {
                        $variant = $product->variants()->whereKey($variantId)->first();
                    }
                    $variantSku = trim((string)($variantData['sku'] ?? ''));
                    if (!$variant && $variantSku !== '') {
                        $variant = $product->variants()->where('sku', $variantSku)->first();
                    }

                    $variant ??= new ProductVariant(['product_id' => $product->id]);
                    $hasVariantCost = (array_key_exists('cost_price', $variantData) && $variantData['cost_price'] !== null)
                        || (array_key_exists('purchase_price', $variantData) && $variantData['purchase_price'] !== null);
                    $variantCost = $hasVariantCost
                        ? (float)($variantData['cost_price'] ?? $variantData['purchase_price'] ?? 0)
                        : ($variant->exists ? (float)$variant->cost_price : 0.0);
                    $variantSelling = (float)($variantData['selling_price'] ?? $variantData['retail_price'] ?? 0);
                    $parsedVariantRetail = is_array($variantData['retail_prices'] ?? $variantData['selling_prices'] ?? null)
                        ? array_values(array_filter(
                            array_map('floatval', $variantData['retail_prices'] ?? $variantData['selling_prices']),
                            fn ($price) => $price > 0,
                        ))
                        : [];
                    if ($variantSelling <= 0 && !empty($parsedVariantRetail)) {
                        $variantSelling = (float)$parsedVariantRetail[0];
                    }
                    $variantRetailPrices = $variantSelling > 0 ? [$variantSelling] : [];

                    $parsedVariantWholesale = is_array($variantData['wholesale_prices'] ?? null)
                        ? array_values(array_filter(
                            array_map('floatval', $variantData['wholesale_prices']),
                            fn ($price) => $price > 0,
                        ))
                        : [];
                    $variantWholesale = (float)($variantData['wholesale_price'] ?? ($parsedVariantWholesale[0] ?? 0));
                    if ($variantWholesale <= 0 && !empty($parsedVariantWholesale)) {
                        $variantWholesale = (float)$parsedVariantWholesale[0];
                    }
                    $variantWholesalePrices = $variantWholesale > 0 ? [$variantWholesale] : [];

                    $previousVariantImage = trim((string)($variant->image_url ?? ''));
                    $nextVariantImage = array_key_exists('image_url', $variantData)
                        ? trim((string)($variantData['image_url'] ?? ''))
                        : $previousVariantImage;
                    if (
                        array_key_exists('image_url', $variantData) &&
                        $previousVariantImage !== '' &&
                        $previousVariantImage !== $nextVariantImage
                    ) {
                        $oldImageCandidates[] = $previousVariantImage;
                    }

                    $variant->fill([
                        'product_id' => $product->id,
                        'name' => trim((string)$variantData['name']),
                        'sku' => $variantSku !== '' ? $variantSku : $product->sku . '-' . Str::slug((string)$variantData['name']),
                        'barcode' => $variantData['barcode'] ?? null,
                        'cost_price' => $variantCost,
                        'selling_price' => $variantSelling,
                        'retail_prices' => $variantRetailPrices,
                        'wholesale_price' => $variantWholesale,
                        'wholesale_prices' => $variantWholesalePrices,
                        'is_active' => array_key_exists('is_active', $variantData) ? (bool)$variantData['is_active'] : true,
                        'sort_order' => (int)$sortOrder,
                        'image_url' => array_key_exists('image_url', $variantData)
                            ? ($nextVariantImage !== '' ? $nextVariantImage : null)
                            : ($variant->image_url ?? null),
                    ]);
                    $variant->save();
                    $keptVariantIds[] = $variant->id;
                    $createdVariants[$variant->sku] = $variant;

                    $rawValues = $variantData['attribute_values'] ?? $variantData['values'] ?? [];
                    if (is_array($rawValues)) {
                        $variant->values()->delete();
                        foreach ($rawValues as $value) {
                            if (!is_array($value)) continue;
                            ProductVariantValue::create([
                                'product_variant_id' => $variant->id,
                                'attribute_name' => $value['attribute_name'] ?? 'Variation',
                                'attribute_value' => $value['attribute_value'] ?? '',
                            ]);
                        }
                    }
                }

                $staleVariantsQuery = $product->variants();
                if ($hasVariants && !empty($keptVariantIds)) {
                    $staleVariantsQuery->whereNotIn('id', $keptVariantIds);
                }
                $staleVariantsList = $staleVariantsQuery->get();
                foreach ($staleVariantsList as $staleVariant) {
                    $vIdToCheck = (int)$staleVariant->id;
                    $hasOnHandStock = StockBalance::where('product_variant_id', $vIdToCheck)
                        ->where('quantity', '>', 0.0001)
                        ->exists();
                    $hasActiveBatches = InventoryBatch::where('product_variant_id', $vIdToCheck)
                        ->where('remaining_quantity', '>', 0.0001)
                        ->exists();
                    $hasHistory = SaleItem::where('product_variant_id', $vIdToCheck)->exists()
                        || PurchaseItem::where('product_variant_id', $vIdToCheck)->exists()
                        || StockAdjustmentItem::where('product_variant_id', $vIdToCheck)->exists()
                        || StockTransferItem::where('product_variant_id', $vIdToCheck)->exists()
                        || StockMovement::where('product_variant_id', $vIdToCheck)->exists();

                    if ($hasOnHandStock || $hasActiveBatches || $hasHistory) {
                        throw ValidationException::withMessages([
                            'variants' => [
                                "Variant '{$staleVariant->name}' ({$staleVariant->sku}) cannot be removed because it has stock on hand, active FIFO batches, or historical transactions. Deactivate it instead.",
                            ],
                        ]);
                    }
                    $staleVariantImage = trim((string)($staleVariant->image_url ?? ''));
                    if ($staleVariantImage !== '') {
                        $oldImageCandidates[] = $staleVariantImage;
                    }
                    $staleVariant->delete();
                }
            }

            if (array_key_exists('unit_links', $data)) {
                $links = is_array($data['unit_links']) ? $data['unit_links'] : [];
                app(ProductUnitConversionService::class)->syncProductLinks(
                    $product,
                    $links,
                    $createdVariants,
                );
            }

            if (!empty($data['opening_stocks']) && is_array($data['opening_stocks'])) {
                $defaultWarehouse = Outlet::orderBy('id')->first();
                $defaultWarehouseId = $defaultWarehouse?->id;
                $fifoService = app(FifoInventoryService::class);
                $unitService = app(ProductUnitConversionService::class);
                $recordedVariantOpening = false;
                $updateWarehouseGroups = [];

                foreach ($data['opening_stocks'] as $stockEntry) {
                    $qty = (float) ($stockEntry['quantity'] ?? 0);
                    if ($qty <= 0) continue;

                    $wId = !empty($stockEntry['warehouse_id'])
                        ? (int)$stockEntry['warehouse_id']
                        : $defaultWarehouseId;
                    if (!$wId) continue;

                    $variantSku = $stockEntry['variant_sku'] ?? null;
                    $vId = null;
                    $variantModel = null;
                    if ($variantSku && isset($createdVariants[$variantSku])) {
                        $variantModel = $createdVariants[$variantSku];
                        $vId = $variantModel->id;
                    }

                    $resolvedUnit = $unitService->resolve(
                        $product,
                        $stockEntry['unit_type'] ?? 'base',
                        isset($stockEntry['unit_id']) ? (int)$stockEntry['unit_id'] : null,
                        $stockEntry['unit_name'] ?? null,
                        $vId
                    );
                    $conversionRate = (float)($resolvedUnit['conversion_rate'] > 0 ? $resolvedUnit['conversion_rate'] : 1.0);
                    $baseQty = $unitService->baseQuantity($qty, $conversionRate);

                    $balance = StockBalance::where('warehouse_id', $wId)
                        ->where('product_id', $product->id)
                        ->where('product_variant_id', $vId)
                        ->first();

                    if ($balance) {
                        $balance->quantity = round((float)$balance->quantity + $baseQty, 4);
                        $balance->save();
                    } else {
                        $balance = StockBalance::create([
                            'warehouse_id' => $wId,
                            'product_id' => $product->id,
                            'product_variant_id' => $vId,
                            'quantity' => $baseQty,
                        ]);
                    }

                    // Product/variant cost_price is always in base units; never divide by conversion_rate.
                    if (isset($stockEntry['unit_cost']) && (float)$stockEntry['unit_cost'] > 0) {
                        $purchaseUnitCost = (float)$stockEntry['unit_cost'];
                        $baseUnitCost = $conversionRate > 0 ? round($purchaseUnitCost / $conversionRate, 8) : $purchaseUnitCost;
                    } else {
                        $baseUnitCost = (float)($variantModel && $variantModel->cost_price > 0
                            ? $variantModel->cost_price
                            : ($product->cost_price ?: ($product->purchase_price ?: 0.0)));
                        $purchaseUnitCost = round($baseUnitCost * $conversionRate, 4);
                    }

                    if (!isset($updateWarehouseGroups[$wId])) {
                        $whObj = Outlet::find($wId);
                        $updateWarehouseGroups[$wId] = [
                            'warehouse_id' => $wId,
                            'warehouse_name' => $stockEntry['warehouse_name'] ?? ($whObj?->name ?? 'Main Warehouse'),
                            'items' => [],
                        ];
                    }

                    $updateWarehouseGroups[$wId]['items'][] = [
                        'product_id' => $product->id,
                        'product_variant_id' => $vId,
                        'product_code' => $variantModel?->sku ?? $product->code,
                        'product_name' => $variantModel ? ($product->name . ' (' . $variantModel->name . ')') : $product->name,
                        'unit_id' => $resolvedUnit['unit_id'],
                        'unit_name' => $resolvedUnit['unit_name'],
                        'conversion_rate' => $conversionRate,
                        'quantity' => $qty,
                        'base_quantity' => $baseQty,
                        'unit_cost' => $purchaseUnitCost,
                        'base_unit_cost' => $baseUnitCost,
                        'subtotal' => round($baseUnitCost * $baseQty, 2),
                        'balance_after' => (float)$balance->quantity,
                    ];
                }

                // BUG-023: Symmetric Opening Stock accounting across create() and update() —
                // record Opening Stock Purchase header + PurchaseItem + linked FIFO batch + StockMovement per warehouse.
                foreach ($updateWarehouseGroups as $wGroup) {
                    if (empty($wGroup['items'])) continue;

                    $grandTotal = 0.0;
                    foreach ($wGroup['items'] as $itemData) {
                        $grandTotal += (float)$itemData['subtotal'];
                    }
                    $grandTotal = round($grandTotal, 2);

                    $refNo = Purchase::generateNextNumericReference();
                    $supplierName = !empty($product->supplier_name) ? $product->supplier_name : 'Opening Stock';
                    $openingTimestamp = now()->format('Y-m-d H:i:s');

                    $purchase = Purchase::create([
                        'reference_no'   => $refNo,
                        'supplier_id'    => $product->supplier_id,
                        'supplier_name'  => $supplierName,
                        'warehouse_id'   => $wGroup['warehouse_id'],
                        'warehouse_name' => $wGroup['warehouse_name'],
                        'date'           => $openingTimestamp,
                        'status'         => 'Received',
                        'tax_rate'       => 0.0,
                        'tax_amount'     => 0.0,
                        'discount'       => 0.0,
                        'shipping'       => 0.0,
                        'grand_total'    => $grandTotal,
                        'paid_amount'    => $grandTotal,
                        'due_amount'     => 0.0,
                        'payment_status' => 'Paid',
                        'payment_type'   => 'Opening Stock',
                        'notes'          => 'Opening Stock from Product Update: ' . $product->name,
                        'created_by'     => $product->added_by ?: (auth()->user()?->name ?: 'Admin User'),
                    ]);

                    foreach ($wGroup['items'] as $itemData) {
                        $purchaseItem = PurchaseItem::create([
                            'purchase_id'        => $purchase->id,
                            'product_id'         => $itemData['product_id'],
                            'product_variant_id' => $itemData['product_variant_id'],
                            'unit_id'            => $itemData['unit_id'],
                            'unit_name'          => $itemData['unit_name'],
                            'conversion_rate'    => $itemData['conversion_rate'],
                            'product_code'       => $itemData['product_code'],
                            'product_name'       => $itemData['product_name'],
                            'unit_cost'          => $itemData['unit_cost'],
                            'base_unit_cost'     => $itemData['base_unit_cost'],
                            'quantity'           => $itemData['quantity'],
                            'base_quantity'      => $itemData['base_quantity'],
                            'tax'                => 0.0,
                            'discount'           => 0.0,
                            'subtotal'           => $itemData['subtotal'],
                        ]);

                        if ((float)$itemData['base_quantity'] > 0.0001) {
                            $fifoService->recordBatch(
                                warehouseId:     (int)$wGroup['warehouse_id'],
                                productId:       (int)$itemData['product_id'],
                                variantId:       !empty($itemData['product_variant_id']) ? (int)$itemData['product_variant_id'] : null,
                                baseQuantity:    (float)$itemData['base_quantity'],
                                baseUnitCost:    (float)$itemData['base_unit_cost'],
                                sourceType:      'opening_stock',
                                sourceReference: $refNo,
                                receivedDate:    $openingTimestamp,
                                purchaseItemId:  (int)$purchaseItem->id,
                                createdBy:       auth()->id(),
                                notes:           'Opening stock recorded from product update (PO: ' . $refNo . ')'
                            );
                            $recordedVariantOpening = true;
                        }

                        $smVariantData = [
                            'warehouse_id'       => $wGroup['warehouse_id'],
                            'product_id'         => $itemData['product_id'],
                            'product_variant_id' => $itemData['product_variant_id'],
                            'movement_type'      => 'opening_stock',
                            'reference_type'     => 'purchase',
                            'reference_id'       => (string) $purchase->id,
                            'quantity_in'        => $itemData['base_quantity'],
                            'quantity_out'       => 0.0,
                            'balance_after'      => (float)$itemData['balance_after'],
                            'created_by'         => auth()->id(),
                            'note'               => 'Opening stock recorded from product update (PO: ' . $refNo . ')',
                            'created_at'         => now(),
                        ];
                        if (Schema::hasColumn('stock_movements', 'unit_cost')) {
                            $smVariantData['unit_cost'] = round((float)$itemData['base_unit_cost'], 4);
                        }
                        StockMovement::create($smVariantData);
                    }
                }

                if ($recordedVariantOpening) {
                    $syncedTotal = round((float)StockBalance::where('product_id', $product->id)->sum('quantity'), 4);
                    $product->stock_quantity = $syncedTotal;
                    $product->save();

                    DB::afterCommit(static function () {
                        app(PurchaseAccountingService::class)->invalidateAllCaches();
                    });
                }
            }

            // Synchronize product_images table atomically so replaced or removed images
            // never leave stale rows in the database or orphaned files in storage.
            if (array_key_exists('images', $data) && is_array($data['images'])) {
                $normalizedImages = [];
                foreach (array_values($data['images']) as $imageEntry) {
                    $url = is_array($imageEntry) ? ($imageEntry['url'] ?? '') : (string)$imageEntry;
                    $url = trim((string)$url);
                    if ($url !== '') {
                        $normalizedImages[] = $url;
                    }
                }
                $primaryIdx = (int)($data['primary_image_index'] ?? 0);
                if ($primaryIdx < 0 || $primaryIdx >= count($normalizedImages)) {
                    $primaryIdx = 0;
                }

                $product->images()->delete();
                foreach ($normalizedImages as $idx => $url) {
                    $product->images()->create([
                        'disk' => 'public',
                        'path' => $url,
                        'original_name' => 'remote_image',
                        'is_primary' => ($idx === $primaryIdx),
                        'sort_order' => $idx,
                    ]);
                }

                $syncedPrimary = $normalizedImages[$primaryIdx] ?? '';
                if ((string)($product->image_url ?? '') !== $syncedPrimary) {
                    $product->update(['image_url' => $syncedPrimary]);
                }
            } elseif (array_key_exists('image_url', $data)) {
                $imageUrl = trim((string)($data['image_url'] ?? ''));
                if ($imageUrl === '') {
                    // User explicitly cleared the product image: remove all DB rows too.
                    $product->update(['image_url' => '']);
                    $product->images()->delete();
                } else {
                    if ($imageUrl !== $previousImageUrl) {
                        $product->update(['image_url' => $imageUrl]);
                    }
                    $existingRows = $product->images()->get();
                    $alreadySynced = $existingRows->count() === 1
                        && $existingRows->first()->is_primary
                        && trim((string)$existingRows->first()->path) === $imageUrl;

                    if (!$alreadySynced) {
                        $product->images()->delete();
                        $product->images()->create([
                            'disk' => 'public',
                            'path' => $imageUrl,
                            'original_name' => 'remote_image',
                            'is_primary' => true,
                            'sort_order' => 0,
                        ]);
                    }
                }
            }

            if (!empty($oldImageCandidates)) {
                app(ImageCleanupService::class)->scheduleDeleteAfterCommit($oldImageCandidates);
            }

            return $product->fresh([
                'variants.values',
                'images',
                'unitLinks',
                'stockBalances:id,product_id,product_variant_id,warehouse_id,quantity',
                'stockBalances.warehouse:id,name,is_active',
            ]);
        });
    }

    private const SKU_HIGH_WATER_CACHE_KEY = 'product_numeric_sku_high_water_v1';

    private function recordHighWaterSku(?string $rawSku): void
    {
        if ($rawSku === null || $rawSku === '' || !ctype_digit($rawSku)) {
            return;
        }
        // Ignore 12–13 digit EAN/UPC barcodes so sequential 5–8 digit product codes stay clean
        if (strlen($rawSku) > 9) {
            return;
        }
        $num = (int) $rawSku;
        $cached = (int) Cache::get(self::SKU_HIGH_WATER_CACHE_KEY, 0);
        if ($num > $cached) {
            Cache::put(self::SKU_HIGH_WATER_CACHE_KEY, $num, 600);
        }
    }

    private function computeNumericHighWater(): int
    {
        $maxVal = 10000;
        try {
            $driver = DB::connection()->getDriverName();
            if ($driver === 'sqlite') {
                $maxCode = DB::table('products')
                    ->whereRaw("LENGTH(code) <= 9 AND code GLOB '[0-9]*' AND code NOT GLOB '*[^0-9]*'")
                    ->selectRaw("MAX(CAST(code AS INTEGER)) as max_val")
                    ->value('max_val');
                $maxVariantSku = DB::table('product_variants')
                    ->whereRaw("LENGTH(sku) <= 9 AND sku GLOB '[0-9]*' AND sku NOT GLOB '*[^0-9]*'")
                    ->selectRaw("MAX(CAST(sku AS INTEGER)) as max_val")
                    ->value('max_val');
            } else {
                $maxCode = DB::table('products')
                    ->whereRaw("CHAR_LENGTH(code) <= 9 AND code REGEXP '^[0-9]+$'")
                    ->selectRaw("MAX(CAST(code AS UNSIGNED)) as max_val")
                    ->value('max_val');
                $maxVariantSku = DB::table('product_variants')
                    ->whereRaw("CHAR_LENGTH(sku) <= 9 AND sku REGEXP '^[0-9]+$'")
                    ->selectRaw("MAX(CAST(sku AS UNSIGNED)) as max_val")
                    ->value('max_val');
            }
            if ($maxCode) {
                $maxVal = max($maxVal, (int) $maxCode);
            }
            if ($maxVariantSku) {
                $maxVal = max($maxVal, (int) $maxVariantSku);
            }
        } catch (\Throwable $e) {
            // Gracefully fall back to ID-based baseline
        }
        return $maxVal;
    }

    private function isSkuTaken(string $sku, int $candidate): bool
    {
        // Separate equality lookups hit individual B-Tree indexes in <0.1ms
        // instead of forcing a full-table scan with multi-column OR clauses.
        return DB::table('products')->where('code', $sku)->exists()
            || DB::table('products')->where('sku', $sku)->exists()
            || DB::table('products')->where('barcode', $sku)->exists()
            || DB::table('products')->where('id', $candidate)->exists()
            || DB::table('product_variants')->where('sku', $sku)->exists()
            || DB::table('product_variants')->where('barcode', $sku)->exists();
    }

    public function generateNextSku(): string
    {
        $lastId = (int) (DB::table('products')->max('id') ?? 0);
        $nextBase = $lastId + 10000;
        $candidate = max($nextBase + 1, 10001);

        // On large catalogs (>500 products), avoid running full-table REGEXP scans
        // on every create-options request by caching the numeric high-water mark.
        $highWater = $lastId > 500
            ? (int) Cache::remember(
                self::SKU_HIGH_WATER_CACHE_KEY,
                600,
                fn () => $this->computeNumericHighWater()
            )
            : $this->computeNumericHighWater();

        if ($highWater >= $candidate) {
            $candidate = $highWater + 1;
        }

        $sku = (string) $candidate;
        while ($this->isSkuTaken($sku, $candidate)) {
            $candidate++;
            $sku = (string) $candidate;
        }

        $this->recordHighWaterSku($sku);

        return $sku;
    }

    public function generateNextBarcode(): string
    {
        $barcode = '893' . str_pad((string) mt_rand(1000000000, 9999999999), 10, '0', STR_PAD_LEFT);

        while (Product::where('code', $barcode)->orWhere('barcode', $barcode)->exists() ||
               ProductVariant::where('barcode', $barcode)->exists()) {
            $barcode = '893' . str_pad((string) mt_rand(1000000000, 9999999999), 10, '0', STR_PAD_LEFT);
        }

        return $barcode;
    }

    /**
     * Senior Accounting Master-Reference Reconciliation:
     * - Normalizes non-positive IDs (0 / '') to null so invalid FKs never persist.
     * - Reconciles canonical master IDs & names for Category, Sub-Category, Brand,
     *   Supplier, Base Unit, Sale Unit, and Purchase Unit.
     * - Strictly rejects cross-category Sub-Category mismatches so category-level
     *   profit & inventory reports remain 100% accurate.
     */
    private function reconcileMasterReferences(array $data): array
    {
        $posInt = static function (mixed $v): ?int {
            if ($v === null || $v === '') {
                return null;
            }
            $n = (int) $v;
            return $n > 0 ? $n : null;
        };
        $cleanStr = static function (mixed $v): ?string {
            if ($v === null) {
                return null;
            }
            $s = trim((string) $v);
            return $s !== '' ? $s : null;
        };

        $categoryId = $posInt($data['category_id'] ?? null);
        $categoryName = $cleanStr($data['category_name'] ?? null);
        if ($categoryId !== null) {
            $catRow = DB::table('product_categories')->select('id', 'name')->where('id', $categoryId)->first();
            if ($catRow && $categoryName === null) {
                $categoryName = trim((string) $catRow->name);
            }
        } elseif ($categoryName !== null) {
            $catRow = DB::table('product_categories')
                ->select('id', 'name')
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($categoryName, 'UTF-8')])
                ->first();
            if ($catRow) {
                $categoryId = (int) $catRow->id;
            }
        }

        $subCategoryId = $posInt($data['sub_category_id'] ?? $data['subcategory_id'] ?? null);
        $subCategoryName = $cleanStr($data['sub_category_name'] ?? $data['subcategory_name'] ?? null);
        if ($subCategoryId !== null) {
            $subRow = DB::table('sub_categories')
                ->select('id', 'name', 'parent_category_id', 'parent_category_name')
                ->where('id', $subCategoryId)
                ->first();
            if ($subRow) {
                $rowParentId = $posInt($subRow->parent_category_id ?? null);
                $rowParentName = $cleanStr($subRow->parent_category_name ?? null);
                $idMismatch = $categoryId !== null && $rowParentId !== null && $rowParentId !== $categoryId;
                $nameMatches = $categoryName !== null && $rowParentName !== null
                    && mb_strtolower($categoryName, 'UTF-8') === mb_strtolower($rowParentName, 'UTF-8');
                if ($idMismatch && !$nameMatches) {
                    throw ValidationException::withMessages([
                        'sub_category_id' => ['Selected sub-category does not belong to the selected product category.'],
                    ]);
                }
                if ($subCategoryName === null) {
                    $subCategoryName = trim((string) $subRow->name);
                }
            }
        } elseif ($subCategoryName !== null) {
            $subQ = DB::table('sub_categories')
                ->select('id', 'name', 'parent_category_id', 'parent_category_name')
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($subCategoryName, 'UTF-8')]);
            if ($categoryId !== null || $categoryName !== null) {
                $subQ->where(static function ($q) use ($categoryId, $categoryName) {
                    if ($categoryId !== null) {
                        $q->where('parent_category_id', $categoryId);
                    }
                    if ($categoryName !== null) {
                        $method = $categoryId !== null ? 'orWhereRaw' : 'whereRaw';
                        $q->{$method}('LOWER(TRIM(parent_category_name)) = ?', [mb_strtolower($categoryName, 'UTF-8')]);
                    }
                });
            }
            $matchedSub = $subQ->first();
            if ($matchedSub) {
                $subCategoryId = (int) $matchedSub->id;
            } else {
                // Check if this sub-category exists ONLY under a different parent category
                $otherParentSub = DB::table('sub_categories')
                    ->select('id', 'parent_category_id', 'parent_category_name')
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($subCategoryName, 'UTF-8')])
                    ->first();
                if ($otherParentSub && ($categoryId !== null || $categoryName !== null)) {
                    throw ValidationException::withMessages([
                        'sub_category_name' => ['Selected sub-category does not belong to the selected product category.'],
                    ]);
                }
            }
        }

        $brandId = $posInt($data['brand_id'] ?? null);
        $brandName = $cleanStr($data['brand_name'] ?? null);
        if ($brandId !== null && $brandName === null) {
            $row = DB::table('brands')->select('name')->where('id', $brandId)->first();
            if ($row) {
                $brandName = trim((string) $row->name);
            }
        } elseif ($brandId === null && $brandName !== null) {
            $row = DB::table('brands')
                ->select('id')
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($brandName, 'UTF-8')])
                ->first();
            if ($row) {
                $brandId = (int) $row->id;
            }
        }

        $supplierId = $posInt($data['supplier_id'] ?? null);
        $supplierName = $cleanStr($data['supplier_name'] ?? null);
        if ($supplierId !== null && $supplierName === null) {
            $row = DB::table('suppliers')->select('name')->where('id', $supplierId)->first();
            if ($row) {
                $supplierName = trim((string) $row->name);
            }
        } elseif ($supplierId === null && $supplierName !== null) {
            $row = DB::table('suppliers')
                ->select('id')
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($supplierName, 'UTF-8')])
                ->first();
            if ($row) {
                $supplierId = (int) $row->id;
            }
        }

        $baseUnitId = $posInt($data['base_unit_id'] ?? null);
        $unitName = $cleanStr($data['unit_name'] ?? null);
        if ($baseUnitId !== null && $unitName === null) {
            $row = DB::table('product_units')->select('name')->where('id', $baseUnitId)->first();
            if ($row) {
                $unitName = trim((string) $row->name);
            }
        } elseif ($baseUnitId === null && $unitName !== null) {
            $row = DB::table('product_units')
                ->select('id')
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($unitName, 'UTF-8')])
                ->first();
            if ($row) {
                $baseUnitId = (int) $row->id;
            }
        }

        $resolveScopedUnitId = static function (
            string $table,
            ?int $givenId,
            ?string $givenName,
            ?int $bId,
            ?string $bName
        ): ?int {
            if ($givenId !== null) {
                $exists = DB::table($table)->where('id', $givenId)->exists();
                if ($exists) {
                    return $givenId;
                }
            }
            if ($givenName === null) {
                return null;
            }
            $rows = DB::table($table)
                ->select('id', 'base_unit_id', 'base_unit_name')
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($givenName, 'UTF-8')])
                ->get();
            if ($rows->isEmpty()) {
                return null;
            }
            // Prefer exact base-unit scoped record first, then generic unscoped record
            foreach ($rows as $r) {
                if ($bId !== null && (int) ($r->base_unit_id ?? 0) === $bId) {
                    return (int) $r->id;
                }
                if ($bName !== null && strcasecmp(trim((string) ($r->base_unit_name ?? '')), $bName) === 0) {
                    return (int) $r->id;
                }
            }
            foreach ($rows as $r) {
                if ((int) ($r->base_unit_id ?? 0) <= 0 && trim((string) ($r->base_unit_name ?? '')) === '') {
                    return (int) $r->id;
                }
            }
            return null;
        };

        $saleUnitName = $cleanStr($data['sale_unit'] ?? null);
        $saleUnitId = $resolveScopedUnitId(
            'sale_units',
            $posInt($data['sale_unit_id'] ?? null),
            $saleUnitName,
            $baseUnitId,
            $unitName
        );

        $purchaseUnitName = $cleanStr($data['purchase_unit'] ?? null);
        $purchaseUnitId = $resolveScopedUnitId(
            'purchase_units',
            $posInt($data['purchase_unit_id'] ?? null),
            $purchaseUnitName,
            $baseUnitId,
            $unitName
        );

        return [
            'category_id' => $categoryId,
            'category_name' => $categoryName,
            'sub_category_id' => $subCategoryId,
            'sub_category_name' => $subCategoryName,
            'brand_id' => $brandId,
            'brand_name' => $brandName,
            'supplier_id' => $supplierId,
            'supplier_name' => $supplierName,
            'base_unit_id' => $baseUnitId,
            'unit_name' => $unitName,
            'sale_unit_id' => $saleUnitId,
            'sale_unit' => $saleUnitName,
            'purchase_unit_id' => $purchaseUnitId,
            'purchase_unit' => $purchaseUnitName,
        ];
    }
}
