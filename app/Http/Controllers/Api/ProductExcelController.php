<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\Brand;
use App\Models\Outlet;
use App\Services\ProductCreateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductExcelController extends Controller
{
    /**
     * Import new products from Excel/CSV with strict atomicity (All-or-Nothing)
     * and duplicate code protection.
     */
    public function importNewProducts(Request $request, ProductCreateService $createService)
    {
        $request->validate([
            'file' => 'required|file|max:20480', // max 20MB
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['xlsx', 'xls', 'csv'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid file format. Please upload an Excel (.xlsx, .xls) or CSV file.',
            ], 422);
        }

        try {
            $spreadsheet = IOFactory::load($file->getRealPath());
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray(null, true, true, false);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to parse Excel file: ' . $e->getMessage(),
            ], 422);
        }

        if (count($rows) < 2) {
            return response()->json([
                'status' => 'error',
                'message' => 'The uploaded file does not contain any product data rows.',
            ], 422);
        }

        // 1. Map Header Columns
        $rawHeaders = array_shift($rows);
        $headerMap = $this->mapImportHeaders($rawHeaders);

        if (!isset($headerMap['code']) || !isset($headerMap['name'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Missing essential header columns in Excel. Must include at least "Product Code" and "Product Name".',
            ], 422);
        }

        $cleanBarcode = function ($val) {
            $val = trim((string)$val);
            if (str_starts_with($val, '="') && str_ends_with($val, '"')) {
                return substr($val, 2, -1);
            }
            if (str_starts_with($val, '=')) {
                return trim(ltrim($val, '='), '"\'');
            }
            return $val;
        };

        $accounting = app(\App\Services\PurchaseAccountingService::class);
        $canViewCost = $accounting->canViewCost($request);
        $allowedOutlets = $accounting->extractAllowedOutletIds($request);

        $warehouseId = $request->input('warehouse_id');
        if ($warehouseId && $warehouseId !== 'all' && $warehouseId !== 'All') {
            $accounting->assertOutletAccess($request, (int)$warehouseId, null);
        } elseif (!empty($allowedOutlets) && !in_array(-1, $allowedOutlets, true)) {
            $warehouseId = (int)$allowedOutlets[0];
        } elseif (!empty($allowedOutlets) && in_array(-1, $allowedOutlets, true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized outlet access.',
            ], 403);
        }

        // 2. Comprehensive Pre-Validation Phase (Zero DB Writes)
        $errors = [];
        $seenCodesInFile = []; // code => ['row' => row_number, 'is_variation' => bool]
        $seenVariantCodesInFile = []; // var_code => row_number
        $parsedItems = [];
        $allCodes = [];
        $allVariantCodes = [];

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2; // 1-indexed Excel row (row 1 is header)

            // Check if entire row is empty
            $nonEmpty = array_filter($row, fn($c) => trim((string)$c) !== '');
            if (empty($nonEmpty)) {
                continue;
            }

            $code = $cleanBarcode($row[$headerMap['code']] ?? '');
            $name = trim((string)($row[$headerMap['name']] ?? ''));
            $type = isset($headerMap['type']) ? trim((string)($row[$headerMap['type']] ?? 'Single')) : 'Single';
            $isVariation = in_array(strtolower($type), ['variation', 'variable'], true);
            $altName = isset($headerMap['alt_name']) ? trim((string)($row[$headerMap['alt_name']] ?? '')) : null;
            $category = isset($headerMap['category']) ? trim((string)($row[$headerMap['category']] ?? 'General')) : 'General';
            $brand = isset($headerMap['brand']) ? trim((string)($row[$headerMap['brand']] ?? 'Generic')) : 'Generic';
            $baseUnit = isset($headerMap['unit']) ? trim((string)($row[$headerMap['unit']] ?? 'Piece')) : 'Piece';
            $purchUnit = isset($headerMap['purch_unit']) ? trim((string)($row[$headerMap['purch_unit']] ?? $baseUnit)) : $baseUnit;
            $saleUnit = isset($headerMap['sale_unit']) ? trim((string)($row[$headerMap['sale_unit']] ?? $baseUnit)) : $baseUnit;
            $purchLinks = isset($headerMap['purch_links']) ? trim((string)($row[$headerMap['purch_links']] ?? '')) : '';
            $saleLinks = isset($headerMap['sale_links']) ? trim((string)($row[$headerMap['sale_links']] ?? '')) : '';

            $rawCost = isset($headerMap['cost']) ? trim((string)($row[$headerMap['cost']] ?? '0')) : '0';
            $rawPrice = isset($headerMap['price']) ? trim((string)($row[$headerMap['price']] ?? '0')) : '0';
            $rawWholesale = isset($headerMap['wholesale']) ? trim((string)($row[$headerMap['wholesale']] ?? '0')) : '0';
            $rawAlert = isset($headerMap['alert']) ? trim((string)($row[$headerMap['alert']] ?? '10')) : '10';
            $rawStock = isset($headerMap['stock']) ? trim((string)($row[$headerMap['stock']] ?? '0')) : '0';
            $status = isset($headerMap['status']) ? trim((string)($row[$headerMap['status']] ?? 'Active')) : 'Active';

            // Variation attributes
            $varName = isset($headerMap['var_name']) ? trim((string)($row[$headerMap['var_name']] ?? '')) : '';
            $varType = isset($headerMap['var_type']) ? trim((string)($row[$headerMap['var_type']] ?? '')) : '';
            $varCode = isset($headerMap['var_code']) ? $cleanBarcode($row[$headerMap['var_code']] ?? '') : '';

            // Validation Rule 1: Product Code required
            if (empty($code)) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code ?: '(Blank)',
                    'field' => 'Product Code',
                    'message' => "Row {$rowNumber}: Product Code is required and cannot be blank.",
                ];
            } else {
                // Validation Rule 2: In-File Duplicate Code Check
                // Allow shared parent Product Code across multiple Variation rows of the same variable product.
                if (isset($seenCodesInFile[$code])) {
                    $firstEntry = $seenCodesInFile[$code];
                    if (!$isVariation || !$firstEntry['is_variation']) {
                        $firstRow = $firstEntry['row'];
                        $errors[] = [
                            'row' => $rowNumber,
                            'code' => $code,
                            'field' => 'Product Code',
                            'message' => "Row {$rowNumber}: Duplicate Product Code \"{$code}\" found in Excel (already declared at Row {$firstRow}).",
                        ];
                    }
                } else {
                    $seenCodesInFile[$code] = ['row' => $rowNumber, 'is_variation' => $isVariation];
                    $allCodes[] = $code;
                }
            }

            if ($isVariation && $varCode !== '') {
                $vKey = strtolower($varCode);
                if (isset($seenVariantCodesInFile[$vKey])) {
                    $firstRow = $seenVariantCodesInFile[$vKey];
                    $errors[] = [
                        'row' => $rowNumber,
                        'code' => $varCode,
                        'field' => 'Variation Code',
                        'message' => "Row {$rowNumber}: Duplicate Variation Code \"{$varCode}\" found in Excel (already declared at Row {$firstRow}).",
                    ];
                } else {
                    $seenVariantCodesInFile[$vKey] = $rowNumber;
                    $allVariantCodes[] = $varCode;
                }
            }

            // Validation Rule 3: Product Name required
            if (empty($name)) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code,
                    'field' => 'Product Name',
                    'message' => "Row {$rowNumber}: Product Name is required.",
                ];
            }

            // Validation Rule 4: Category required
            if (empty($category)) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code,
                    'field' => 'Category',
                    'message' => "Row {$rowNumber}: Category is required.",
                ];
            }

            // Validation Rule 5: Base Unit required
            if (empty($baseUnit)) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code,
                    'field' => 'Base Unit',
                    'message' => "Row {$rowNumber}: Base Unit is required.",
                ];
            }

            // Helper to parse single numeric price (with valid thousands separators) or multi-tier price lists ("8500, 8000")
            $parseExcelPrice = static function (string $raw, bool $allowMultiTier): ?array {
                $trimmed = trim($raw);
                if ($trimmed === '') {
                    return [];
                }
                // 1. Standard plain number or valid thousands-grouped number (e.g. 8500, 8,500, 1,250,000.50)
                if (preg_match('/^-?\d+(\.\d+)?$/', $trimmed) || preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $trimmed)) {
                    $num = (float)str_replace(',', '', $trimmed);
                    return $num < 0 ? null : [$num];
                }
                // 2. Comma-separated multi-tier prices (e.g. "8500,8000" or "8500, 8000, 7500")
                if ($allowMultiTier && str_contains($trimmed, ',')) {
                    $parts = array_map('trim', explode(',', $trimmed));
                    $tiers = [];
                    foreach ($parts as $part) {
                        if ($part === '' || !preg_match('/^\d+(\.\d+)?$/', $part)) {
                            return null;
                        }
                        $val = (float)$part;
                        if ($val < 0) {
                            return null;
                        }
                        $tiers[] = $val;
                    }
                    return empty($tiers) ? null : $tiers;
                }
                return null;
            };

            // Validation Rule 6: Cost Price numeric >= 0 (strictly single value; enforce products.view_cost — BUG-027)
            $costParsed = $parseExcelPrice($rawCost, false);
            $costVal = ($costParsed !== null && !empty($costParsed)) ? $costParsed[0] : null;
            if ($costVal === null) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code,
                    'field' => 'Product Cost',
                    'message' => "Row {$rowNumber}: Product Cost must be a valid non-negative number.",
                ];
            } elseif (!$canViewCost && $costVal > 0.0001) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code,
                    'field' => 'Product Cost',
                    'message' => "Row {$rowNumber}: Access Denied — you do not have permission (products.view_cost) to import cost prices.",
                ];
            }

            // Validation Rule 7: Retail Price numeric >= 0 (supports multi-tier comma lists like "8500, 8000")
            $retailParsed = $parseExcelPrice($rawPrice, true);
            $priceVal = ($retailParsed !== null && !empty($retailParsed)) ? $retailParsed[0] : null;
            if ($priceVal === null) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code,
                    'field' => 'Retail Price',
                    'message' => "Row {$rowNumber}: Retail Price must be a valid non-negative number or comma-separated tier list.",
                ];
            }

            // Validation Rule 8: Wholesale Price numeric >= 0 (optional, supports multi-tier comma lists)
            $wholesaleParsed = $rawWholesale === '' ? [] : $parseExcelPrice($rawWholesale, true);
            $wholesaleVal = ($wholesaleParsed !== null && !empty($wholesaleParsed)) ? $wholesaleParsed[0] : 0.0;
            if ($rawWholesale !== '' && $wholesaleParsed === null) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code,
                    'field' => 'Wholesale Price',
                    'message' => "Row {$rowNumber}: Wholesale Price must be a valid non-negative number or comma-separated tier list.",
                ];
            }

            // Validation Rule 8b: Opening Stock numeric >= 0 (reject negative stock)
            $stockCleaned = str_replace(',', '', trim((string)$rawStock));
            $stockVal = 0.0;
            if ($stockCleaned !== '') {
                if (!is_numeric($stockCleaned) || (float)$stockCleaned < 0) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'code' => $code,
                        'field' => 'Stock Qty',
                        'message' => "Row {$rowNumber}: Stock Qty must be a valid non-negative number.",
                    ];
                } else {
                    $stockVal = (float)$stockCleaned;
                }
            }

            $parsedItems[] = [
                'row' => $rowNumber,
                'type' => $type,
                'code' => $code,
                'sku' => $code,
                'barcode' => $code,
                'name' => $name,
                'alternative_name' => $altName,
                'category_name' => $category,
                'brand_name' => $brand,
                'unit_name' => $baseUnit,
                'purchase_unit' => $purchUnit,
                'sale_unit' => $saleUnit,
                'purchase_unit_links' => $purchLinks,
                'sale_unit_links' => $saleLinks,
                'cost_price' => (float)($costVal ?? 0.0),
                'purchase_price' => (float)($costVal ?? 0.0),
                'retail_price' => (float)($priceVal ?? 0.0),
                'selling_price' => (float)($priceVal ?? 0.0),
                'retail_prices' => $retailParsed ?? [],
                'wholesale_price' => (float)$wholesaleVal,
                'wholesale_prices' => $wholesaleParsed ?? [],
                'alert_quantity' => (float)($rawAlert !== '' && is_numeric($rawAlert) ? max(0, (float)$rawAlert) : 10),
                'stock_alert' => (float)($rawAlert !== '' && is_numeric($rawAlert) ? max(0, (float)$rawAlert) : 10),
                'stock_quantity' => $stockVal,
                'status' => strcasecmp($status, 'Inactive') === 0 ? 'Inactive' : 'Active',
                'is_active' => strcasecmp($status, 'Inactive') !== 0,
                'var_name' => $varName,
                'var_type' => $varType,
                'var_code' => $varCode,
            ];
        }

        // Validation Rule 9: Database Duplicate Code Check (include soft-deleted SKUs to avoid unique-index 500 — BUG-027)
        $allCodesToCheck = array_values(array_unique(array_merge($allCodes, $allVariantCodes)));
        if (!empty($allCodesToCheck)) {
            $existingDbCodes = Product::withTrashed()
                ->where(function ($q) use ($allCodesToCheck) {
                    $q->whereIn('code', $allCodesToCheck)
                      ->orWhereIn('sku', $allCodesToCheck);
                })
                ->pluck('code')
                ->map(fn($c) => trim(strtolower($c)))
                ->flip()
                ->toArray();

            $existingVariantSkus = ProductVariant::withTrashed()
                ->where(function ($q) use ($allCodesToCheck) {
                    $q->whereIn('sku', $allCodesToCheck)
                      ->orWhereIn('barcode', $allCodesToCheck);
                })
                ->pluck('sku')
                ->map(fn($c) => trim(strtolower($c)))
                ->flip()
                ->toArray();

            $reportedParentDupes = [];
            foreach ($parsedItems as $item) {
                $cLower = strtolower($item['code']);
                if (!isset($reportedParentDupes[$cLower]) && (isset($existingDbCodes[$cLower]) || isset($existingVariantSkus[$cLower]))) {
                    $reportedParentDupes[$cLower] = true;
                    $errors[] = [
                        'row' => $item['row'],
                        'code' => $item['code'],
                        'field' => 'Product Code',
                        'message' => "Row {$item['row']}: Product Code \"{$item['code']}\" already exists in the database.",
                    ];
                }
                $isVarRow = in_array(strtolower((string)($item['type'] ?? 'Single')), ['variation', 'variable'], true);
                $vCodeLower = strtolower(trim((string)($item['var_code'] ?? '')));
                if ($isVarRow && $vCodeLower !== '' && $vCodeLower !== $cLower
                    && (isset($existingDbCodes[$vCodeLower]) || isset($existingVariantSkus[$vCodeLower]))
                ) {
                    $errors[] = [
                        'row' => $item['row'],
                        'code' => $item['var_code'],
                        'field' => 'Variation Code',
                        'message' => "Row {$item['row']}: Variation Code \"{$item['var_code']}\" already exists in the database.",
                    ];
                }
            }
        }

        // STRICT ATOMICITY CHECK: If any error found, DO NOT import anything!
        if (count($errors) > 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Excel import blocked: ' . count($errors) . ' validation error(s) found. Zero records were imported.',
                'error_count' => count($errors),
                'total_rows' => count($parsedItems),
                'errors' => $errors,
            ], 422);
        }

        // 3. Execution Phase in Atomic Transaction
        $importedCount = 0;
        if (!$warehouseId) {
            $defaultOutlet = Outlet::where('is_active', true)->orderBy('id')->first()
                ?? Outlet::firstOrCreate(['name' => 'Main Warehouse'], ['is_active' => true]);
            $warehouseId = $defaultOutlet->id;
        }

        try {
            DB::transaction(function () use ($parsedItems, $createService, $warehouseId, &$importedCount) {
                // Pre-cache or auto-create categories and units
                $categoriesCache = ProductCategory::pluck('id', 'name')->mapWithKeys(function ($id, $name) {
                    return [strtolower(trim($name)) => $id];
                })->toArray();

                $unitsCache = ProductUnit::pluck('id', 'name')->mapWithKeys(function ($id, $name) {
                    return [strtolower(trim($name)) => $id];
                })->toArray();

                $brandsCache = Brand::pluck('id', 'name')->mapWithKeys(function ($id, $name) {
                    return [strtolower(trim($name)) => $id];
                })->toArray();

                // Group Variation rows by parent Product Code (including single-row Variation products)
                $groupedPayloads = [];
                $variationGroupsByCode = [];
                foreach ($parsedItems as $item) {
                    $isVar = in_array(strtolower((string)($item['type'] ?? 'Single')), ['variation', 'variable'], true);
                    if (!$isVar) {
                        $groupedPayloads[] = ['is_variation' => false, 'rows' => [$item]];
                    } else {
                        $codeKey = strtolower($item['code']);
                        if (!isset($variationGroupsByCode[$codeKey])) {
                            $variationGroupsByCode[$codeKey] = count($groupedPayloads);
                            $groupedPayloads[] = ['is_variation' => true, 'rows' => []];
                        }
                        $groupedPayloads[$variationGroupsByCode[$codeKey]]['rows'][] = $item;
                    }
                }

                foreach ($groupedPayloads as $group) {
                    $firstRow = $group['rows'][0];
                    $item = $firstRow;
                    $item['warehouse_id'] = $warehouseId;

                    // Resolve category
                    $catLower = strtolower($item['category_name']);
                    if (!isset($categoriesCache[$catLower])) {
                        $newCat = ProductCategory::create(['name' => $item['category_name'], 'is_active' => true]);
                        $categoriesCache[$catLower] = $newCat->id;
                    }
                    $item['category_id'] = $categoriesCache[$catLower];

                    // Resolve base unit
                    $unitLower = strtolower($item['unit_name']);
                    if (!isset($unitsCache[$unitLower])) {
                        $newUnit = ProductUnit::create(['name' => $item['unit_name'], 'is_active' => true]);
                        $unitsCache[$unitLower] = $newUnit->id;
                    }
                    $item['base_unit_id'] = $unitsCache[$unitLower];

                    // Resolve brand
                    $brandLower = strtolower($item['brand_name']);
                    if (!isset($brandsCache[$brandLower])) {
                        $newBrand = Brand::create(['name' => $item['brand_name'], 'is_active' => true]);
                        $brandsCache[$brandLower] = $newBrand->id;
                    }
                    $item['brand_id'] = $brandsCache[$brandLower];

                    // Parse unit links
                    $item['unit_links'] = $this->parseUnitLinks(
                        $item['purchase_unit_links'],
                        $item['sale_unit_links']
                    );

                    if ($group['is_variation']) {
                        $item['has_variants'] = true;
                        $item['stock_quantity'] = 0;
                        $variants = [];
                        $openingStocks = [];
                        foreach ($group['rows'] as $vIdx => $vRow) {
                            $attrName = trim((string)($vRow['var_name'] ?? ''));
                            $attrVal = trim((string)($vRow['var_type'] ?? ''));
                            if ($attrName !== '' && $attrVal !== '') {
                                $vDisplayName = "{$attrName} - {$attrVal}";
                            } elseif ($attrVal !== '') {
                                $vDisplayName = $attrVal;
                            } elseif ($attrName !== '') {
                                $vDisplayName = $attrName;
                            } else {
                                $vDisplayName = 'Variant ' . ($vIdx + 1);
                            }

                            $vSku = trim((string)($vRow['var_code'] ?? ''));
                            if ($vSku === '' || strcasecmp($vSku, (string)$item['code']) === 0) {
                                $vSku = $item['code'] . '-' . ($vIdx + 1);
                            }

                            $vRetailTiers = !empty($vRow['retail_prices']) && is_array($vRow['retail_prices'])
                                ? array_values(array_map('floatval', $vRow['retail_prices']))
                                : ((float)$vRow['selling_price'] > 0 ? [(float)$vRow['selling_price']] : []);
                            $vWholesaleTiers = !empty($vRow['wholesale_prices']) && is_array($vRow['wholesale_prices'])
                                ? array_values(array_map('floatval', $vRow['wholesale_prices']))
                                : ((float)$vRow['wholesale_price'] > 0 ? [(float)$vRow['wholesale_price']] : []);

                            $variants[] = [
                                'name' => $vDisplayName,
                                'sku' => $vSku,
                                'barcode' => $vSku,
                                'cost_price' => (float)$vRow['cost_price'],
                                'selling_price' => (float)$vRow['selling_price'],
                                'retail_prices' => $vRetailTiers,
                                'wholesale_price' => (float)$vRow['wholesale_price'],
                                'wholesale_prices' => $vWholesaleTiers,
                                'is_active' => (bool)$vRow['is_active'],
                                'sort_order' => $vIdx,
                                'attribute_values' => [
                                    [
                                        'attribute_name' => $attrName !== '' ? $attrName : 'Variation',
                                        'attribute_value' => $attrVal !== '' ? $attrVal : $vDisplayName,
                                    ],
                                ],
                            ];

                            if ((float)$vRow['stock_quantity'] > 0) {
                                $openingStocks[] = [
                                    'warehouse_id' => $warehouseId,
                                    'variant_sku' => $vSku,
                                    'quantity' => (float)$vRow['stock_quantity'],
                                    'unit_type' => 'base',
                                ];
                            }
                        }
                        $item['variants'] = $variants;
                        if (!empty($openingStocks)) {
                            $item['opening_stocks'] = $openingStocks;
                        }
                    } else {
                        $item['has_variants'] = false;
                        $item['stock_unit_type'] = 'base';
                    }

                    $createService->create($item);
                    $importedCount++;
                }
            });

            \App\Http\Resources\ProductListResource::clearStaticCache();
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Transaction failed during product insertion: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'status' => 'success',
            'message' => "Successfully imported {$importedCount} new products via Excel.",
            'imported_count' => $importedCount,
        ]);
    }

    /**
     * Bulk Change Product Prices and Costs via Excel with strict validation.
     */
    public function importPriceChanges(Request $request)
    {
        $request->validate([
            'file' => 'required|file|max:20480',
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        $rows = [];

        // For CSV files (UTF-8 comma delimited), use standard native CSV parser with BOM handling
        if ($ext === 'csv' || str_contains((string)$file->getMimeType(), 'csv') || str_contains((string)$file->getMimeType(), 'text')) {
            $path = $file->getRealPath();
            $handle = fopen($path, 'r');
            if ($handle !== false) {
                // Strip UTF-8 BOM if present
                $bom = fread($handle, 3);
                if ($bom !== "\xEF\xBB\xBF") {
                    rewind($handle);
                }
                while (($line = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                    $rows[] = $line;
                }
                fclose($handle);
            }
        }

        // If not CSV or failed to parse, fallback to PhpSpreadsheet for Excel (.xlsx, .xls)
        if (empty($rows)) {
            try {
                $spreadsheet = IOFactory::load($file->getRealPath());
                $sheet = $spreadsheet->getActiveSheet();
                $rows = $sheet->toArray(null, true, true, false);
            } catch (\Throwable $e) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Failed to parse price change file: ' . $e->getMessage(),
                ], 422);
            }
        }

        if (count($rows) < 2) {
            return response()->json([
                'status' => 'error',
                'message' => 'The uploaded file does not contain any product price change rows.',
            ], 422);
        }

        $rawHeaders = array_shift($rows);
        $headerMap = $this->mapPriceChangeHeaders($rawHeaders);

        if (!isset($headerMap['code'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Missing "Product Code" header in price change Excel file.',
            ], 422);
        }

        $cleanBarcode = function ($val) {
            $val = trim((string)$val);
            if (str_starts_with($val, '="') && str_ends_with($val, '"')) {
                return substr($val, 2, -1);
            }
            if (str_starts_with($val, '=')) {
                return trim(ltrim($val, '='), '"\'');
            }
            return $val;
        };

        $authUser = \App\Models\User::resolveFromRequest($request);
        $canViewCost = $authUser ? $authUser->hasPermission('products.view_cost') : false;

        $errors = [];
        $updates = [];
        $allCodes = [];

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2;

            $nonEmpty = array_filter($row, fn($c) => trim((string)$c) !== '');
            if (empty($nonEmpty)) continue;

            $code = $cleanBarcode($row[$headerMap['code']] ?? '');
            if (empty($code)) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => '(Blank)',
                    'field' => 'Product Code',
                    'message' => "Row {$rowNumber}: Product Code is required.",
                ];
                continue;
            }

            $rawNewCost = isset($headerMap['new_cost']) ? trim((string)($row[$headerMap['new_cost']] ?? '')) : '';
            $rawNewRetail = isset($headerMap['new_retail']) ? trim((string)($row[$headerMap['new_retail']] ?? '')) : '';
            $rawNewWholesale = isset($headerMap['new_wholesale']) ? trim((string)($row[$headerMap['new_wholesale']] ?? '')) : '';

            $hasCostUpdate = $rawNewCost !== '';
            $hasRetailUpdate = $rawNewRetail !== '';
            $hasWholesaleUpdate = $rawNewWholesale !== '';

            if (!$hasCostUpdate && !$hasRetailUpdate && !$hasWholesaleUpdate) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code,
                    'field' => 'New Price / Cost',
                    'message' => "Row {$rowNumber}: At least one price or cost value must be provided for update.",
                ];
                continue;
            }

            $newCostVal = null;
            if ($hasCostUpdate) {
                if (!$canViewCost) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'code' => $code,
                        'field' => 'New Cost Price',
                        'message' => "Row {$rowNumber}: Access Denied — you do not have permission (products.view_cost) to modify cost prices.",
                    ];
                } else {
                    $cleaned = str_replace(',', '', $rawNewCost);
                    if (!is_numeric($cleaned) || (float)$cleaned < 0) {
                        $errors[] = [
                            'row' => $rowNumber,
                            'code' => $code,
                            'field' => 'New Cost Price',
                            'message' => "Row {$rowNumber}: New Cost Price must be a valid non-negative number.",
                        ];
                    } else {
                        $newCostVal = (float)$cleaned;
                    }
                }
            }

            $newRetailVal = null;
            if ($hasRetailUpdate) {
                $cleaned = str_replace(',', '', $rawNewRetail);
                if (!is_numeric($cleaned) || (float)$cleaned < 0) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'code' => $code,
                        'field' => 'New Retail Price',
                        'message' => "Row {$rowNumber}: New Retail Price must be a valid non-negative number.",
                    ];
                } else {
                    $newRetailVal = (float)$cleaned;
                }
            }

            $newWholesaleVal = null;
            if ($hasWholesaleUpdate) {
                $cleaned = str_replace(',', '', $rawNewWholesale);
                if (!is_numeric($cleaned) || (float)$cleaned < 0) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'code' => $code,
                        'field' => 'New Wholesale Price',
                        'message' => "Row {$rowNumber}: New Wholesale Price must be a valid non-negative number.",
                    ];
                } else {
                    $newWholesaleVal = (float)$cleaned;
                }
            }

            $allCodes[] = $code;
            $updates[] = [
                'row' => $rowNumber,
                'code' => $code,
                'new_cost' => $newCostVal,
                'new_retail' => $newRetailVal,
                'new_wholesale' => $newWholesaleVal,
            ];
        }

        // Verify that all product codes exist in DB
        if (!empty($allCodes)) {
            $existingProducts = Product::whereIn('code', $allCodes)
                ->orWhereIn('sku', $allCodes)
                ->get()
                ->keyBy(function ($p) {
                    return strtolower(trim($p->code));
                });

            $existingVariants = ProductVariant::whereIn('sku', $allCodes)
                ->orWhereIn('barcode', $allCodes)
                ->get()
                ->keyBy(function ($v) {
                    return strtolower(trim($v->sku ?: $v->barcode));
                });

            foreach ($updates as $u) {
                $cLower = strtolower($u['code']);
                if (!isset($existingProducts[$cLower]) && !isset($existingVariants[$cLower])) {
                    $errors[] = [
                        'row' => $u['row'],
                        'code' => $u['code'],
                        'field' => 'Product Code',
                        'message' => "Row {$u['row']}: Product Code \"{$u['code']}\" does not exist in the database.",
                    ];
                }
            }
        }

        if (count($errors) > 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Price change blocked: ' . count($errors) . ' error(s) found. Zero prices were updated.',
                'error_count' => count($errors),
                'total_rows' => count($updates),
                'errors' => $errors,
            ], 422);
        }

        $updatedCount = 0;

        // Preserve secondary multi-tier prices when bulk-updating primary retail/wholesale price
        $replacePrimaryTier = static function ($existingTiers, float $newPrimary): array {
            if (is_array($existingTiers) && count($existingTiers) > 1) {
                $tiers = array_values(array_map('floatval', $existingTiers));
                $tiers[0] = $newPrimary;
                return $tiers;
            }
            return [$newPrimary];
        };

        DB::transaction(function () use ($updates, &$updatedCount, $canViewCost, $replacePrimaryTier) {
            foreach ($updates as $u) {
                $code = $u['code'];

                // 1. Prioritize variant lookup by SKU or Barcode
                $variant = ProductVariant::where('sku', $code)->orWhere('barcode', $code)->first();
                if ($variant) {
                    if ($canViewCost && $u['new_cost'] !== null) $variant->cost_price = $u['new_cost'];
                    if ($u['new_retail'] !== null) {
                        $variant->selling_price = $u['new_retail'];
                        $variant->retail_prices = $replacePrimaryTier($variant->retail_prices, (float)$u['new_retail']);
                    }
                    if ($u['new_wholesale'] !== null) {
                        $variant->wholesale_price = $u['new_wholesale'];
                        $variant->wholesale_prices = $replacePrimaryTier($variant->wholesale_prices, (float)$u['new_wholesale']);
                    }
                    $variant->save();

                    // If parent product exists and this is its only variant or matches parent code, sync parent too
                    $parent = Product::find($variant->product_id);
                    if ($parent && (!$parent->has_variants || $parent->code === $code || $parent->sku === $code)) {
                        if ($canViewCost && $u['new_cost'] !== null) {
                            $parent->cost_price = $u['new_cost'];
                            $parent->purchase_price = $u['new_cost'];
                        }
                        if ($u['new_retail'] !== null) {
                            $parent->retail_price = $u['new_retail'];
                            $parent->selling_price = $u['new_retail'];
                            $parent->retail_prices = $replacePrimaryTier($parent->retail_prices, (float)$u['new_retail']);
                        }
                        if ($u['new_wholesale'] !== null) {
                            $parent->wholesale_price = $u['new_wholesale'];
                            $parent->wholesale_prices = $replacePrimaryTier($parent->wholesale_prices, (float)$u['new_wholesale']);
                        }
                        $parent->save();
                    }
                    $updatedCount++;
                } else {
                    // 2. Fallback to Product code or SKU lookup
                    $product = Product::where('code', $code)->orWhere('sku', $code)->first();
                    if ($product) {
                        if ($canViewCost && $u['new_cost'] !== null) {
                            $product->cost_price = $u['new_cost'];
                            $product->purchase_price = $u['new_cost'];
                        }
                        if ($u['new_retail'] !== null) {
                            $product->retail_price = $u['new_retail'];
                            $product->selling_price = $u['new_retail'];
                            $product->retail_prices = $replacePrimaryTier($product->retail_prices, (float)$u['new_retail']);
                        }
                        if ($u['new_wholesale'] !== null) {
                            $product->wholesale_price = $u['new_wholesale'];
                            $product->wholesale_prices = $replacePrimaryTier($product->wholesale_prices, (float)$u['new_wholesale']);
                        }
                        $product->save();

                        // If has variants and user updated by parent product code, update child variants
                        if ($product->has_variants) {
                            ProductVariant::where('product_id', $product->id)->each(function ($v) use ($u, $canViewCost, $replacePrimaryTier) {
                                if ($canViewCost && $u['new_cost'] !== null) $v->cost_price = $u['new_cost'];
                                if ($u['new_retail'] !== null) {
                                    $v->selling_price = $u['new_retail'];
                                    $v->retail_prices = $replacePrimaryTier($v->retail_prices, (float)$u['new_retail']);
                                }
                                if ($u['new_wholesale'] !== null) {
                                    $v->wholesale_price = $u['new_wholesale'];
                                    $v->wholesale_prices = $replacePrimaryTier($v->wholesale_prices, (float)$u['new_wholesale']);
                                }
                                $v->save();
                            });
                        }
                        $updatedCount++;
                    }
                }
            }
        });

        \App\Http\Resources\ProductListResource::clearStaticCache();

        return response()->json([
            'status' => 'success',
            'message' => "Successfully updated prices and costs for {$updatedCount} products.",
            'updated_count' => $updatedCount,
        ]);
    }

    /**
     * Export all products to Microsoft Excel (.xlsx) with styled headers and auto-fit columns.
     */
    public function exportProducts(Request $request)
    {
        $accounting = app(\App\Services\PurchaseAccountingService::class);
        $allowedOutlets = $accounting->extractAllowedOutletIds($request);

        $rawWarehouseId = $request->input('warehouse_id');
        $filterWarehouseId = ($rawWarehouseId !== null && $rawWarehouseId !== '' && strtolower((string)$rawWarehouseId) !== 'all')
            ? (int)$rawWarehouseId
            : null;
        if ($filterWarehouseId !== null) {
            $accounting->assertOutletAccess($request, $filterWarehouseId, null);
        } elseif (!empty($allowedOutlets) && in_array(-1, $allowedOutlets, true)) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized outlet access.'], 403);
        }

        $effectiveWarehouseIds = $filterWarehouseId !== null
            ? [$filterWarehouseId]
            : (!empty($allowedOutlets) ? $allowedOutlets : null);

        $query = Product::with(['variants.values', 'unitLinks']);

        if ($effectiveWarehouseIds !== null) {
            $query->whereHas('stockBalances', function ($q) use ($effectiveWarehouseIds) {
                $q->whereIn('warehouse_id', $effectiveWarehouseIds);
            });
        }

        $products = $query->orderBy('id', 'desc')->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Products Catalog');

        $headers = [
            'Product Type',
            'Product Code',
            'Product Name',
            'Alternative Name (မြန်မာ)',
            'Category',
            'Brand',
            'Base Unit',
            'Purchase Unit',
            'Sale Unit',
            'Purchase Unit Links',
            'Sale Unit Links',
            'Product Cost',
            'Retail Price',
            'Wholesale Price',
            'Stock Alert',
            'Variation Name',
            'Variation Type',
            'Variation Code',
            'Stock Qty',
            'Status',
        ];

        // Header Row Setup
        $sheet->fromArray($headers, null, 'A1');
        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '2563EB'], // Royal Blue
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ];
        $sheet->getStyle('A1:T1')->applyFromArray($headerStyle);
        $sheet->getRowDimension(1)->setRowHeight(28);
        $sheet->freezePane('A2'); // Freeze top row

        $authUser = \App\Models\User::resolveFromRequest($request);
        $canViewCost = $authUser ? $authUser->hasPermission('products.view_cost') : false;

        // Pre-aggregate actual variant & single-product stock from stock_balances honoring warehouse_id / outlet scope (BUG-027)
        $allProductIds = $products->pluck('id')->filter()->unique()->values()->all();
        $singleStockMap = [];
        if ($effectiveWarehouseIds !== null && !empty($allProductIds)) {
            $singleStockMap = DB::table('stock_balances')
                ->whereIn('product_id', $allProductIds)
                ->where(function ($q) {
                    $q->whereNull('product_variant_id')->orWhere('product_variant_id', 0);
                })
                ->whereIn('warehouse_id', $effectiveWarehouseIds)
                ->selectRaw('product_id, COALESCE(SUM(quantity), 0) as total_qty')
                ->groupBy('product_id')
                ->pluck('total_qty', 'product_id')
                ->toArray();
        }

        $allVariantIds = $products
            ->flatMap(static fn($p) => $p->variants ? $p->variants->pluck('id') : collect())
            ->filter()
            ->unique()
            ->values()
            ->all();
        $variantStockMap = [];
        if (!empty($allVariantIds)) {
            $varStockQ = DB::table('stock_balances')
                ->whereIn('product_variant_id', $allVariantIds);
            if ($effectiveWarehouseIds !== null) {
                $varStockQ->whereIn('warehouse_id', $effectiveWarehouseIds);
            }
            $variantStockMap = $varStockQ
                ->selectRaw('product_variant_id, COALESCE(SUM(quantity), 0) as total_qty')
                ->groupBy('product_variant_id')
                ->pluck('total_qty', 'product_variant_id')
                ->toArray();
        }

        $currentRow = 2;

        foreach ($products as $p) {
            $baseUnit = $p->unit_name ?: 'Piece';
            $purchUnit = $p->purchase_unit ?: $baseUnit;
            $saleUnit = $p->sale_unit ?: $baseUnit;

            $purchLinks = $p->unitLinks->where('unit_type', 'purchase')->map(function ($l) {
                return $l->unit_name . ':' . (float)$l->conversion_rate;
            })->implode(', ');

            $saleLinks = $p->unitLinks->where('unit_type', 'sale')->map(function ($l) {
                return $l->unit_name . ':' . (float)$l->conversion_rate;
            })->implode(', ');

            $category = $p->category_name ?: 'General';
            $brand = $p->brand_name ?: 'Generic';
            $status = $p->status ?: ($p->is_active ? 'Active' : 'Inactive');

            if ($p->has_variants && $p->variants->isNotEmpty()) {
                foreach ($p->variants as $v) {
                    $vCost = (float)($v->cost_price ?: $p->cost_price);
                    $vRetail = (float)($v->selling_price ?: $p->retail_price);
                    $vWholesale = (float)($v->wholesale_price ?: $p->wholesale_price);

                    $varName = 'Variation';
                    $varType = $v->name ?: 'Standard';

                    if ($v->values && $v->values->isNotEmpty()) {
                        $attrNames = $v->values->pluck('attribute_name')->filter()->unique()->values();
                        if ($attrNames->isNotEmpty()) $varName = $attrNames->implode(' / ');
                        $attrVals = $v->values->pluck('attribute_value')->filter()->values();
                        if ($attrVals->isNotEmpty()) $varType = $attrVals->implode(' - ');
                    }

                    $vCode = $v->sku ?: ($v->barcode ?: $p->code);

                    $sheet->setCellValue("A{$currentRow}", 'Variation');
                    $sheet->setCellValueExplicit("B{$currentRow}", (string)$p->code, DataType::TYPE_STRING);
                    $sheet->setCellValue("C{$currentRow}", $p->name);
                    $sheet->setCellValue("D{$currentRow}", $p->alternative_name ?? '');
                    $sheet->setCellValue("E{$currentRow}", $category);
                    $sheet->setCellValue("F{$currentRow}", $brand);
                    $sheet->setCellValue("G{$currentRow}", $baseUnit);
                    $sheet->setCellValue("H{$currentRow}", $purchUnit);
                    $sheet->setCellValue("I{$currentRow}", $saleUnit);
                    $sheet->setCellValue("J{$currentRow}", $purchLinks);
                    $sheet->setCellValue("K{$currentRow}", $saleLinks);
                    $sheet->setCellValue("L{$currentRow}", $canViewCost ? $vCost : '');
                    $sheet->setCellValue("M{$currentRow}", $vRetail);
                    $sheet->setCellValue("N{$currentRow}", $vWholesale);
                    $sheet->setCellValue("O{$currentRow}", (float)($p->stock_alert ?: 10));
                    $sheet->setCellValue("P{$currentRow}", $varName);
                    $sheet->setCellValue("Q{$currentRow}", $varType);
                    $sheet->setCellValueExplicit("R{$currentRow}", (string)$vCode, DataType::TYPE_STRING);
                    $sheet->setCellValue("S{$currentRow}", (float)($variantStockMap[$v->id] ?? 0));
                    $sheet->setCellValue("T{$currentRow}", $v->is_active ? $status : 'Inactive');

                    $currentRow++;
                }
            } else {
                $sheet->setCellValue("A{$currentRow}", 'Single');
                $sheet->setCellValueExplicit("B{$currentRow}", (string)$p->code, DataType::TYPE_STRING);
                $sheet->setCellValue("C{$currentRow}", $p->name);
                $sheet->setCellValue("D{$currentRow}", $p->alternative_name ?? '');
                $sheet->setCellValue("E{$currentRow}", $category);
                $sheet->setCellValue("F{$currentRow}", $brand);
                $sheet->setCellValue("G{$currentRow}", $baseUnit);
                $sheet->setCellValue("H{$currentRow}", $purchUnit);
                $sheet->setCellValue("I{$currentRow}", $saleUnit);
                $sheet->setCellValue("J{$currentRow}", $purchLinks);
                $sheet->setCellValue("K{$currentRow}", $saleLinks);
                $sheet->setCellValue("L{$currentRow}", $canViewCost ? (float)$p->cost_price : '');
                $sheet->setCellValue("M{$currentRow}", (float)$p->retail_price);
                $sheet->setCellValue("N{$currentRow}", (float)$p->wholesale_price);
                $sheet->setCellValue("O{$currentRow}", (float)($p->stock_alert ?: 10));
                $sheet->setCellValue("P{$currentRow}", '');
                $sheet->setCellValue("Q{$currentRow}", '');
                $sheet->setCellValueExplicit("R{$currentRow}", (string)$p->code, DataType::TYPE_STRING);
                $singleStockQty = $effectiveWarehouseIds !== null
                    ? (float)($singleStockMap[$p->id] ?? 0)
                    : (float)$p->stock_quantity;
                $sheet->setCellValue("S{$currentRow}", $singleStockQty);
                $sheet->setCellValue("T{$currentRow}", $status);

                $currentRow++;
            }
        }

        // Auto-fit all columns A to T
        foreach (range('A', 'T') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $fileName = 'products_export_' . date('Y-m-d_His') . '.xlsx';

        return new StreamedResponse(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Download Excel/CSV templates for New Product Import or Bulk Price Changes.
     */
    public function downloadTemplate(Request $request)
    {
        $type = $request->input('type', 'import');

        if ($type === 'price_change') {
            $format = strtolower((string)$request->input('format', 'xlsx'));
            $headers = [
                'Product Code',
                'Product Name',
                'Variation Name',
                'Variation Type',
                'Current Cost',
                'New Cost Price',
                'Current Retail Price',
                'New Retail Price',
                'Current Wholesale Price',
                'New Wholesale Price',
            ];

            // 1. Deliver as UTF-8 Comma Delimited CSV with BOM for Windows Excel compatibility
            if ($format === 'csv') {
                $fileName = 'product_price_change_template.csv';
                $prefill = $request->boolean('prefill', true);
                $authUser = \App\Models\User::resolveFromRequest($request);
                $canViewCost = $authUser ? $authUser->hasPermission('products.view_cost') : false;

                return new StreamedResponse(function () use ($headers, $prefill, $canViewCost) {
                    $handle = fopen('php://output', 'w');
                    // UTF-8 BOM (\xEF\xBB\xBF) ensures Microsoft Excel on Windows parses Myanmar Unicode without mojibake
                    fwrite($handle, "\xEF\xBB\xBF");
                    fputcsv($handle, $headers);

                    if ($prefill) {
                        $products = Product::with(['variants.values'])->orderBy('name')->take(2000)->get();
                        foreach ($products as $p) {
                            if ($p->has_variants && $p->variants->isNotEmpty()) {
                                foreach ($p->variants as $v) {
                                    $vCost = (float)($v->cost_price ?: $p->cost_price);
                                    $vRetail = (float)($v->selling_price ?: $p->retail_price);
                                    $vWholesale = (float)($v->wholesale_price ?: $p->wholesale_price);

                                    $varName = 'Variation';
                                    $varType = $v->name ?: 'Standard';

                                    if ($v->values && $v->values->isNotEmpty()) {
                                        $attrNames = $v->values->pluck('attribute_name')->filter()->unique()->values();
                                        if ($attrNames->isNotEmpty()) $varName = $attrNames->implode(' / ');
                                        $attrVals = $v->values->pluck('attribute_value')->filter()->values();
                                        if ($attrVals->isNotEmpty()) $varType = $attrVals->implode(' - ');
                                    }

                                    $vCode = $v->sku ?: ($v->barcode ?: $p->code);

                                    fputcsv($handle, [
                                        $vCode,
                                        $p->name,
                                        $varName,
                                        $varType,
                                        $canViewCost ? $vCost : '',
                                        $canViewCost ? $vCost : '',
                                        $vRetail,
                                        $vRetail,
                                        $vWholesale,
                                        $vWholesale,
                                    ]);
                                }
                            } else {
                                $cost = (float)$p->cost_price;
                                $retail = (float)$p->retail_price;
                                $wholesale = (float)$p->wholesale_price;
                                fputcsv($handle, [
                                    $p->code,
                                    $p->name,
                                    '-',
                                    '-',
                                    $canViewCost ? $cost : '',
                                    $canViewCost ? $cost : '',
                                    $retail,
                                    $retail,
                                    $wholesale,
                                    $wholesale,
                                ]);
                            }
                        }
                    } else {
                        // Sample guide row
                        fputcsv($handle, [
                            '10001',
                            'Classic Cheeseburger Deluxe',
                            '-',
                            '-',
                            $canViewCost ? 4500 : '',
                            $canViewCost ? 4800 : '',
                            8500,
                            9000,
                            7500,
                            8000,
                        ]);
                    }
                    fclose($handle);
                }, 200, [
                    'Content-Type' => 'text/csv; charset=UTF-8',
                    'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
                    'Cache-Control' => 'max-age=0, no-cache, must-revalidate',
                    'Pragma' => 'public',
                ]);
            }

            // 2. Deliver as Microsoft Excel (.xlsx)
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Product Price Change');
            $sheet->fromArray($headers, null, 'A1');

            $sheet->getStyle('A1:J1')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '10B981']], // Emerald Green
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getRowDimension(1)->setRowHeight(26);
            $sheet->freezePane('A2');

            // Option to prefill with current products catalog
            $prefill = $request->boolean('prefill', true);
            $authUser = \App\Models\User::resolveFromRequest($request);
            $canViewCost = $authUser ? $authUser->hasPermission('products.view_cost') : false;

            $currentRow = 2;

            if ($prefill) {
                $products = Product::with(['variants.values'])->orderBy('name')->take(2000)->get();
                foreach ($products as $p) {
                    if ($p->has_variants && $p->variants->isNotEmpty()) {
                        foreach ($p->variants as $v) {
                            $vCost = (float)($v->cost_price ?: $p->cost_price);
                            $vRetail = (float)($v->selling_price ?: $p->retail_price);
                            $vWholesale = (float)($v->wholesale_price ?: $p->wholesale_price);

                            $varName = 'Variation';
                            $varType = $v->name ?: 'Standard';

                            if ($v->values && $v->values->isNotEmpty()) {
                                $attrNames = $v->values->pluck('attribute_name')->filter()->unique()->values();
                                if ($attrNames->isNotEmpty()) $varName = $attrNames->implode(' / ');
                                $attrVals = $v->values->pluck('attribute_value')->filter()->values();
                                if ($attrVals->isNotEmpty()) $varType = $attrVals->implode(' - ');
                            }

                            $vCode = $v->sku ?: ($v->barcode ?: $p->code);

                            $sheet->setCellValueExplicit("A{$currentRow}", (string)$vCode, DataType::TYPE_STRING);
                            $sheet->setCellValue("B{$currentRow}", $p->name);
                            $sheet->setCellValue("C{$currentRow}", $varName);
                            $sheet->setCellValue("D{$currentRow}", $varType);
                            $sheet->setCellValue("E{$currentRow}", $canViewCost ? $vCost : '');
                            $sheet->setCellValue("F{$currentRow}", $canViewCost ? $vCost : '');
                            $sheet->setCellValue("G{$currentRow}", $vRetail);
                            $sheet->setCellValue("H{$currentRow}", $vRetail);
                            $sheet->setCellValue("I{$currentRow}", $vWholesale);
                            $sheet->setCellValue("J{$currentRow}", $vWholesale);
                            $currentRow++;
                        }
                    } else {
                        $cost = (float)$p->cost_price;
                        $retail = (float)$p->retail_price;
                        $wholesale = (float)$p->wholesale_price;

                        $sheet->setCellValueExplicit("A{$currentRow}", (string)$p->code, DataType::TYPE_STRING);
                        $sheet->setCellValue("B{$currentRow}", $p->name);
                        $sheet->setCellValue("C{$currentRow}", '-');
                        $sheet->setCellValue("D{$currentRow}", '-');
                        $sheet->setCellValue("E{$currentRow}", $canViewCost ? $cost : '');
                        $sheet->setCellValue("F{$currentRow}", $canViewCost ? $cost : '');
                        $sheet->setCellValue("G{$currentRow}", $retail);
                        $sheet->setCellValue("H{$currentRow}", $retail);
                        $sheet->setCellValue("I{$currentRow}", $wholesale);
                        $sheet->setCellValue("J{$currentRow}", $wholesale);
                        $currentRow++;
                    }
                }
            } else {
                // Sample guide row
                $sheet->setCellValueExplicit('A2', '10001', DataType::TYPE_STRING);
                $sheet->setCellValue('B2', 'Classic Cheeseburger Deluxe');
                $sheet->setCellValue('C2', '-');
                $sheet->setCellValue('D2', '-');
                $sheet->setCellValue('E2', 4500.0);
                $sheet->setCellValue('F2', 4800.0);
                $sheet->setCellValue('G2', 8500.0);
                $sheet->setCellValue('H2', 9000.0);
                $sheet->setCellValue('I2', 7500.0);
                $sheet->setCellValue('J2', 8000.0);
            }

            foreach (range('A', 'J') as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }

            $fileName = 'product_price_change_template.xlsx';
        } else {
            // New Product Import Template
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Product Import Template');
            $headers = [
                'Product Type',
                'Product Code',
                'Product Name',
                'Alternative Name (မြန်မာ)',
                'Category',
                'Brand',
                'Base Unit',
                'Purchase Unit',
                'Sale Unit',
                'Purchase Unit Links',
                'Sale Unit Links',
                'Product Cost',
                'Retail Price',
                'Wholesale Price',
                'Stock Alert',
                'Variation Name',
                'Variation Type',
                'Variation Code',
                'Stock Qty',
                'Status',
            ];
            $sheet->fromArray($headers, null, 'A1');

            $sheet->getStyle('A1:T1')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '2563EB']], // Blue
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getRowDimension(1)->setRowHeight(26);
            $sheet->freezePane('A2');

            // Sample Rows
            $sampleRows = [
                [
                    'Single', '10001', 'Classic Cheeseburger Deluxe', 'ချိစ်ဘာဂါ (Classic)',
                    'Main Dishes', 'Burger Club', 'Plate', 'Plate', 'Plate',
                    '', 'Box:10, Plate:1', 4500, 8500, 7500, 10, '', '', '10001', 50, 'Active',
                ],
                [
                    'Single', '10002', 'Spicy Seafood Fried Rice', 'ပင်လယ်စာ ထမင်းကြော်စပ်စပ်',
                    'Rice Dishes', 'Chef Special', 'Plate', 'Plate', 'Plate',
                    '', 'Plate:1', 3500, 7000, 6000, 15, '', '', '10002', 40, 'Active',
                ],
                [
                    'Variation', '10408', 'Premium Cotton Polo T-Shirt', 'ပိုလိုတီရှပ်',
                    'Apparel', 'Polo Classic', 'Piece', 'Box', 'Piece',
                    'Box:24, Piece:1', 'Box:24, Pack:6, Piece:1', 5000, 12000, 10000, 10,
                    'Color', 'Red', '1040801', 20, 'Active',
                ],
                [
                    'Variation', '10408', 'Premium Cotton Polo T-Shirt', 'ပိုလိုတီရှပ်',
                    'Apparel', 'Polo Classic', 'Piece', 'Box', 'Piece',
                    'Box:24, Piece:1', 'Box:24, Pack:6, Piece:1', 5000, 12000, 10000, 10,
                    'Color', 'Blue', '1040802', 25, 'Active',
                ],
            ];

            $r = 2;
            foreach ($sampleRows as $sRow) {
                $sheet->setCellValue("A{$r}", $sRow[0]);
                $sheet->setCellValueExplicit("B{$r}", (string)$sRow[1], DataType::TYPE_STRING);
                $sheet->setCellValue("C{$r}", $sRow[2]);
                $sheet->setCellValue("D{$r}", $sRow[3]);
                $sheet->setCellValue("E{$r}", $sRow[4]);
                $sheet->setCellValue("F{$r}", $sRow[5]);
                $sheet->setCellValue("G{$r}", $sRow[6]);
                $sheet->setCellValue("H{$r}", $sRow[7]);
                $sheet->setCellValue("I{$r}", $sRow[8]);
                $sheet->setCellValue("J{$r}", $sRow[9]);
                $sheet->setCellValue("K{$r}", $sRow[10]);
                $sheet->setCellValue("L{$r}", $sRow[11]);
                $sheet->setCellValue("M{$r}", $sRow[12]);
                $sheet->setCellValue("N{$r}", $sRow[13]);
                $sheet->setCellValue("O{$r}", $sRow[14]);
                $sheet->setCellValue("P{$r}", $sRow[15]);
                $sheet->setCellValue("Q{$r}", $sRow[16]);
                $sheet->setCellValueExplicit("R{$r}", (string)$sRow[17], DataType::TYPE_STRING);
                $sheet->setCellValue("S{$r}", $sRow[18]);
                $sheet->setCellValue("T{$r}", $sRow[19]);
                $r++;
            }

            foreach (range('A', 'T') as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }

            $fileName = 'product_import_sample_template.xlsx';
        }

        return new StreamedResponse(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Map flexible column header names for product import.
     */
    private function mapImportHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $index => $raw) {
            $clean = strtolower(trim((string)$raw));
            if (in_array($clean, ['product code', 'code', 'sku', 'barcode', 'item code'])) {
                $map['code'] = $index;
            } elseif (in_array($clean, ['product name', 'name', 'item name'])) {
                $map['name'] = $index;
            } elseif (in_array($clean, ['product type', 'type'])) {
                $map['type'] = $index;
            } elseif (in_array($clean, ['alternative name (မြန်မာ)', 'alternative name', 'alt_name', 'burmese name'])) {
                $map['alt_name'] = $index;
            } elseif (in_array($clean, ['category', 'category name'])) {
                $map['category'] = $index;
            } elseif (in_array($clean, ['brand', 'brand name'])) {
                $map['brand'] = $index;
            } elseif (in_array($clean, ['base unit', 'unit', 'unit name'])) {
                $map['unit'] = $index;
            } elseif (in_array($clean, ['purchase unit', 'purch unit'])) {
                $map['purch_unit'] = $index;
            } elseif (in_array($clean, ['sale unit'])) {
                $map['sale_unit'] = $index;
            } elseif (in_array($clean, ['purchase unit links', 'purch unit links'])) {
                $map['purch_links'] = $index;
            } elseif (in_array($clean, ['sale unit links'])) {
                $map['sale_links'] = $index;
            } elseif (in_array($clean, ['product cost', 'cost price', 'cost', 'purchase price'])) {
                $map['cost'] = $index;
            } elseif (in_array($clean, ['retail price', 'selling price', 'price', 'product price'])) {
                $map['price'] = $index;
            } elseif (in_array($clean, ['wholesale price', 'wholesale'])) {
                $map['wholesale'] = $index;
            } elseif (in_array($clean, ['stock alert', 'alert quantity', 'low stock alert'])) {
                $map['alert'] = $index;
            } elseif (in_array($clean, ['variation name'])) {
                $map['var_name'] = $index;
            } elseif (in_array($clean, ['variation type'])) {
                $map['var_type'] = $index;
            } elseif (in_array($clean, ['variation code', 'variant code', 'variant sku'])) {
                $map['var_code'] = $index;
            } elseif (in_array($clean, ['stock qty', 'opening stock', 'stock quantity', 'stock'])) {
                $map['stock'] = $index;
            } elseif (in_array($clean, ['status'])) {
                $map['status'] = $index;
            }
        }
        return $map;
    }

    /**
     * Map flexible column header names for price change.
     */
    private function mapPriceChangeHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $index => $raw) {
            $clean = strtolower(trim((string)$raw));
            if (in_array($clean, ['product code', 'code', 'sku', 'barcode', 'item code', 'variation code', 'variant code'])) {
                $map['code'] = $index;
            } elseif (in_array($clean, ['product name', 'name', 'item name'])) {
                $map['name'] = $index;
            } elseif (in_array($clean, ['variation name', 'variant name', 'attribute name'])) {
                $map['variation_name'] = $index;
            } elseif (in_array($clean, ['variation type', 'variant type', 'attribute value', 'variation'])) {
                $map['variation_type'] = $index;
            } elseif (in_array($clean, ['current cost', 'current cost price', 'old cost'])) {
                $map['current_cost'] = $index;
            } elseif (in_array($clean, ['new cost price', 'new cost', 'cost price', 'cost', 'product cost', 'product_cost'])) {
                $map['new_cost'] = $index;
            } elseif (in_array($clean, ['current retail price', 'current price', 'old price', 'current retail'])) {
                $map['current_retail'] = $index;
            } elseif (in_array($clean, ['new retail price', 'new price', 'retail price', 'selling price', 'price'])) {
                $map['new_retail'] = $index;
            } elseif (in_array($clean, ['current wholesale price', 'current wholesale', 'old wholesale'])) {
                $map['current_wholesale'] = $index;
            } elseif (in_array($clean, ['new wholesale price', 'new wholesale', 'wholesale price', 'wholesale'])) {
                $map['new_wholesale'] = $index;
            }
        }
        return $map;
    }

    /**
     * Parse unit link string (e.g. "Box:20, Pack:5, Piece:1").
     */
    private function parseUnitLinks(string $purchLinks, string $saleLinks): array
    {
        $links = [];
        $parseGroup = function (string $str, string $type) use (&$links) {
            if (empty($str)) return;
            $parts = explode(',', $str);
            foreach ($parts as $p) {
                $p = trim($p);
                if (empty($p)) continue;
                $sub = explode(':', $p);
                $uName = trim($sub[0] ?? '');
                $rate = (float)($sub[1] ?? 1.0);
                if (!empty($uName) && $rate > 0) {
                    $links[] = [
                        'unit_name' => $uName,
                        'unit_type' => $type,
                        'conversion_rate' => $rate,
                    ];
                }
            }
        };

        $parseGroup($purchLinks, 'purchase');
        $parseGroup($saleLinks, 'sale');
        return $links;
    }
}
