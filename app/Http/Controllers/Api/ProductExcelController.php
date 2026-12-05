<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\ProductVariant;
use App\Services\ProductCreateService;
use App\Support\StrictUtf8CsvParser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductExcelController extends Controller
{
    private const IDEMPOTENCY_TTL_SECONDS = 7200; // 2 hours
    private const LOCK_TTL_SECONDS = 300;         // 5 minutes

    /**
     * Import new products strictly from Excel CSV UTF-8 (Comma delimited)
     * with upload integrity verification (SHA-256 / byte size / row count),
     * dry-run pre-flight validation, strict All-or-Nothing atomicity,
     * and network-drop idempotency protection.
     */
    public function importNewProducts(Request $request, ProductCreateService $createService)
    {
        $request->validate([
            'file' => 'required|file|max:20480', // max 20MB
        ]);

        $file = $request->file('file');
        $parsed = StrictUtf8CsvParser::parseUploadedFile($file, [
            'expected_size' => $request->input('file_size'),
            'expected_sha256' => $request->input('file_sha256'),
            'expected_row_count' => $request->input('expected_row_count'),
        ]);

        if (!$parsed['ok']) {
            return response()->json([
                'status' => 'error',
                'error_code' => $parsed['error_code'] ?? 'INVALID_CSV',
                'message' => $parsed['message'] ?? StrictUtf8CsvParser::FORMAT_ERROR_MESSAGE,
                'error_count' => isset($parsed['errors']) ? count($parsed['errors']) : 0,
                'errors' => $parsed['errors'] ?? [],
            ], 422);
        }

        $isDryRun = $request->boolean('dry_run', false);
        $authUser = \App\Models\User::resolveFromRequest($request);
        $userId = (int) ($authUser?->id ?? 0);
        $idempotencyKey = trim((string) ($request->input('idempotency_key') ?? $request->header('X-Idempotency-Key') ?? ''));
        $fileSha = (string) $parsed['sha256'];

        // 0. Network-drop idempotency replay check (if commit already completed before connection dropped)
        if (!$isDryRun && $idempotencyKey !== '') {
            $receiptKey = $this->receiptCacheKey('new_products', $userId, $idempotencyKey);
            $existingReceipt = Cache::get($receiptKey);
            if (is_array($existingReceipt) && ($existingReceipt['file_sha256'] ?? '') === $fileSha) {
                return response()->json([
                    'status' => 'success',
                    'idempotent_replay' => true,
                    'message' => $existingReceipt['message'],
                    'imported_count' => (int) ($existingReceipt['imported_count'] ?? 0),
                    'row_count' => (int) ($existingReceipt['row_count'] ?? 0),
                    'file_sha256' => $fileSha,
                ]);
            }
        }

        // 1. Map & verify essential CSV headers
        $headerMap = $this->mapImportHeaders($parsed['headers']);
        $missingHeaders = [];
        foreach ([
            'code' => 'Product Code',
            'name' => 'Product Name',
            'category' => 'Category',
            'unit' => 'Base Unit',
            'cost' => 'Product Cost',
            'price' => 'Retail Price',
        ] as $key => $label) {
            if (!isset($headerMap[$key])) {
                $missingHeaders[] = $label;
            }
        }
        if (!empty($missingHeaders)) {
            return response()->json([
                'status' => 'error',
                'error_code' => 'MISSING_HEADERS',
                'message' => 'Missing required CSV header column(s): ' . implode(', ', $missingHeaders) . '. Please use the official UTF-8 CSV template.',
                'error_count' => count($missingHeaders),
                'errors' => array_map(static fn ($col) => [
                    'row' => 1,
                    'code' => '',
                    'field' => $col,
                    'message' => "Row 1 (Header): Required column \"{$col}\" is missing.",
                ], $missingHeaders),
            ], 422);
        }

        // 2. RBAC & Outlet authorization check
        $accounting = app(\App\Services\PurchaseAccountingService::class);
        $canViewCost = $accounting->canViewCost($request);
        $allowedOutlets = $accounting->extractAllowedOutletIds($request);

        $warehouseId = $request->input('warehouse_id');
        if ($warehouseId && strcasecmp((string) $warehouseId, 'all') !== 0) {
            $accounting->assertOutletAccess($request, (int) $warehouseId, null);
            $warehouseId = (int) $warehouseId;
        } elseif (!empty($allowedOutlets) && !in_array(-1, $allowedOutlets, true)) {
            $warehouseId = (int) $allowedOutlets[0];
        } elseif (!empty($allowedOutlets) && in_array(-1, $allowedOutlets, true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized outlet access.',
            ], 403);
        } else {
            $warehouseId = null;
        }

        // 3. Comprehensive Pre-Validation Phase (Zero DB Writes)
        $errors = [];
        $seenCodesInFile = [];        // lower(code) => ['row' => int, 'is_variation' => bool, 'name' => string, 'category' => string, 'unit' => string]
        $seenVariantCodesInFile = []; // lower(var_code) => row_number
        $parsedItems = [];
        $allCodes = [];
        $allVariantCodes = [];

        foreach ($parsed['rows'] as $entry) {
            $rowNumber = (int) $entry['row_number'];
            $row = $entry['values'];

            $code = $this->cleanCodeCell($row[$headerMap['code']] ?? '');
            $name = trim((string) ($row[$headerMap['name']] ?? ''));
            $rawType = isset($headerMap['type']) ? trim((string) ($row[$headerMap['type']] ?? '')) : '';
            $typeLower = strtolower($rawType);

            if ($rawType === '') {
                $type = 'Single';
                $isVariation = false;
            } elseif (in_array($typeLower, ['single', 'single product'], true)) {
                $type = 'Single';
                $isVariation = false;
            } elseif (in_array($typeLower, ['variation', 'variable'], true)) {
                $type = 'Variation';
                $isVariation = true;
            } else {
                $type = $rawType;
                $isVariation = false;
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code ?: '(Blank)',
                    'field' => 'Product Type',
                    'message' => "Row {$rowNumber}: Invalid Product Type \"{$rawType}\". Must be \"Single\" or \"Variation\".",
                ];
            }

            $altName = isset($headerMap['alt_name']) ? trim((string) ($row[$headerMap['alt_name']] ?? '')) : null;
            $category = trim((string) ($row[$headerMap['category']] ?? ''));
            $brand = isset($headerMap['brand']) ? trim((string) ($row[$headerMap['brand']] ?? '')) : '';
            if ($brand === '') {
                $brand = 'Generic';
            }
            $baseUnit = trim((string) ($row[$headerMap['unit']] ?? ''));
            $purchUnit = isset($headerMap['purch_unit']) ? trim((string) ($row[$headerMap['purch_unit']] ?? '')) : '';
            if ($purchUnit === '') {
                $purchUnit = $baseUnit;
            }
            $saleUnit = isset($headerMap['sale_unit']) ? trim((string) ($row[$headerMap['sale_unit']] ?? '')) : '';
            if ($saleUnit === '') {
                $saleUnit = $baseUnit;
            }
            $purchLinksRaw = isset($headerMap['purch_links']) ? trim((string) ($row[$headerMap['purch_links']] ?? '')) : '';
            $saleLinksRaw = isset($headerMap['sale_links']) ? trim((string) ($row[$headerMap['sale_links']] ?? '')) : '';

            $rawCost = trim((string) ($row[$headerMap['cost']] ?? ''));
            $rawPrice = trim((string) ($row[$headerMap['price']] ?? ''));
            $rawWholesale = isset($headerMap['wholesale']) ? trim((string) ($row[$headerMap['wholesale']] ?? '')) : '';
            $rawAlert = isset($headerMap['alert']) ? trim((string) ($row[$headerMap['alert']] ?? '')) : '';
            $rawStock = isset($headerMap['stock']) ? trim((string) ($row[$headerMap['stock']] ?? '')) : '';
            $rawStatus = isset($headerMap['status']) ? trim((string) ($row[$headerMap['status']] ?? '')) : '';

            $varName = isset($headerMap['var_name']) ? trim((string) ($row[$headerMap['var_name']] ?? '')) : '';
            $varType = isset($headerMap['var_type']) ? trim((string) ($row[$headerMap['var_type']] ?? '')) : '';
            $varCode = isset($headerMap['var_code']) ? $this->cleanCodeCell($row[$headerMap['var_code']] ?? '') : '';

            // Rule 1 & 2: Product Code required + case-insensitive in-file duplicate / variation consistency
            $codeLower = strtolower($code);
            if ($code === '') {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => '(Blank)',
                    'field' => 'Product Code',
                    'message' => "Row {$rowNumber}: Product Code is required and cannot be blank.",
                ];
            } elseif (mb_strlen($code) > 100) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code,
                    'field' => 'Product Code',
                    'message' => "Row {$rowNumber}: Product Code exceeds 100 characters.",
                ];
            } else {
                if (isset($seenCodesInFile[$codeLower])) {
                    $firstEntry = $seenCodesInFile[$codeLower];
                    if (!$isVariation || !$firstEntry['is_variation']) {
                        $firstRow = $firstEntry['row'];
                        $errors[] = [
                            'row' => $rowNumber,
                            'code' => $code,
                            'field' => 'Product Code',
                            'message' => "Row {$rowNumber}: Duplicate Product Code \"{$code}\" found in CSV (already declared at Row {$firstRow}).",
                        ];
                    } else {
                        // All rows of the same Variation parent MUST share consistent Product Name, Category, Base Unit
                        if (
                            strcasecmp($firstEntry['name'], $name) !== 0 ||
                            strcasecmp($firstEntry['category'], $category) !== 0 ||
                            strcasecmp($firstEntry['unit'], $baseUnit) !== 0
                        ) {
                            $firstRow = $firstEntry['row'];
                            $errors[] = [
                                'row' => $rowNumber,
                                'code' => $code,
                                'field' => 'Product Code',
                                'message' => "Row {$rowNumber}: Variation rows sharing Product Code \"{$code}\" must have matching Product Name, Category, and Base Unit as Row {$firstRow}.",
                            ];
                        }
                    }
                } else {
                    $seenCodesInFile[$codeLower] = [
                        'row' => $rowNumber,
                        'is_variation' => $isVariation,
                        'name' => $name,
                        'category' => $category,
                        'unit' => $baseUnit,
                    ];
                    $allCodes[] = $code;
                }
            }

            // Variation-specific rules
            if ($isVariation) {
                if ($varName === '' && $varType === '') {
                    $errors[] = [
                        'row' => $rowNumber,
                        'code' => $code ?: '(Blank)',
                        'field' => 'Variation Name / Type',
                        'message' => "Row {$rowNumber}: Variation product requires a Variation Name or Variation Type.",
                    ];
                }
                if ($varCode === '') {
                    $errors[] = [
                        'row' => $rowNumber,
                        'code' => $code ?: '(Blank)',
                        'field' => 'Variation Code',
                        'message' => "Row {$rowNumber}: Variation Code is required for Variation products.",
                    ];
                } else {
                    $vKey = strtolower($varCode);
                    if ($codeLower !== '' && $vKey === $codeLower) {
                        $errors[] = [
                            'row' => $rowNumber,
                            'code' => $varCode,
                            'field' => 'Variation Code',
                            'message' => "Row {$rowNumber}: Variation Code \"{$varCode}\" cannot be identical to parent Product Code \"{$code}\".",
                        ];
                    } elseif (isset($seenVariantCodesInFile[$vKey])) {
                        $firstRow = $seenVariantCodesInFile[$vKey];
                        $errors[] = [
                            'row' => $rowNumber,
                            'code' => $varCode,
                            'field' => 'Variation Code',
                            'message' => "Row {$rowNumber}: Duplicate Variation Code \"{$varCode}\" found in CSV (already declared at Row {$firstRow}).",
                        ];
                    } else {
                        $seenVariantCodesInFile[$vKey] = $rowNumber;
                        $allVariantCodes[] = $varCode;
                    }
                }
            }

            // Rule 3: Product Name required
            if ($name === '') {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code ?: '(Blank)',
                    'field' => 'Product Name',
                    'message' => "Row {$rowNumber}: Product Name is required.",
                ];
            }

            // Rule 4: Category required
            if ($category === '') {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code ?: '(Blank)',
                    'field' => 'Category',
                    'message' => "Row {$rowNumber}: Category is required.",
                ];
            }

            // Rule 5: Base Unit required
            if ($baseUnit === '') {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code ?: '(Blank)',
                    'field' => 'Base Unit',
                    'message' => "Row {$rowNumber}: Base Unit is required.",
                ];
            }

            // Rule 6: Product Cost (required non-negative single number + cost RBAC)
            $costParsed = $this->parseCsvPrice($rawCost, false);
            $costVal = ($costParsed !== null && !empty($costParsed)) ? $costParsed[0] : null;
            if ($costVal === null) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code ?: '(Blank)',
                    'field' => 'Product Cost',
                    'message' => "Row {$rowNumber}: Product Cost is required and must be a valid non-negative number.",
                ];
            } elseif (!$canViewCost && $costVal > 0.0001) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code ?: '(Blank)',
                    'field' => 'Product Cost',
                    'message' => "Row {$rowNumber}: Access Denied — you do not have permission (products.view_cost) to import cost prices.",
                ];
            }

            // Rule 7: Retail Price (required non-negative number)
            $retailParsed = $this->parseCsvPrice($rawPrice, true);
            $priceVal = ($retailParsed !== null && !empty($retailParsed)) ? $retailParsed[0] : null;
            if ($priceVal === null) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code ?: '(Blank)',
                    'field' => 'Retail Price',
                    'message' => "Row {$rowNumber}: Retail Price is required and must be a valid non-negative number.",
                ];
            }

            // Rule 8: Wholesale Price (optional if empty; non-negative if provided)
            $wholesaleParsed = $rawWholesale === '' ? [] : $this->parseCsvPrice($rawWholesale, true);
            $wholesaleVal = ($wholesaleParsed !== null && !empty($wholesaleParsed)) ? $wholesaleParsed[0] : 0.0;
            if ($rawWholesale !== '' && $wholesaleParsed === null) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code ?: '(Blank)',
                    'field' => 'Wholesale Price',
                    'message' => "Row {$rowNumber}: Wholesale Price must be a valid non-negative number.",
                ];
            }

            // Rule 9: Stock Alert (optional if empty -> 10; strict non-negative number if provided)
            $alertVal = 10.0;
            if ($rawAlert !== '') {
                $alertNum = $this->parseStrictNonNegativeNumber($rawAlert);
                if ($alertNum === null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'code' => $code ?: '(Blank)',
                        'field' => 'Stock Alert',
                        'message' => "Row {$rowNumber}: Stock Alert must be a valid non-negative number.",
                    ];
                } else {
                    $alertVal = $alertNum;
                }
            }

            // Rule 10: Opening Stock Qty (optional if empty -> 0; strict non-negative number if provided)
            $stockVal = 0.0;
            if ($rawStock !== '') {
                $stockNum = $this->parseStrictNonNegativeNumber($rawStock);
                if ($stockNum === null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'code' => $code ?: '(Blank)',
                        'field' => 'Stock Qty',
                        'message' => "Row {$rowNumber}: Stock Qty must be a valid non-negative number.",
                    ];
                } else {
                    $stockVal = $stockNum;
                }
            }

            // Rule 11: Status (optional if empty -> Active; must be Active or Inactive)
            $status = 'Active';
            if ($rawStatus !== '') {
                if (strcasecmp($rawStatus, 'Active') === 0) {
                    $status = 'Active';
                } elseif (strcasecmp($rawStatus, 'Inactive') === 0) {
                    $status = 'Inactive';
                } else {
                    $errors[] = [
                        'row' => $rowNumber,
                        'code' => $code ?: '(Blank)',
                        'field' => 'Status',
                        'message' => "Row {$rowNumber}: Invalid Status \"{$rawStatus}\". Must be \"Active\" or \"Inactive\".",
                    ];
                }
            }

            // Rule 12: Unit Links strict validation (UnitName:PositiveRate)
            $parsedUnitLinks = [];
            $unitLinkErrors = [];
            $this->parseAndValidateUnitLinks($purchLinksRaw, 'purchase', $parsedUnitLinks, $unitLinkErrors, $rowNumber, $code);
            $this->parseAndValidateUnitLinks($saleLinksRaw, 'sale', $parsedUnitLinks, $unitLinkErrors, $rowNumber, $code);
            foreach ($unitLinkErrors as $ule) {
                $errors[] = $ule;
            }

            $parsedItems[] = [
                'row' => $rowNumber,
                'type' => $type,
                'code' => $code,
                'sku' => $code,
                'barcode' => $code,
                'name' => $name,
                'alternative_name' => $altName !== '' ? $altName : null,
                'category_name' => $category,
                'brand_name' => $brand,
                'unit_name' => $baseUnit,
                'purchase_unit' => $purchUnit,
                'sale_unit' => $saleUnit,
                'unit_links' => $parsedUnitLinks,
                'cost_price' => (float) ($costVal ?? 0.0),
                'purchase_price' => (float) ($costVal ?? 0.0),
                'retail_price' => (float) ($priceVal ?? 0.0),
                'selling_price' => (float) ($priceVal ?? 0.0),
                'retail_prices' => $retailParsed ?? [],
                'wholesale_price' => (float) $wholesaleVal,
                'wholesale_prices' => $wholesaleParsed ?? [],
                'alert_quantity' => $alertVal,
                'stock_alert' => $alertVal,
                'stock_quantity' => $stockVal,
                'status' => $status,
                'is_active' => $status === 'Active',
                'var_name' => $varName,
                'var_type' => $varType,
                'var_code' => $varCode,
            ];
        }

        // Cross-check: Variation Code in file must not collide with any Parent Product Code in file
        foreach ($seenVariantCodesInFile as $vLower => $vRowNo) {
            if (isset($seenCodesInFile[$vLower])) {
                $pRowNo = $seenCodesInFile[$vLower]['row'];
                $errors[] = [
                    'row' => $vRowNo,
                    'code' => $vLower,
                    'field' => 'Variation Code',
                    'message' => "Row {$vRowNo}: Variation Code conflicts with Parent Product Code at Row {$pRowNo}.",
                ];
            }
        }

        // Rule 13: Chunked Database Duplicate Check (includes soft-deleted rows + code/sku/barcode)
        $allCodesToCheck = array_values(array_unique(array_merge($allCodes, $allVariantCodes)));
        if (!empty($allCodesToCheck)) {
            $existingDbCodes = [];
            $existingVariantSkus = [];

            foreach (array_chunk($allCodesToCheck, 500) as $chunk) {
                $prodRows = Product::withTrashed()
                    ->where(function ($q) use ($chunk) {
                        $q->whereIn('code', $chunk)
                            ->orWhereIn('sku', $chunk)
                            ->orWhereIn('barcode', $chunk);
                    })
                    ->select(['code', 'sku', 'barcode'])
                    ->get();
                foreach ($prodRows as $pr) {
                    foreach ([$pr->code, $pr->sku, $pr->barcode] as $val) {
                        $norm = strtolower(trim((string) $val));
                        if ($norm !== '') {
                            $existingDbCodes[$norm] = true;
                        }
                    }
                }

                $varRows = ProductVariant::withTrashed()
                    ->where(function ($q) use ($chunk) {
                        $q->whereIn('sku', $chunk)
                            ->orWhereIn('barcode', $chunk);
                    })
                    ->select(['sku', 'barcode'])
                    ->get();
                foreach ($varRows as $vr) {
                    foreach ([$vr->sku, $vr->barcode] as $val) {
                        $norm = strtolower(trim((string) $val));
                        if ($norm !== '') {
                            $existingVariantSkus[$norm] = true;
                        }
                    }
                }
            }

            $reportedParentDupes = [];
            foreach ($parsedItems as $item) {
                $cLower = strtolower($item['code']);
                if ($cLower !== '' && !isset($reportedParentDupes[$cLower]) && (isset($existingDbCodes[$cLower]) || isset($existingVariantSkus[$cLower]))) {
                    $reportedParentDupes[$cLower] = true;
                    $errors[] = [
                        'row' => $item['row'],
                        'code' => $item['code'],
                        'field' => 'Product Code',
                        'message' => "Row {$item['row']}: Product Code \"{$item['code']}\" already exists in the database.",
                    ];
                }
                $isVarRow = $item['type'] === 'Variation';
                $vCodeLower = strtolower(trim((string) ($item['var_code'] ?? '')));
                if (
                    $isVarRow && $vCodeLower !== '' && $vCodeLower !== $cLower &&
                    (isset($existingDbCodes[$vCodeLower]) || isset($existingVariantSkus[$vCodeLower]))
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

        // Group products (Single & Variation) so dry-run reports exact product count too
        $groupedPayloads = $this->groupImportPayloads($parsedItems);

        // STRICT ALL-OR-NOTHING ATOMICITY CHECK: If EVEN ONE error exists, import ZERO records!
        if (!empty($errors)) {
            usort($errors, static fn ($a, $b) => ((int) ($a['row'] ?? 0)) <=> ((int) ($b['row'] ?? 0)));
            return response()->json([
                'status' => 'error',
                'error_code' => 'VALIDATION_FAILED',
                'message' => 'CSV import blocked: ' . count($errors) . ' validation error(s) found. Zero records were imported.',
                'error_count' => count($errors),
                'total_rows' => count($parsedItems),
                'product_count' => count($groupedPayloads),
                'errors' => $errors,
            ], 422);
        }

        // Pre-flight dry-run mode: verified 100% clean against live DB with zero writes
        if ($isDryRun) {
            return response()->json([
                'status' => 'success',
                'dry_run' => true,
                'message' => 'All ' . count($parsedItems) . ' CSV row(s) (' . count($groupedPayloads) . ' product(s)) passed validation.',
                'valid_rows' => count($parsedItems),
                'product_count' => count($groupedPayloads),
                'file_sha256' => $fileSha,
                'byte_size' => (int) $parsed['byte_size'],
            ]);
        }

        // 4. Atomic Transaction Execution with Concurrency Lock & Disconnect Shielding
        $lock = null;
        if ($idempotencyKey !== '') {
            $lock = Cache::lock($this->lockCacheKey('new_products', $userId, $idempotencyKey), self::LOCK_TTL_SECONDS);
            if (!$lock->get()) {
                return response()->json([
                    'status' => 'error',
                    'error_code' => 'IMPORT_IN_PROGRESS',
                    'message' => 'This CSV import is already being processed by the server. Please wait a few seconds and tap Retry to confirm completion.',
                ], 409);
            }

            // Re-check receipt inside lock in case the prior request finished milliseconds ago
            $receiptKey = $this->receiptCacheKey('new_products', $userId, $idempotencyKey);
            $existingReceipt = Cache::get($receiptKey);
            if (is_array($existingReceipt) && ($existingReceipt['file_sha256'] ?? '') === $fileSha) {
                $lock->release();
                return response()->json([
                    'status' => 'success',
                    'idempotent_replay' => true,
                    'message' => $existingReceipt['message'],
                    'imported_count' => (int) ($existingReceipt['imported_count'] ?? 0),
                    'row_count' => (int) ($existingReceipt['row_count'] ?? 0),
                    'file_sha256' => $fileSha,
                ]);
            }
        }

        $importedCount = 0;
        if ($warehouseId === null) {
            $defaultOutlet = Outlet::where('is_active', true)->orderBy('id')->first()
                ?? Outlet::firstOrCreate(['name' => 'Main Warehouse'], ['is_active' => true]);
            $warehouseId = (int) $defaultOutlet->id;
            $warehouseName = (string) $defaultOutlet->name;
        } else {
            $warehouseObj = Outlet::find($warehouseId);
            $warehouseName = (string) ($warehouseObj?->name ?? 'Main Warehouse');
        }

        // Shield atomic DB commit from transient client socket disconnects once upload is 100% verified
        @set_time_limit(300);
        @ignore_user_abort(true);

        try {
            DB::transaction(function () use (
                $groupedPayloads,
                $createService,
                $warehouseId,
                $warehouseName,
                &$importedCount
            ) {
                $categoriesCache = ProductCategory::pluck('id', 'name')->mapWithKeys(
                    static fn ($id, $name) => [strtolower(trim((string) $name)) => (int) $id]
                )->toArray();

                $unitsCache = ProductUnit::pluck('id', 'name')->mapWithKeys(
                    static fn ($id, $name) => [strtolower(trim((string) $name)) => (int) $id]
                )->toArray();

                $brandsCache = Brand::pluck('id', 'name')->mapWithKeys(
                    static fn ($id, $name) => [strtolower(trim((string) $name)) => (int) $id]
                )->toArray();

                foreach ($groupedPayloads as $group) {
                    $firstRow = $group['rows'][0];
                    $item = $firstRow;
                    $item['warehouse_id'] = $warehouseId;
                    $item['warehouse_name'] = $warehouseName;

                    // Resolve/create category inside same transaction (rolls back on any failure)
                    $catLower = strtolower($item['category_name']);
                    if (!isset($categoriesCache[$catLower])) {
                        $newCat = ProductCategory::create(['name' => $item['category_name'], 'is_active' => true]);
                        $categoriesCache[$catLower] = (int) $newCat->id;
                    }
                    $item['category_id'] = $categoriesCache[$catLower];

                    // Resolve/create base unit inside same transaction
                    $unitLower = strtolower($item['unit_name']);
                    if (!isset($unitsCache[$unitLower])) {
                        $newUnit = ProductUnit::create(['name' => $item['unit_name'], 'is_active' => true]);
                        $unitsCache[$unitLower] = (int) $newUnit->id;
                    }
                    $item['base_unit_id'] = $unitsCache[$unitLower];

                    // Resolve/create brand inside same transaction
                    $brandLower = strtolower($item['brand_name']);
                    if (!isset($brandsCache[$brandLower])) {
                        $newBrand = Brand::create(['name' => $item['brand_name'], 'is_active' => true]);
                        $brandsCache[$brandLower] = (int) $newBrand->id;
                    }
                    $item['brand_id'] = $brandsCache[$brandLower];

                    if ($group['is_variation']) {
                        $item['has_variants'] = true;
                        $item['stock_quantity'] = 0;
                        $variants = [];
                        $openingStocks = [];

                        foreach ($group['rows'] as $vIdx => $vRow) {
                            $attrName = trim((string) ($vRow['var_name'] ?? ''));
                            $attrVal = trim((string) ($vRow['var_type'] ?? ''));
                            if ($attrName !== '' && $attrVal !== '') {
                                $vDisplayName = "{$attrName} - {$attrVal}";
                            } elseif ($attrVal !== '') {
                                $vDisplayName = $attrVal;
                            } else {
                                $vDisplayName = $attrName !== '' ? $attrName : 'Variant ' . ($vIdx + 1);
                            }

                            $vSku = trim((string) ($vRow['var_code'] ?? ''));
                            $vRetailTiers = !empty($vRow['retail_prices']) && is_array($vRow['retail_prices'])
                                ? array_values(array_map('floatval', $vRow['retail_prices']))
                                : ((float) $vRow['selling_price'] > 0 ? [(float) $vRow['selling_price']] : []);
                            $vWholesaleTiers = !empty($vRow['wholesale_prices']) && is_array($vRow['wholesale_prices'])
                                ? array_values(array_map('floatval', $vRow['wholesale_prices']))
                                : ((float) $vRow['wholesale_price'] > 0 ? [(float) $vRow['wholesale_price']] : []);

                            $variants[] = [
                                'name' => $vDisplayName,
                                'sku' => $vSku,
                                'barcode' => $vSku,
                                'cost_price' => (float) $vRow['cost_price'],
                                'selling_price' => (float) $vRow['selling_price'],
                                'retail_prices' => $vRetailTiers,
                                'wholesale_price' => (float) $vRow['wholesale_price'],
                                'wholesale_prices' => $vWholesaleTiers,
                                'is_active' => (bool) $vRow['is_active'],
                                'sort_order' => $vIdx,
                                'attribute_values' => [
                                    [
                                        'attribute_name' => $attrName !== '' ? $attrName : 'Variation',
                                        'attribute_value' => $attrVal !== '' ? $attrVal : $vDisplayName,
                                    ],
                                ],
                            ];

                            if ((float) $vRow['stock_quantity'] > 0) {
                                $openingStocks[] = [
                                    'warehouse_id' => $warehouseId,
                                    'warehouse_name' => $warehouseName,
                                    'variant_sku' => $vSku,
                                    'quantity' => (float) $vRow['stock_quantity'],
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

            $successMessage = "Successfully imported {$importedCount} new product(s) via UTF-8 CSV.";
            if ($idempotencyKey !== '') {
                Cache::put(
                    $this->receiptCacheKey('new_products', $userId, $idempotencyKey),
                    [
                        'file_sha256' => $fileSha,
                        'imported_count' => $importedCount,
                        'row_count' => count($parsedItems),
                        'message' => $successMessage,
                        'committed_at' => now()->toIso8601String(),
                    ],
                    self::IDEMPOTENCY_TTL_SECONDS
                );
            }

            return response()->json([
                'status' => 'success',
                'message' => $successMessage,
                'imported_count' => $importedCount,
                'row_count' => count($parsedItems),
                'file_sha256' => $fileSha,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'error_code' => 'TRANSACTION_ROLLED_BACK',
                'message' => 'Transaction rolled back — zero records were saved: ' . $e->getMessage(),
            ], 500);
        } finally {
            if ($lock !== null) {
                try {
                    $lock->release();
                } catch (\Throwable $ignored) {
                }
            }
        }
    }

    /**
     * Bulk update Product Prices & Costs strictly from Excel CSV UTF-8 (Comma delimited)
     * with All-or-Nothing atomicity, upload integrity verification, dry-run, and idempotency.
     */
    public function importPriceChanges(Request $request)
    {
        $request->validate([
            'file' => 'required|file|max:20480',
        ]);

        $file = $request->file('file');
        $parsed = StrictUtf8CsvParser::parseUploadedFile($file, [
            'expected_size' => $request->input('file_size'),
            'expected_sha256' => $request->input('file_sha256'),
            'expected_row_count' => $request->input('expected_row_count'),
        ]);

        if (!$parsed['ok']) {
            return response()->json([
                'status' => 'error',
                'error_code' => $parsed['error_code'] ?? 'INVALID_CSV',
                'message' => $parsed['message'] ?? StrictUtf8CsvParser::FORMAT_ERROR_MESSAGE,
                'error_count' => isset($parsed['errors']) ? count($parsed['errors']) : 0,
                'errors' => $parsed['errors'] ?? [],
            ], 422);
        }

        $isDryRun = $request->boolean('dry_run', false);
        $authUser = \App\Models\User::resolveFromRequest($request);
        $userId = (int) ($authUser?->id ?? 0);
        $canViewCost = $authUser ? $authUser->hasPermission('products.view_cost') : false;
        $idempotencyKey = trim((string) ($request->input('idempotency_key') ?? $request->header('X-Idempotency-Key') ?? ''));
        $fileSha = (string) $parsed['sha256'];

        if (!$isDryRun && $idempotencyKey !== '') {
            $receiptKey = $this->receiptCacheKey('price_change', $userId, $idempotencyKey);
            $existingReceipt = Cache::get($receiptKey);
            if (is_array($existingReceipt) && ($existingReceipt['file_sha256'] ?? '') === $fileSha) {
                return response()->json([
                    'status' => 'success',
                    'idempotent_replay' => true,
                    'message' => $existingReceipt['message'],
                    'updated_count' => (int) ($existingReceipt['updated_count'] ?? 0),
                    'file_sha256' => $fileSha,
                ]);
            }
        }

        $headerMap = $this->mapPriceChangeHeaders($parsed['headers']);
        if (!isset($headerMap['code'])) {
            return response()->json([
                'status' => 'error',
                'error_code' => 'MISSING_HEADERS',
                'message' => 'Missing "Product Code" header in price change UTF-8 CSV file.',
                'error_count' => 1,
                'errors' => [[
                    'row' => 1,
                    'code' => '',
                    'field' => 'Product Code',
                    'message' => 'Row 1 (Header): Required column "Product Code" is missing.',
                ]],
            ], 422);
        }

        $errors = [];
        $updates = [];
        $allCodes = [];
        $seenCodesInFile = [];

        foreach ($parsed['rows'] as $entry) {
            $rowNumber = (int) $entry['row_number'];
            $row = $entry['values'];

            $code = $this->cleanCodeCell($row[$headerMap['code']] ?? '');
            if ($code === '') {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => '(Blank)',
                    'field' => 'Product Code',
                    'message' => "Row {$rowNumber}: Product Code is required.",
                ];
                continue;
            }

            $codeLower = strtolower($code);
            if (isset($seenCodesInFile[$codeLower])) {
                $firstRow = $seenCodesInFile[$codeLower];
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code,
                    'field' => 'Product Code',
                    'message' => "Row {$rowNumber}: Duplicate Product Code \"{$code}\" found in CSV (already declared at Row {$firstRow}).",
                ];
                continue;
            }
            $seenCodesInFile[$codeLower] = $rowNumber;

            $rawNewCost = isset($headerMap['new_cost']) ? trim((string) ($row[$headerMap['new_cost']] ?? '')) : '';
            $rawNewRetail = isset($headerMap['new_retail']) ? trim((string) ($row[$headerMap['new_retail']] ?? '')) : '';
            $rawNewWholesale = isset($headerMap['new_wholesale']) ? trim((string) ($row[$headerMap['new_wholesale']] ?? '')) : '';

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
                    $parsedNum = $this->parseStrictNonNegativeNumber($rawNewCost);
                    if ($parsedNum === null) {
                        $errors[] = [
                            'row' => $rowNumber,
                            'code' => $code,
                            'field' => 'New Cost Price',
                            'message' => "Row {$rowNumber}: New Cost Price must be a valid non-negative number.",
                        ];
                    } else {
                        $newCostVal = $parsedNum;
                    }
                }
            }

            $newRetailVal = null;
            if ($hasRetailUpdate) {
                $parsedNum = $this->parseStrictNonNegativeNumber($rawNewRetail);
                if ($parsedNum === null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'code' => $code,
                        'field' => 'New Retail Price',
                        'message' => "Row {$rowNumber}: New Retail Price must be a valid non-negative number.",
                    ];
                } else {
                    $newRetailVal = $parsedNum;
                }
            }

            $newWholesaleVal = null;
            if ($hasWholesaleUpdate) {
                $parsedNum = $this->parseStrictNonNegativeNumber($rawNewWholesale);
                if ($parsedNum === null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'code' => $code,
                        'field' => 'New Wholesale Price',
                        'message' => "Row {$rowNumber}: New Wholesale Price must be a valid non-negative number.",
                    ];
                } else {
                    $newWholesaleVal = $parsedNum;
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

        // Verify ALL codes exist in DB (chunked by 500 for 15k+ scale)
        if (!empty($allCodes)) {
            $existingProducts = [];
            $existingVariants = [];

            foreach (array_chunk(array_values(array_unique($allCodes)), 500) as $chunk) {
                $pRows = Product::where(function ($q) use ($chunk) {
                    $q->whereIn('code', $chunk)
                        ->orWhereIn('sku', $chunk)
                        ->orWhereIn('barcode', $chunk);
                })->select(['id', 'code', 'sku', 'barcode'])->get();
                foreach ($pRows as $p) {
                    foreach ([$p->code, $p->sku, $p->barcode] as $k) {
                        $norm = strtolower(trim((string) $k));
                        if ($norm !== '') {
                            $existingProducts[$norm] = true;
                        }
                    }
                }

                $vRows = ProductVariant::where(function ($q) use ($chunk) {
                    $q->whereIn('sku', $chunk)->orWhereIn('barcode', $chunk);
                })->select(['id', 'sku', 'barcode'])->get();
                foreach ($vRows as $v) {
                    foreach ([$v->sku, $v->barcode] as $k) {
                        $norm = strtolower(trim((string) $k));
                        if ($norm !== '') {
                            $existingVariants[$norm] = true;
                        }
                    }
                }
            }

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

        if (!empty($errors)) {
            usort($errors, static fn ($a, $b) => ((int) ($a['row'] ?? 0)) <=> ((int) ($b['row'] ?? 0)));
            return response()->json([
                'status' => 'error',
                'error_code' => 'VALIDATION_FAILED',
                'message' => 'Price change blocked: ' . count($errors) . ' error(s) found. Zero prices were updated.',
                'error_count' => count($errors),
                'total_rows' => count($updates),
                'errors' => $errors,
            ], 422);
        }

        if ($isDryRun) {
            return response()->json([
                'status' => 'success',
                'dry_run' => true,
                'message' => 'All ' . count($updates) . ' price change row(s) passed validation.',
                'valid_rows' => count($updates),
                'product_count' => count($updates),
                'file_sha256' => $fileSha,
                'byte_size' => (int) $parsed['byte_size'],
            ]);
        }

        $lock = null;
        if ($idempotencyKey !== '') {
            $lock = Cache::lock($this->lockCacheKey('price_change', $userId, $idempotencyKey), self::LOCK_TTL_SECONDS);
            if (!$lock->get()) {
                return response()->json([
                    'status' => 'error',
                    'error_code' => 'IMPORT_IN_PROGRESS',
                    'message' => 'This price update CSV is already being processed. Please wait a few seconds and tap Retry.',
                ], 409);
            }
            $receiptKey = $this->receiptCacheKey('price_change', $userId, $idempotencyKey);
            $existingReceipt = Cache::get($receiptKey);
            if (is_array($existingReceipt) && ($existingReceipt['file_sha256'] ?? '') === $fileSha) {
                $lock->release();
                return response()->json([
                    'status' => 'success',
                    'idempotent_replay' => true,
                    'message' => $existingReceipt['message'],
                    'updated_count' => (int) ($existingReceipt['updated_count'] ?? 0),
                    'file_sha256' => $fileSha,
                ]);
            }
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

        @set_time_limit(300);
        @ignore_user_abort(true);

        try {
            DB::transaction(function () use ($updates, &$updatedCount, $canViewCost, $replacePrimaryTier) {
                foreach ($updates as $u) {
                    $code = $u['code'];

                    $variant = ProductVariant::where('sku', $code)->orWhere('barcode', $code)->first();
                    if ($variant) {
                        if ($canViewCost && $u['new_cost'] !== null) {
                            $variant->cost_price = $u['new_cost'];
                        }
                        if ($u['new_retail'] !== null) {
                            $variant->selling_price = $u['new_retail'];
                            $variant->retail_prices = $replacePrimaryTier($variant->retail_prices, (float) $u['new_retail']);
                        }
                        if ($u['new_wholesale'] !== null) {
                            $variant->wholesale_price = $u['new_wholesale'];
                            $variant->wholesale_prices = $replacePrimaryTier($variant->wholesale_prices, (float) $u['new_wholesale']);
                        }
                        $variant->save();

                        $parent = Product::find($variant->product_id);
                        if ($parent && (!$parent->has_variants || $parent->code === $code || $parent->sku === $code)) {
                            if ($canViewCost && $u['new_cost'] !== null) {
                                $parent->cost_price = $u['new_cost'];
                                $parent->purchase_price = $u['new_cost'];
                            }
                            if ($u['new_retail'] !== null) {
                                $parent->retail_price = $u['new_retail'];
                                $parent->selling_price = $u['new_retail'];
                                $parent->retail_prices = $replacePrimaryTier($parent->retail_prices, (float) $u['new_retail']);
                            }
                            if ($u['new_wholesale'] !== null) {
                                $parent->wholesale_price = $u['new_wholesale'];
                                $parent->wholesale_prices = $replacePrimaryTier($parent->wholesale_prices, (float) $u['new_wholesale']);
                            }
                            $parent->save();
                        }
                        $updatedCount++;
                    } else {
                        $product = Product::where('code', $code)
                            ->orWhere('sku', $code)
                            ->orWhere('barcode', $code)
                            ->first();
                        if ($product) {
                            if ($canViewCost && $u['new_cost'] !== null) {
                                $product->cost_price = $u['new_cost'];
                                $product->purchase_price = $u['new_cost'];
                            }
                            if ($u['new_retail'] !== null) {
                                $product->retail_price = $u['new_retail'];
                                $product->selling_price = $u['new_retail'];
                                $product->retail_prices = $replacePrimaryTier($product->retail_prices, (float) $u['new_retail']);
                            }
                            if ($u['new_wholesale'] !== null) {
                                $product->wholesale_price = $u['new_wholesale'];
                                $product->wholesale_prices = $replacePrimaryTier($product->wholesale_prices, (float) $u['new_wholesale']);
                            }
                            $product->save();

                            if ($product->has_variants) {
                                ProductVariant::where('product_id', $product->id)->each(function ($v) use ($u, $canViewCost, $replacePrimaryTier) {
                                    if ($canViewCost && $u['new_cost'] !== null) {
                                        $v->cost_price = $u['new_cost'];
                                    }
                                    if ($u['new_retail'] !== null) {
                                        $v->selling_price = $u['new_retail'];
                                        $v->retail_prices = $replacePrimaryTier($v->retail_prices, (float) $u['new_retail']);
                                    }
                                    if ($u['new_wholesale'] !== null) {
                                        $v->wholesale_price = $u['new_wholesale'];
                                        $v->wholesale_prices = $replacePrimaryTier($v->wholesale_prices, (float) $u['new_wholesale']);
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

            $successMessage = "Successfully updated prices and costs for {$updatedCount} product(s).";
            if ($idempotencyKey !== '') {
                Cache::put(
                    $this->receiptCacheKey('price_change', $userId, $idempotencyKey),
                    [
                        'file_sha256' => $fileSha,
                        'updated_count' => $updatedCount,
                        'message' => $successMessage,
                        'committed_at' => now()->toIso8601String(),
                    ],
                    self::IDEMPOTENCY_TTL_SECONDS
                );
            }

            return response()->json([
                'status' => 'success',
                'message' => $successMessage,
                'updated_count' => $updatedCount,
                'file_sha256' => $fileSha,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'error_code' => 'TRANSACTION_ROLLED_BACK',
                'message' => 'Transaction rolled back — zero prices were updated: ' . $e->getMessage(),
            ], 500);
        } finally {
            if ($lock !== null) {
                try {
                    $lock->release();
                } catch (\Throwable $ignored) {
                }
            }
        }
    }

    /**
     * Export products strictly as Excel CSV UTF-8 (Comma delimited) using
     * the unified high-performance chunkById streaming engine in ProductController.
     */
    public function exportProducts(Request $request)
    {
        return app(ProductController::class)->export($request);
    }

    /**
     * Download templates strictly as Excel CSV UTF-8 (Comma delimited) (.csv) with UTF-8 BOM.
     * Supports both `type=import` (sample template) and `type=price_change` (full streamed catalog).
     */
    public function downloadTemplate(Request $request)
    {
        $requestedFormat = strtolower(trim((string) $request->input('format', 'csv')));
        if ($requestedFormat !== '' && $requestedFormat !== 'csv') {
            return response()->json([
                'status' => 'error',
                'message' => StrictUtf8CsvParser::FORMAT_ERROR_MESSAGE,
            ], 422);
        }

        $type = strtolower(trim((string) $request->input('type', 'import')));
        if ($type !== 'price_change') {
            return app(ProductController::class)->downloadTemplate($request);
        }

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

        $fileName = 'product_price_change_template_utf8.csv';
        $prefill = $request->boolean('prefill', true);
        $accounting = app(\App\Services\PurchaseAccountingService::class);
        $canViewCost = $accounting->canViewCost($request);

        $productQuery = DB::table('products')
            ->whereNull('products.deleted_at')
            ->select([
                'products.id',
                'products.code',
                'products.sku',
                'products.name',
                'products.cost_price',
                'products.purchase_price',
                'products.retail_price',
                'products.selling_price',
                'products.wholesale_price',
                'products.has_variants',
            ]);
        app(ProductController::class)->applyProductListFilters($productQuery, $request, null);

        $formatNum = static function ($num): string {
            $val = round((float) $num, 4);
            if ($val == (int) $val) {
                return (string) (int) $val;
            }
            return rtrim(rtrim(number_format($val, 4, '.', ''), '0'), '.');
        };

        @set_time_limit(300);

        return new StreamedResponse(function () use ($headers, $prefill, $canViewCost, $productQuery, $formatNum) {
            $handle = fopen('php://output', 'w');
            // UTF-8 BOM (\xEF\xBB\xBF) for Excel CSV UTF-8 (Comma delimited)
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $headers, ',', '"', '');

            if ($prefill) {
                // Stream ALL matching products & variants via chunkById(500) (zero 2,000-row truncation!)
                $productQuery->orderBy('products.id', 'asc')->chunkById(500, function ($products) use ($handle, $canViewCost, $formatNum) {
                    $variantProdIds = [];
                    foreach ($products as $p) {
                        if ((bool) $p->has_variants) {
                            $variantProdIds[] = (int) $p->id;
                        }
                    }

                    $variantsByProd = [];
                    $attrByVariant = [];
                    if (!empty($variantProdIds)) {
                        $varRows = DB::table('product_variants')
                            ->whereIn('product_id', $variantProdIds)
                            ->whereNull('deleted_at')
                            ->select(['id', 'product_id', 'name', 'sku', 'barcode', 'cost_price', 'selling_price', 'wholesale_price', 'sort_order'])
                            ->orderBy('sort_order', 'asc')
                            ->orderBy('id', 'asc')
                            ->get();
                        $varIds = [];
                        foreach ($varRows as $v) {
                            $variantsByProd[(int) $v->product_id][] = $v;
                            $varIds[] = (int) $v->id;
                        }
                        if (!empty($varIds)) {
                            $attrRows = DB::table('product_variant_values')
                                ->whereIn('product_variant_id', $varIds)
                                ->select(['product_variant_id', 'attribute_name', 'attribute_value'])
                                ->orderBy('id', 'asc')
                                ->get();
                            foreach ($attrRows as $ar) {
                                $attrByVariant[(int) $ar->product_variant_id][] = $ar;
                            }
                        }
                    }

                    foreach ($products as $p) {
                        $pid = (int) $p->id;
                        $pNameSafe = StrictUtf8CsvParser::sanitizeExportCell($p->name);
                        $pCost = (float) ($p->cost_price ?: $p->purchase_price);
                        $pRetail = (float) ($p->retail_price ?: $p->selling_price);
                        $pWholesale = (float) $p->wholesale_price;
                        $pVariants = $variantsByProd[$pid] ?? [];

                        if ((bool) $p->has_variants && !empty($pVariants)) {
                            foreach ($pVariants as $v) {
                                $vid = (int) $v->id;
                                $vCost = (float) ($v->cost_price ?: $pCost);
                                $vRetail = (float) ($v->selling_price ?: $pRetail);
                                $vWholesale = (float) ($v->wholesale_price ?: $pWholesale);

                                $varName = 'Variation';
                                $varType = trim((string) ($v->name ?: 'Standard'));
                                if (!empty($attrByVariant[$vid])) {
                                    $aNames = [];
                                    $aVals = [];
                                    foreach ($attrByVariant[$vid] as $av) {
                                        $an = trim((string) $av->attribute_name);
                                        $aval = trim((string) $av->attribute_value);
                                        if ($an !== '' && !in_array($an, $aNames, true)) {
                                            $aNames[] = $an;
                                        }
                                        if ($aval !== '') {
                                            $aVals[] = $aval;
                                        }
                                    }
                                    if (!empty($aNames)) {
                                        $varName = implode(' / ', $aNames);
                                    }
                                    if (!empty($aVals)) {
                                        $varType = implode(' - ', $aVals);
                                    }
                                }

                                $vCode = $v->sku ?: ($v->barcode ?: $p->code);
                                fputcsv($handle, [
                                    StrictUtf8CsvParser::formatBarcodeForExcel($vCode),
                                    $pNameSafe,
                                    StrictUtf8CsvParser::sanitizeExportCell($varName),
                                    StrictUtf8CsvParser::sanitizeExportCell($varType),
                                    $canViewCost ? $formatNum($vCost) : '',
                                    $canViewCost ? $formatNum($vCost) : '',
                                    $formatNum($vRetail),
                                    $formatNum($vRetail),
                                    $formatNum($vWholesale),
                                    $formatNum($vWholesale),
                                ], ',', '"', '');
                            }
                        } else {
                            fputcsv($handle, [
                                StrictUtf8CsvParser::formatBarcodeForExcel($p->code ?: $p->sku),
                                $pNameSafe,
                                '-',
                                '-',
                                $canViewCost ? $formatNum($pCost) : '',
                                $canViewCost ? $formatNum($pCost) : '',
                                $formatNum($pRetail),
                                $formatNum($pRetail),
                                $formatNum($pWholesale),
                                $formatNum($pWholesale),
                            ], ',', '"', '');
                        }
                    }
                    flush();
                }, 'products.id', 'id');
            } else {
                fputcsv($handle, [
                    '10001',
                    'Classic Cheeseburger Deluxe',
                    '-',
                    '-',
                    $canViewCost ? '4500' : '',
                    $canViewCost ? '4800' : '',
                    '8500',
                    '9000',
                    '7500',
                    '8000',
                ], ',', '"', '');
            }
            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function receiptCacheKey(string $mode, int $userId, string $idempotencyKey): string
    {
        return "product_import_receipt:{$mode}:{$userId}:" . hash('sha256', $idempotencyKey);
    }

    private function lockCacheKey(string $mode, int $userId, string $idempotencyKey): string
    {
        return "product_import_lock:{$mode}:{$userId}:" . hash('sha256', $idempotencyKey);
    }

    private function cleanCodeCell(mixed $val): string
    {
        $val = trim((string) $val);
        if (str_starts_with($val, '="') && str_ends_with($val, '"')) {
            return trim(substr($val, 2, -1));
        }
        if (str_starts_with($val, '=')) {
            return trim(ltrim($val, '='), "\"' ");
        }
        return $val;
    }

    private function parseStrictNonNegativeNumber(string $raw): ?float
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^\d+(\.\d+)?$/', $trimmed) || preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $trimmed)) {
            $num = (float) str_replace(',', '', $trimmed);
            return $num < 0 ? null : $num;
        }
        return null;
    }

    private function parseCsvPrice(string $raw, bool $allowMultiTier): ?array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return [];
        }
        if (preg_match('/^\d+(\.\d+)?$/', $trimmed) || preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $trimmed)) {
            $num = (float) str_replace(',', '', $trimmed);
            return $num < 0 ? null : [$num];
        }
        if ($allowMultiTier && str_contains($trimmed, ',')) {
            $parts = array_map('trim', explode(',', $trimmed));
            $tiers = [];
            foreach ($parts as $part) {
                if ($part === '' || !preg_match('/^\d+(\.\d+)?$/', $part)) {
                    return null;
                }
                $val = (float) $part;
                if ($val < 0) {
                    return null;
                }
                $tiers[] = $val;
            }
            return empty($tiers) ? null : $tiers;
        }
        return null;
    }

    private function groupImportPayloads(array $parsedItems): array
    {
        $groupedPayloads = [];
        $variationGroupsByCode = [];
        foreach ($parsedItems as $item) {
            $isVar = $item['type'] === 'Variation';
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
        return $groupedPayloads;
    }

    private function mapImportHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $index => $raw) {
            $clean = strtolower(trim((string) $raw));
            if (in_array($clean, ['product code', 'product_code', 'code', 'sku', 'barcode', 'item code'], true)) {
                $map['code'] = $index;
            } elseif (in_array($clean, ['product name', 'product_name', 'name', 'item name'], true)) {
                $map['name'] = $index;
            } elseif (in_array($clean, ['product type', 'product_type', 'type'], true)) {
                $map['type'] = $index;
            } elseif (in_array($clean, ['alternative name (မြန်မာ)', 'alternative name', 'alternative_name', 'alt_name', 'burmese name'], true)) {
                $map['alt_name'] = $index;
            } elseif (in_array($clean, ['category', 'category name', 'category_name'], true)) {
                $map['category'] = $index;
            } elseif (in_array($clean, ['brand', 'brand name', 'brand_name'], true)) {
                $map['brand'] = $index;
            } elseif (in_array($clean, ['base unit', 'base_unit', 'unit', 'unit name', 'unit_name'], true)) {
                $map['unit'] = $index;
            } elseif (in_array($clean, ['purchase unit', 'purchase_unit', 'purch unit'], true)) {
                $map['purch_unit'] = $index;
            } elseif (in_array($clean, ['sale unit', 'sale_unit'], true)) {
                $map['sale_unit'] = $index;
            } elseif (in_array($clean, ['purchase unit links', 'purchase_unit_links', 'purch unit links'], true)) {
                $map['purch_links'] = $index;
            } elseif (in_array($clean, ['sale unit links', 'sale_unit_links'], true)) {
                $map['sale_links'] = $index;
            } elseif (in_array($clean, ['product cost', 'product_cost', 'cost price', 'cost_price', 'cost', 'purchase price', 'purchase_price'], true)) {
                $map['cost'] = $index;
            } elseif (in_array($clean, ['retail price', 'retail_price', 'selling price', 'selling_price', 'price', 'product price'], true)) {
                $map['price'] = $index;
            } elseif (in_array($clean, ['wholesale price', 'wholesale_price', 'wholesale'], true)) {
                $map['wholesale'] = $index;
            } elseif (in_array($clean, ['stock alert', 'stock_alert', 'alert quantity', 'alert_quantity', 'low stock alert'], true)) {
                $map['alert'] = $index;
            } elseif (in_array($clean, ['variation name', 'variation_name'], true)) {
                $map['var_name'] = $index;
            } elseif (in_array($clean, ['variation type', 'variation_type'], true)) {
                $map['var_type'] = $index;
            } elseif (in_array($clean, ['variation code', 'variation_code', 'variant code', 'variant sku', 'variant_sku'], true)) {
                $map['var_code'] = $index;
            } elseif (in_array($clean, ['stock qty', 'stock_qty', 'opening stock', 'stock quantity', 'stock_quantity', 'stock'], true)) {
                $map['stock'] = $index;
            } elseif ($clean === 'status') {
                $map['status'] = $index;
            }
        }
        return $map;
    }

    private function mapPriceChangeHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $index => $raw) {
            $clean = strtolower(trim((string) $raw));
            if (in_array($clean, ['product code', 'product_code', 'code', 'sku', 'barcode', 'item code', 'variation code', 'variant code'], true)) {
                $map['code'] = $index;
            } elseif (in_array($clean, ['product name', 'product_name', 'name', 'item name'], true)) {
                $map['name'] = $index;
            } elseif (in_array($clean, ['variation name', 'variation_name', 'variant name', 'attribute name'], true)) {
                $map['variation_name'] = $index;
            } elseif (in_array($clean, ['variation type', 'variation_type', 'variant type', 'attribute value', 'variation'], true)) {
                $map['variation_type'] = $index;
            } elseif (in_array($clean, ['current cost', 'current cost price', 'old cost'], true)) {
                $map['current_cost'] = $index;
            } elseif (in_array($clean, ['new cost price', 'new cost', 'cost price', 'cost', 'product cost', 'product_cost'], true)) {
                $map['new_cost'] = $index;
            } elseif (in_array($clean, ['current retail price', 'current price', 'old price', 'current retail'], true)) {
                $map['current_retail'] = $index;
            } elseif (in_array($clean, ['new retail price', 'new price', 'retail price', 'selling price', 'price'], true)) {
                $map['new_retail'] = $index;
            } elseif (in_array($clean, ['current wholesale price', 'current wholesale', 'old wholesale'], true)) {
                $map['current_wholesale'] = $index;
            } elseif (in_array($clean, ['new wholesale price', 'new wholesale', 'wholesale price', 'wholesale'], true)) {
                $map['new_wholesale'] = $index;
            }
        }
        return $map;
    }

    private function parseAndValidateUnitLinks(
        string $raw,
        string $unitType,
        array &$links,
        array &$errors,
        int $rowNumber,
        string $code
    ): void {
        if ($raw === '') {
            return;
        }
        $fieldLabel = $unitType === 'purchase' ? 'Purchase Unit Links' : 'Sale Unit Links';
        $parts = explode(',', $raw);
        foreach ($parts as $part) {
            $trimmed = trim($part);
            if ($trimmed === '') {
                continue;
            }
            $uName = '';
            $rateStr = '';
            if (str_contains($trimmed, ':')) {
                $sub = explode(':', $trimmed, 2);
                $uName = trim($sub[0]);
                $rateStr = trim($sub[1]);
            } elseif (str_contains($trimmed, '=')) {
                $sub = explode('=', $trimmed, 2);
                $uName = trim($sub[0]);
                $rateStr = trim($sub[1]);
            } elseif (preg_match('/^(.+?)\(([^)]+)\)$/', $trimmed, $m)) {
                $uName = trim($m[1]);
                $rateStr = trim($m[2]);
            } else {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code ?: '(Blank)',
                    'field' => $fieldLabel,
                    'message' => "Row {$rowNumber}: Invalid {$fieldLabel} entry \"{$trimmed}\". Expected format like \"Box:12\".",
                ];
                continue;
            }

            if ($uName === '' || !preg_match('/^\d+(\.\d+)?$/', $rateStr) || (float) $rateStr <= 0) {
                $errors[] = [
                    'row' => $rowNumber,
                    'code' => $code ?: '(Blank)',
                    'field' => $fieldLabel,
                    'message' => "Row {$rowNumber}: Invalid conversion rate in {$fieldLabel} \"{$trimmed}\". Rate must be a positive number.",
                ];
                continue;
            }

            $links[] = [
                'unit_name' => $uName,
                'unit_type' => $unitType,
                'conversion_rate' => (float) $rateStr,
            ];
        }
    }
}
