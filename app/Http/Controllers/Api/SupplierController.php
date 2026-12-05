<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesMasterList;
use App\Http\Controllers\Controller;
use App\Models\CashRegister;
use App\Models\Outlet;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\SupplierOpeningPayment;
use App\Models\User;
use App\Services\PurchaseAccountingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class SupplierController extends Controller
{
    use PaginatesMasterList;

    private const BASE_CURSOR_SORTS = [
        'id',
        'name',
        'contact_person',
        'phone',
        'email',
        'category',
        'payment_terms',
        'status',
        'created_at',
    ];

    protected function accounting(): PurchaseAccountingService
    {
        return app(PurchaseAccountingService::class);
    }

    /**
     * Display a listing of suppliers with keyset cursor pagination (default 50/scroll).
     */
    public function index(Request $request)
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';

        if ($request->boolean('compact')) {
            $compactQuery = Supplier::query()
                ->select(['id', 'name', 'contact_person', 'phone', 'email', 'category', 'city', 'status']);

            $rawSearch = trim((string) $request->input('search', ''));
            $rawSearch = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $rawSearch) ?? $rawSearch;
            $rawSearch = trim(str_replace("\u{00A0}", ' ', $rawSearch));

            $escapeLike = static fn (string $v): string => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $v);

            if ($rawSearch !== '') {
                $tokens = array_slice(
                    array_values(array_filter(preg_split('/\s+/u', mb_strtolower($rawSearch, 'UTF-8')) ?: [])),
                    0,
                    6
                );
                $fullDigits = preg_replace('/[^0-9]/', '', $rawSearch) ?? '';
                $isPhoneQuery = strlen($fullDigits) >= 3 && preg_match('/^[\d\s\-+()]+$/', $rawSearch);

                if ($isPhoneQuery) {
                    $digitLike = '%' . $escapeLike($fullDigits) . '%';
                    $compactQuery->where(function ($q) use ($digitLike) {
                        $q->whereRaw(
                            "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') LIKE ? ESCAPE '!'",
                            [$digitLike]
                        )->orWhereRaw("LOWER(COALESCE(name, '')) LIKE ? ESCAPE '!'", [$digitLike]);
                    });
                } else {
                    foreach ($tokens as $tok) {
                        $like = '%' . $escapeLike($tok) . '%';
                        $foldedTok = preg_replace('/[\-\s_+()]+/u', '', $tok) ?? '';
                        $digitsOnly = preg_replace('/[^0-9]/', '', $tok) ?? '';
                        $compactQuery->where(function ($q) use ($like, $foldedTok, $digitsOnly, $tok, $escapeLike) {
                            $q->whereRaw("LOWER(COALESCE(name, '')) LIKE ? ESCAPE '!'", [$like])
                              ->orWhereRaw("LOWER(COALESCE(phone, '')) LIKE ? ESCAPE '!'", [$like])
                              ->orWhereRaw("LOWER(COALESCE(contact_person, '')) LIKE ? ESCAPE '!'", [$like])
                              ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE ? ESCAPE '!'", [$like])
                              ->orWhereRaw("LOWER(COALESCE(category, '')) LIKE ? ESCAPE '!'", [$like])
                              ->orWhereRaw("LOWER(COALESCE(city, '')) LIKE ? ESCAPE '!'", [$like]);
                            if (strlen($digitsOnly) >= 3 && $digitsOnly !== $tok) {
                                $digitLike = '%' . $escapeLike($digitsOnly) . '%';
                                $q->orWhereRaw(
                                    "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') LIKE ? ESCAPE '!'",
                                    [$digitLike]
                                );
                            }
                            if (mb_strlen($foldedTok, 'UTF-8') >= 2) {
                                $foldedLike = '%' . $escapeLike($foldedTok) . '%';
                                $q->orWhereRaw(
                                    "REPLACE(REPLACE(LOWER(COALESCE(name, '')), '-', ''), ' ', '') LIKE ? ESCAPE '!'",
                                    [$foldedLike]
                                );
                            }
                        });
                    }
                }
            }
            if ($request->filled('status') && $request->input('status') !== 'All') {
                $statusVal = (string) $request->input('status');
                if (strcasecmp($statusVal, 'Active') === 0) {
                    $compactQuery->where(static fn ($q) => $q->where('status', 'Active')->orWhereNull('status'));
                } else {
                    $compactQuery->where('status', $statusVal);
                }
            }

            $isPaginatedCompact = $request->has('page') || $request->has('per_page');
            $page = max(1, (int) $request->input('page', 1));
            $perPage = $isPaginatedCompact
                ? min(5000, max(1, (int) $request->input('per_page', 50)))
                : 1000;
            $offset = ($page - 1) * $perPage;

            if ($rawSearch !== '') {
                $prefixLike = $escapeLike(mb_strtolower($rawSearch, 'UTF-8')) . '%';
                $compactQuery->orderByRaw(
                    "CASE WHEN LOWER(COALESCE(name, '')) LIKE ? ESCAPE '!' THEN 0 " .
                    "WHEN LOWER(COALESCE(phone, '')) LIKE ? ESCAPE '!' OR LOWER(COALESCE(contact_person, '')) LIKE ? ESCAPE '!' THEN 1 " .
                    "ELSE 2 END ASC",
                    [$prefixLike, $prefixLike, $prefixLike]
                );
            }

            if ($isPaginatedCompact) {
                $fetched = $compactQuery->orderBy('name', 'asc')->orderBy('id', 'asc')
                    ->offset($offset)
                    ->limit($perPage + 1)
                    ->get();
                $hasMore = $fetched->count() > $perPage;
                $rows = $hasMore ? $fetched->slice(0, $perPage)->values() : $fetched->values();
            } else {
                $rows = $compactQuery->orderBy('id', 'desc')->limit($perPage)->get();
                $hasMore = false;
            }
            $count = $rows->count();

            return response()->json([
                'status' => 'success',
                'data' => $rows,
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $isPaginatedCompact ? $perPage : max(1, $count),
                    'total' => $offset + $count + ($hasMore ? 1 : 0),
                    'last_page' => $hasMore ? ($page + 1) : $page,
                    'has_more' => $hasMore,
                ],
            ])->header('Cache-Control', $noStoreHeader);
        }

        $accounting = $this->accounting();
        $canViewCost = $accounting->canViewCost($request);

        $sortBy = (string) $request->input('sort_by', 'id');
        if ($sortBy === 'terms') {
            $sortBy = 'payment_terms';
        } elseif ($sortBy === 'due') {
            $sortBy = 'balance_due';
        }

        $allowedCursorSorts = self::BASE_CURSOR_SORTS;
        if ($canViewCost) {
            $allowedCursorSorts[] = 'balance_due';
        }
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        if (!in_array($sortBy, $allowedCursorSorts, true)) {
            $sortBy = 'id';
            $sortOrder = 'desc';
        }

        $applyFilters = static function ($query) use ($request, $canViewCost): void {
            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $query->where(function ($q) use ($search) {
                    $q->where('s.name', 'like', "%{$search}%")
                        ->orWhere('s.contact_person', 'like', "%{$search}%")
                        ->orWhere('s.phone', 'like', "%{$search}%")
                        ->orWhere('s.email', 'like', "%{$search}%")
                        ->orWhere('s.category', 'like', "%{$search}%")
                        ->orWhere('s.city', 'like', "%{$search}%")
                        ->orWhere('s.country', 'like', "%{$search}%");
                });
            }

            if ($request->filled('category') && $request->input('category') !== 'All') {
                $query->where('s.category', $request->input('category'));
            }

            if ($request->filled('status') && $request->input('status') !== 'All') {
                $query->where('s.status', $request->input('status'));
            }

            if ($canViewCost && $request->filled('due') && strtolower((string) $request->input('due')) !== 'all') {
                $dueNorm = strtolower(trim((string) $request->input('due')));
                if (in_array($dueNorm, ['has due', 'has_due', 'with_due'], true)) {
                    $query->where('s.balance_due', '>', 0);
                } elseif (in_array($dueNorm, ['zero due', 'zero_due', 'no due', 'no_due'], true)) {
                    $query->where('s.balance_due', '=', 0);
                }
            }
        };

        $baseQueryFactory = static function (bool $withSelect) {
            $q = DB::table('suppliers as s');
            return $withSelect
                ? $q->select([
                    's.id',
                    's.name',
                    's.contact_person',
                    's.phone',
                    's.email',
                    's.category',
                    's.country',
                    's.city',
                    's.address',
                    's.balance_due',
                    's.opening_balance',
                    's.payment_terms',
                    's.status',
                    's.notes',
                    's.created_at',
                    's.updated_at',
                ])
                : $q;
        };

        $result = $this->executeMasterListPagination(
            $request,
            $baseQueryFactory,
            $applyFilters,
            's',
            $sortBy,
            $sortOrder,
            $allowedCursorSorts,
            50,
            200,
            ['id'],
            $canViewCost ? ['balance_due'] : []
        );

        $pageRows = $result['rows'];
        $purchaseCounts = [];
        if ($pageRows->isNotEmpty()) {
            $pageIds = $pageRows->pluck('id')->all();
            $pQuery = DB::table('purchases')
                ->selectRaw('supplier_id, COUNT(*) as cnt')
                ->whereIn('supplier_id', $pageIds);
            $accounting->excludeOpeningStockPurchases($pQuery);
            $purchaseCounts = $pQuery->groupBy('supplier_id')->pluck('cnt', 'supplier_id')->all();
        }

        $rows = $pageRows->map(static function ($row) use ($canViewCost, $purchaseCounts) {
            $item = [
                'id' => (int) $row->id,
                'name' => $row->name,
                'contact_person' => $row->contact_person,
                'phone' => $row->phone,
                'email' => $row->email,
                'category' => $row->category,
                'country' => $row->country,
                'city' => $row->city,
                'address' => $row->address,
                'opening_balance' => $canViewCost ? (float) ($row->opening_balance ?? 0) : null,
                'payment_terms' => $row->payment_terms,
                'status' => $row->status,
                'notes' => $row->notes,
                'purchases_count' => (int) ($purchaseCounts[$row->id] ?? 0),
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ];
            if ($canViewCost) {
                $item['balance_due'] = (float) ($row->balance_due ?? 0);
            } else {
                $item['balance_due'] = null;
                $item['cost_masked'] = true;
            }
            return $item;
        })->all();

        $summaryData = Supplier::selectRaw("
            COUNT(*) as total_suppliers,
            SUM(CASE WHEN status = 'Active' THEN 1 ELSE 0 END) as active_suppliers,
            COALESCE(SUM(balance_due), 0) as total_balance_due,
            COUNT(DISTINCT category) as total_categories
        ")->first();

        return response()->json([
            'status' => 'success',
            'cost_masked' => !$canViewCost,
            'summary' => [
                'total_suppliers' => (int) ($summaryData->total_suppliers ?? 0),
                'active_suppliers' => (int) ($summaryData->active_suppliers ?? 0),
                'total_balance_due' => $canViewCost ? (float) ($summaryData->total_balance_due ?? 0) : 0.0,
                'total_categories' => (int) ($summaryData->total_categories ?? 0),
                'cost_masked' => !$canViewCost,
            ],
            'data' => $rows,
            'total' => $result['total'],
            'pagination' => $result['pagination'],
        ])->header('Cache-Control', $noStoreHeader);
    }

    /**
     * Store a newly created supplier.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'contact_person' => 'nullable|string|max:255',
            'phone' => 'required|string|max:50',
            'email' => 'nullable|email|max:255',
            'category' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'address' => 'nullable|string',
            'balance_due' => 'nullable|numeric',
            'payment_terms' => 'nullable|string|max:100',
            'status' => 'nullable|string|in:Active,Inactive',
            'notes' => 'nullable|string',
        ]);

        $canViewCost = $this->accounting()->canViewCost($request);
        $initialBalanceDue = $canViewCost ? ($validated['balance_due'] ?? 0.00) : 0.00;

        $supplier = Supplier::create([
            'name' => $validated['name'],
            'contact_person' => $validated['contact_person'] ?? null,
            'phone' => $validated['phone'],
            'email' => $validated['email'] ?? null,
            'category' => $validated['category'] ?? 'Retail Electronics',
            'country' => $validated['country'] ?? null,
            'city' => $validated['city'] ?? null,
            'address' => $validated['address'] ?? null,
            'balance_due' => $initialBalanceDue,
            'opening_balance' => $initialBalanceDue,
            'payment_terms' => $validated['payment_terms'] ?? 'Net 30 Days',
            'status' => $validated['status'] ?? 'Active',
            'notes' => $validated['notes'] ?? null,
        ]);

        if (!$canViewCost) {
            $supplier->setAttribute('balance_due', null);
            $supplier->setAttribute('cost_masked', true);
        }

        return response()->json([
            'status' => 'success',
            'cost_masked' => !$canViewCost,
            'message' => 'Supplier created successfully',
            'data' => $supplier,
        ], 201);
    }

    /**
     * Display the specified supplier.
     */
    public function show(Request $request, $id)
    {
        $supplier = Supplier::find($id);

        if (!$supplier) {
            return response()->json([
                'status' => 'error',
                'message' => 'Supplier not found',
            ], 404);
        }

        $canViewCost = $this->accounting()->canViewCost($request);
        if (!$canViewCost) {
            $supplier->setAttribute('balance_due', null);
            $supplier->setAttribute('cost_masked', true);
        }

        return response()->json([
            'status' => 'success',
            'cost_masked' => !$canViewCost,
            'data' => $supplier,
        ]);
    }

    /**
     * Update the specified supplier.
     */
    public function update(Request $request, $id)
    {
        $supplier = Supplier::find($id);

        if (!$supplier) {
            return response()->json([
                'status' => 'error',
                'message' => 'Supplier not found',
            ], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'contact_person' => 'nullable|string|max:255',
            'phone' => 'sometimes|required|string|max:50',
            'email' => 'nullable|email|max:255',
            'category' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'address' => 'nullable|string',
            'balance_due' => 'nullable|numeric',
            'payment_terms' => 'nullable|string|max:100',
            'status' => 'nullable|string|in:Active,Inactive',
            'notes' => 'nullable|string',
        ]);

        $canViewCost = $this->accounting()->canViewCost($request);
        if (!$canViewCost) {
            // Cost-blind callers cannot view or modify AP balance_due; strip it so profile edits succeed without zeroing AP or failing with 422.
            unset($validated['balance_due']);
        } elseif (array_key_exists('balance_due', $validated)) {
            $requestedBalance = round((float)($validated['balance_due'] ?? 0.0), 2);
            $currentBalance = round((float)($supplier->balance_due ?? 0.0), 2);
            if (abs($requestedBalance - $currentBalance) > 0.01) {
                $purchCheckQuery = $supplier->purchases();
                $this->accounting()->excludeOpeningStockPurchases($purchCheckQuery);
                $hasOpeningPayments = $this->accounting()->schemaHasTable('supplier_opening_payments')
                    && DB::table('supplier_opening_payments')->where('supplier_id', $supplier->id)->exists();
                $hasLedgerActivity = $purchCheckQuery->exists()
                    || $supplier->purchaseReturns()->exists()
                    || $hasOpeningPayments;
                if ($hasLedgerActivity) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Cannot modify balance_due directly when purchase, return, or opening balance settlement transactions exist. Use payments or credit notes to settle supplier balances.',
                    ], 422);
                }
                if ($this->accounting()->schemaHasColumn('suppliers', 'opening_balance')) {
                    $validated['opening_balance'] = $requestedBalance;
                }
            } else {
                unset($validated['balance_due']);
            }
        }

        $supplier->update($validated);
        $supplier = $supplier->fresh();
        if (!$canViewCost) {
            $supplier->setAttribute('balance_due', null);
            $supplier->setAttribute('cost_masked', true);
        }

        return response()->json([
            'status' => 'success',
            'cost_masked' => !$canViewCost,
            'message' => 'Supplier updated successfully',
            'data' => $supplier,
        ]);
    }

    /**
     * Toggle active/inactive status of the supplier.
     */
    public function toggleStatus(Request $request, $id)
    {
        $canViewCost = $this->accounting()->canViewCost($request);
        $supplier = Supplier::find($id);

        if (!$supplier) {
            return response()->json([
                'status' => 'error',
                'message' => 'Supplier not found',
            ], 404);
        }

        $supplier->status = ($supplier->status === 'Active') ? 'Inactive' : 'Active';
        $supplier->save();

        if (!$canViewCost) {
            $supplier->setAttribute('balance_due', null);
            $supplier->setAttribute('cost_masked', true);
        }

        return response()->json([
            'status' => 'success',
            'cost_masked' => !$canViewCost,
            'message' => 'Supplier status updated to ' . $supplier->status,
            'data' => $supplier,
        ]);
    }

    /**
     * Remove the specified supplier with Senior Accountant safeguards.
     */
    public function destroy(Request $request, $id)
    {
        $accounting = $this->accounting();
        $canViewCost = $accounting->canViewCost($request);
        $supplier = Supplier::withCount([
            'purchases' => fn($q) => $accounting->excludeOpeningStockPurchases($q),
            'purchaseReturns',
        ])->find($id);

        if (!$supplier) {
            return response()->json([
                'status' => 'error',
                'message' => 'Supplier not found',
            ], 404);
        }

        $purchasesCount = (int)($supplier->purchases_count ?? 0);
        $returnsCount = (int)($supplier->purchase_returns_count ?? 0);
        $openingPaymentsCount = $accounting->schemaHasTable('supplier_opening_payments')
            ? (int)DB::table('supplier_opening_payments')->where('supplier_id', $supplier->id)->count()
            : 0;
        $balanceDue = (float)($supplier->balance_due ?? 0.0);

        if ($purchasesCount > 0 || $returnsCount > 0 || $openingPaymentsCount > 0 || abs($balanceDue) > 0.01) {
            $errMsg = $canViewCost
                ? 'Cannot delete supplier because they have ' . $purchasesCount . ' active purchase invoice(s), ' . $returnsCount . ' return(s), ' . $openingPaymentsCount . ' opening balance settlement(s), or outstanding Accounts Payable balance ($' . number_format($balanceDue, 2) . '). This is protected by accounting safeguards to prevent ledger corruption. Please deactivate the supplier instead.'
                : 'Cannot delete supplier because they have ' . $purchasesCount . ' active purchase invoice(s), ' . $returnsCount . ' return(s), ' . $openingPaymentsCount . ' opening balance settlement(s), or an outstanding Accounts Payable balance. This is protected by accounting safeguards to prevent ledger corruption. Please deactivate the supplier instead.';
            return response()->json([
                'status' => 'error',
                'message' => $errMsg,
                'purchases_count' => $purchasesCount,
                'purchase_returns_count' => $returnsCount,
                'opening_payments_count' => $openingPaymentsCount,
                'balance_due' => $canViewCost ? $balanceDue : null,
                'cost_masked' => !$canViewCost,
            ], 422);
        }

        DB::transaction(function () use ($supplier) {
            Purchase::where('supplier_id', $supplier->id)
                ->where('payment_type', 'Opening Stock')
                ->update(['supplier_id' => null]);
            $supplier->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Supplier deleted successfully',
        ]);
    }

    /**
     * Download sample Excel / CSV template for Supplier Import with UTF-8 BOM.
     */
    public function downloadTemplate()
    {
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="supplier_import_template_utf8.csv"',
        ];

        $columns = [
            'Supplier Name',
            'Contact Person',
            'Phone',
            'Email',
            'Category',
            'Country',
            'City',
            'Address',
            'Balance Due',
            'Payment Terms',
            'Status',
            'Notes',
        ];

        $sampleRows = [
            [
                'Metro Prime Meats Ltd.',
                'U Kyaw Min',
                '+95 9 791 222 333',
                'orders@metromeats.com',
                'Meat & Poultry',
                'Myanmar',
                'Yangon',
                'No. 45, Industrial Zone 1, Hlaing Tharyar, Yangon',
                '1450',
                'Net 15 Days',
                'Active',
                'Premium halal & fresh beef supplier',
            ],
            [
                'Golden Valley Dairy Co.',
                'Daw Hla Hla',
                '+95 9 450 111 222',
                'sales@gvdairy.com',
                'Dairy & Cheese',
                'Myanmar',
                'Mandalay',
                'Pyin Oo Lwin Highland Dairy Farm Depot, Mandalay',
                '620.5',
                'Net 30 Days',
                'Active',
                'Fresh dairy milk and artisan cheese',
            ],
            [
                'Green Farm Fresh Produce',
                'Ko Tun Tun',
                '+95 9 250 888 999',
                'contact@greenfarm.com',
                'Vegetables & Fruits',
                'Myanmar',
                'Yangon',
                'Thiri Mingalar Wholesale Vegetable Market, Yangon',
                '0',
                'Cash on Delivery',
                'Active',
                'Direct farm organic vegetables',
            ],
            [
                'Yangon Beverage & Syrups Distribution',
                'Mr. Lin Naing',
                '+95 9 970 333 444',
                'logistics@ygbev.net',
                'Beverages & Syrups',
                'Myanmar',
                'Yangon',
                'Bayint Naung Wholesale Warehouse 8, Mayangone, Yangon',
                '890',
                'Net 30 Days',
                'Active',
                'Imported syrups and bar concentrates',
            ],
            [
                'EcoPack Wholesale Myanmar',
                'Daw Thida Win',
                '+95 9 311 555 666',
                'sales@ecopack.mm',
                'Packaging & Utensils',
                'Myanmar',
                'Yangon',
                'Shwe Lin Ban Industrial Park, Insein, Yangon',
                '0',
                'Immediate',
                'Active',
                'Biodegradable food packaging & takeaway cups',
            ],
        ];

        $callback = function () use ($columns, $sampleRows) {
            $file = fopen('php://output', 'w');
            // Write UTF-8 BOM for Microsoft Excel on Windows
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, $columns);
            foreach ($sampleRows as $row) {
                fputcsv($file, $row);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Export suppliers to CSV with UTF-8 BOM and filtered criteria.
     */
    public function export(Request $request)
    {
        $query = Supplier::query();

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('contact_person', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('category', 'like', "%{$search}%")
                  ->orWhere('city', 'like', "%{$search}%")
                  ->orWhere('country', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category') && $request->input('category') !== 'All') {
            $query->where('category', $request->input('category'));
        }

        if ($request->filled('status') && $request->input('status') !== 'All') {
            $query->where('status', $request->input('status'));
        }

        $sortBy = $request->input('sort_by', 'id');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSorts = ['id', 'name', 'contact_person', 'phone', 'email', 'category', 'balance_due', 'payment_terms', 'status'];
        if (in_array($sortBy, $allowedSorts)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('id', 'asc');
        }

        $columns = [
            'Supplier ID',
            'Supplier Name',
            'Contact Person',
            'Phone',
            'Email',
            'Category',
            'Country',
            'City',
            'Address',
            'Balance Due',
            'Payment Terms',
            'Status',
            'Notes',
        ];

        $sanitizeCsvCell = function ($value): string {
            $str = (string)($value ?? '');
            if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str)) {
                return "'" . $str;
            }
            return $str;
        };

        $formatPhone = function ($phone) use ($sanitizeCsvCell) {
            $phone = trim((string)$phone);
            if ($phone === '') return '';
            if (preg_match('/^[\d\s+\-()]+$/', $phone)) {
                if (str_starts_with($phone, '0') || str_starts_with($phone, '+') || str_contains($phone, ' ')) {
                    return "'" . $phone;
                }
                return $phone;
            }
            return $sanitizeCsvCell($phone);
        };

        $formatNum = function ($num) {
            $floatVal = (float)$num;
            return ($floatVal == (int)$floatVal) ? (string)(int)$floatVal : (string)number_format($floatVal, 2, '.', '');
        };

        @set_time_limit(300);

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="suppliers_export_' . date('Ymd_His') . '.csv"',
            'Pragma' => 'no-cache',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
            'X-Accel-Buffering' => 'no',
        ];

        $canViewCost = $this->accounting()->canViewCost($request);
        $callback = function () use ($query, $columns, $formatPhone, $formatNum, $canViewCost, $sanitizeCsvCell) {
            $file = fopen('php://output', 'w');
            // Write UTF-8 BOM for Microsoft Excel on Windows
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, $columns);

            $rowCount = 0;
            foreach ($query->toBase()->cursor() as $supplier) {
                fputcsv($file, [
                    $supplier->id,
                    $sanitizeCsvCell($supplier->name),
                    $sanitizeCsvCell($supplier->contact_person ?? ''),
                    $formatPhone($supplier->phone),
                    $sanitizeCsvCell($supplier->email ?? ''),
                    $sanitizeCsvCell($supplier->category ?? 'Retail Electronics'),
                    $sanitizeCsvCell($supplier->country ?? ''),
                    $sanitizeCsvCell($supplier->city ?? ''),
                    $sanitizeCsvCell($supplier->address ?? ''),
                    $canViewCost ? $formatNum($supplier->balance_due ?? 0) : 'Protected',
                    $sanitizeCsvCell($supplier->payment_terms ?? 'Net 30 Days'),
                    $sanitizeCsvCell($supplier->status ?? 'Active'),
                    $sanitizeCsvCell($supplier->notes ?? ''),
                ]);

                $rowCount++;
                if ($rowCount % 200 === 0) {
                    flush();
                }
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Bulk import suppliers from JSON payload parsed from CSV / Excel.
     */
    public function bulkImport(Request $request)
    {
        $items = $request->input('suppliers', []);
        $strategy = $request->input('duplicate_strategy', 'update'); // 'update' | 'skip' | 'create_new'

        if (empty($items) || !is_array($items)) {
            return response()->json([
                'status' => 'error',
                'message' => 'No suppliers provided for import',
            ], 400);
        }

        $cleanPhone = function ($val) {
            $val = trim((string)$val);
            if (str_starts_with($val, '="') && str_ends_with($val, '"')) {
                return substr($val, 2, -1);
            }
            if (str_starts_with($val, '=')) {
                return trim(ltrim($val, '='), '"\'');
            }
            return $val;
        };

        $canViewCost = $this->accounting()->canViewCost($request);
        $hasOpeningPaymentsTable = $this->accounting()->schemaHasTable('supplier_opening_payments');
        $hasOpeningBalanceCol = $this->accounting()->schemaHasColumn('suppliers', 'opening_balance');

        $imported = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($items as $item) {
            $name = trim($item['name'] ?? '');
            $phone = $cleanPhone($item['phone'] ?? '');

            if (empty($name) || empty($phone)) {
                $skipped++;
                continue;
            }

            $email = !empty($item['email']) ? trim($item['email']) : null;
            $category = !empty($item['category']) ? trim($item['category']) : 'Retail Electronics';
            $contactPerson = !empty($item['contact_person']) ? trim($item['contact_person']) : null;
            $country = !empty($item['country']) ? trim($item['country']) : null;
            $city = !empty($item['city']) ? trim($item['city']) : null;
            $address = !empty($item['address']) ? trim($item['address']) : null;
            // BUG-021: Cost-blind users cannot seed or overwrite supplier AP balances via bulk import
            $balanceDue = ($canViewCost && isset($item['balance_due'])) ? round((float)$item['balance_due'], 2) : 0.00;
            $paymentTerms = !empty($item['payment_terms']) ? trim($item['payment_terms']) : 'Net 30 Days';
            $status = !empty($item['status']) && in_array(ucfirst(strtolower(trim($item['status']))), ['Active', 'Inactive'])
                ? ucfirst(strtolower(trim($item['status'])))
                : 'Active';
            $notes = !empty($item['notes']) ? trim($item['notes']) : null;

            // Auto-register category if not exists
            if (!empty($category)) {
                SupplierCategory::firstOrCreate(
                    ['name' => $category],
                    ['color' => '#2563EB', 'status' => 'Active']
                );
            }

            // Match existing by phone or name
            $existing = null;
            if ($strategy !== 'create_new') {
                $existing = Supplier::where('phone', $phone)
                    ->orWhere('name', $name)
                    ->first();
            }

            if ($existing) {
                if ($strategy === 'skip') {
                    $skipped++;
                    continue;
                }

                // Preserve live AP balance when caller lacks products.view_cost, CSV omitted balance_due,
                // or supplier already has ledger / opening-balance settlement history (BUG-021)
                $hasImpLedger = false;
                if ($canViewCost && array_key_exists('balance_due', $item)) {
                    $impPurchQuery = $existing->purchases();
                    $this->accounting()->excludeOpeningStockPurchases($impPurchQuery);
                    $hasOpenPays = $hasOpeningPaymentsTable
                        && DB::table('supplier_opening_payments')->where('supplier_id', $existing->id)->exists();
                    $hasImpLedger = $impPurchQuery->exists() || $existing->purchaseReturns()->exists() || $hasOpenPays;
                }
                $preserveExistingBalance = !$canViewCost || !array_key_exists('balance_due', $item) || $hasImpLedger;

                $updatePayload = [
                    'name' => $name,
                    'contact_person' => $contactPerson ?? $existing->contact_person,
                    'phone' => $phone,
                    'email' => $email ?? $existing->email,
                    'category' => $category ?: $existing->category,
                    'country' => $country ?? $existing->country,
                    'city' => $city ?? $existing->city,
                    'address' => $address ?? $existing->address,
                    'balance_due' => $preserveExistingBalance ? $existing->balance_due : $balanceDue,
                    'payment_terms' => $paymentTerms ?: $existing->payment_terms,
                    'status' => $status,
                    'notes' => $notes ?? $existing->notes,
                ];
                if ($hasOpeningBalanceCol && !$preserveExistingBalance) {
                    $updatePayload['opening_balance'] = $balanceDue;
                }
                $existing->update($updatePayload);
                $updated++;
            } else {
                $createPayload = [
                    'name' => $name,
                    'contact_person' => $contactPerson,
                    'phone' => $phone,
                    'email' => $email,
                    'category' => $category,
                    'country' => $country,
                    'city' => $city,
                    'address' => $address,
                    'balance_due' => $balanceDue,
                    'payment_terms' => $paymentTerms,
                    'status' => $status,
                    'notes' => $notes,
                ];
                if ($hasOpeningBalanceCol) {
                    $createPayload['opening_balance'] = $balanceDue;
                }
                Supplier::create($createPayload);
                $imported++;
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => "Bulk import completed. Imported: {$imported}, Updated: {$updated}, Skipped: {$skipped}",
            'summary' => [
                'imported' => $imported,
                'updated' => $updated,
                'skipped' => $skipped,
            ],
        ]);
    }

    /**
     * List audited opening-balance AP settlement payments for a supplier.
     */
    public function openingPayments(Request $request, $id)
    {
        $supplier = Supplier::find($id);
        if (!$supplier) {
            return response()->json(['status' => 'error', 'message' => 'Supplier not found'], 404);
        }

        $accounting = $this->accounting();
        $canViewCost = $accounting->canViewCost($request);
        $openMap = $accounting->computeSupplierOpeningBalanceAdjustments([(int)$supplier->id], null);
        $openingRemaining = round((float)($openMap[(int)$supplier->id]['opening_adjustment'] ?? 0.0), 2);

        $payments = $accounting->schemaHasTable('supplier_opening_payments')
            ? SupplierOpeningPayment::where('supplier_id', $supplier->id)
                ->orderByDesc('payment_date')
                ->orderByDesc('id')
                ->get()
            : collect();

        if (!$canViewCost) {
            $payments = $payments->map(function ($p) {
                $arr = $p->toArray();
                $arr['amount'] = null;
                return $arr;
            });
        }

        return response()->json([
            'status' => 'success',
            'cost_masked' => !$canViewCost,
            'data' => [
                'supplier_id' => (int)$supplier->id,
                'supplier_name' => $supplier->name,
                'ledger_balance_due' => $canViewCost ? round((float)$supplier->balance_due, 2) : null,
                'opening_balance_due' => $canViewCost ? max(0.0, $openingRemaining) : null,
                'payments' => $payments,
            ],
        ]);
    }

    /**
     * Settle a supplier's prior/go-live Opening AP Balance atomically with full cash-register & Cash Flow audit trail.
     */
    public function addOpeningPayment(Request $request, $id)
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'payment_type' => 'nullable|string|max:100',
            'payment_date' => 'nullable|string|max:50',
            'warehouse_id' => 'nullable|integer',
            'warehouse_name' => 'nullable|string|max:150',
            'cash_register_id' => 'nullable|integer',
            'reference_no' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:1000',
        ]);

        $accounting = $this->accounting();
        if (!$accounting->schemaHasTable('supplier_opening_payments')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Opening balance payments table is not migrated yet.',
            ], 500);
        }

        $amount = round((float)$validated['amount'], 2);
        $paymentType = trim((string)($validated['payment_type'] ?? 'Cash')) ?: 'Cash';
        if ($accounting->isNonCashSettlementType($paymentType)) {
            return response()->json([
                'status' => 'error',
                'message' => "Payment method '{$paymentType}' cannot be used as a monetary settlement for opening AP balance.",
            ], 422);
        }

        $authUser = User::resolveFromRequest($request) ?? $request->user() ?? auth()->user();

        DB::beginTransaction();
        try {
            $supplier = Supplier::where('id', $id)->lockForUpdate()->first();
            if (!$supplier) {
                DB::rollBack();
                return response()->json(['status' => 'error', 'message' => 'Supplier not found'], 404);
            }

            $openMap = $accounting->computeSupplierOpeningBalanceAdjustments([(int)$supplier->id], null);
            $openingDue = round((float)($openMap[(int)$supplier->id]['opening_adjustment'] ?? 0.0), 2);
            if ($openingDue <= 0.005) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'This supplier has no remaining positive opening balance due to settle.',
                ], 422);
            }
            if ($amount > $openingDue + 0.01) {
                DB::rollBack();
                $canViewCostErr = $accounting->canViewCost($request);
                $overpayMsg = $canViewCostErr
                    ? sprintf('Payment amount (%.2f) exceeds remaining supplier opening balance due (%.2f).', $amount, $openingDue)
                    : 'Payment amount exceeds remaining supplier opening balance due.';
                return response()->json([
                    'status' => 'error',
                    'message' => $overpayMsg,
                ], 422);
            }
            // Clamp sub-cent / +0.01 rounding tolerance so opening due never turns negative (BUG-017)
            $amount = round(min($amount, $openingDue), 2);

            $warehouseId = !empty($validated['warehouse_id']) ? (int)$validated['warehouse_id'] : null;
            $warehouseName = trim((string)($validated['warehouse_name'] ?? ''));
            if ($warehouseId !== null) {
                $outlet = Outlet::find($warehouseId);
                if ($outlet && $warehouseName === '') {
                    $warehouseName = (string)$outlet->name;
                }
            } elseif ($warehouseName !== '') {
                $outlet = Outlet::where('name', $warehouseName)->first();
                if ($outlet) {
                    $warehouseId = (int)$outlet->id;
                }
            }
            if ($warehouseId !== null || $warehouseName !== '') {
                $accounting->assertOutletAccess($request, $warehouseId, $warehouseName ?: null);
            }

            $resolvedRegId = null;
            $isCash = $accounting->isCashPaymentType($paymentType);
            if ($isCash || !empty($validated['cash_register_id'])) {
                $explicitRegId = !empty($validated['cash_register_id']) ? (int)$validated['cash_register_id'] : null;
                $regCheck = $accounting->resolveCashRegisterId(
                    $explicitRegId,
                    $authUser,
                    $warehouseId,
                    $paymentType,
                    $amount,
                    $explicitRegId !== null
                );
                if ($regCheck['error'] !== null) {
                    DB::rollBack();
                    return response()->json(['status' => 'error', 'message' => $regCheck['error']], 422);
                }
                $resolvedRegId = $regCheck['cash_register_id'];
                if ($resolvedRegId !== null && $warehouseId === null) {
                    $regRow = CashRegister::find($resolvedRegId);
                    if ($regRow) {
                        $warehouseId = $regRow->warehouse_id ? (int)$regRow->warehouse_id : null;
                        $warehouseName = $warehouseName !== '' ? $warehouseName : (string)($regRow->warehouse_name ?? '');
                    }
                }
            }

            $rawDate = trim((string)($validated['payment_date'] ?? ''));
            $paymentDate = $rawDate !== ''
                ? $accounting->normalizeTransactionDate($rawDate, now()->format('Y-m-d H:i:s'))
                : now()->format('Y-m-d H:i:s');

            $refNo = trim((string)($validated['reference_no'] ?? ''));
            if ($refNo === '') {
                $refNo = 'SOP-' . date('YmdHis') . '-' . Str::upper(Str::random(5));
            }

            $payment = SupplierOpeningPayment::create([
                'supplier_id' => (int)$supplier->id,
                'reference_no' => $refNo,
                'warehouse_id' => $warehouseId,
                'warehouse_name' => $warehouseName !== '' ? $warehouseName : null,
                'cash_register_id' => $isCash ? $resolvedRegId : null,
                'payment_date' => $paymentDate,
                'payment_type' => $paymentType,
                'amount' => $amount,
                'notes' => $validated['notes'] ?? 'Supplier opening AP settlement',
                'user_id' => $authUser?->id,
                'user_name' => $authUser?->name ?? 'Super Admin',
                'user_role' => $authUser?->role ?? 'Super Admin',
                'created_by' => $authUser?->name ?? 'Super Admin',
            ]);

            $supplier->update([
                'balance_due' => round((float)$supplier->balance_due - $amount, 2),
            ]);

            if ($isCash && $resolvedRegId !== null) {
                $accounting->adjustOpenRegisterExpectedCash((int)$resolvedRegId, -$amount);
            }

            DB::commit();
            $accounting->invalidateAllCaches();

            $canViewCost = $accounting->canViewCost($request);
            $freshSupplier = $supplier->fresh();
            if (!$canViewCost && $freshSupplier) {
                $freshSupplier->setAttribute('balance_due', null);
                $freshSupplier->setAttribute('cost_masked', true);
            }
            $afterMap = $accounting->computeSupplierOpeningBalanceAdjustments([(int)$supplier->id], null);
            $afterOpeningDue = round(max(0.0, (float)($afterMap[(int)$supplier->id]['opening_adjustment'] ?? 0.0)), 2);

            return response()->json([
                'status' => 'success',
                'cost_masked' => !$canViewCost,
                'message' => 'Supplier opening balance payment recorded successfully.',
                'data' => [
                    'payment' => $payment,
                    'supplier' => $freshSupplier,
                    'remaining_opening_balance_due' => $canViewCost ? $afterOpeningDue : null,
                ],
            ], 201);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Reverse an audited opening-balance AP settlement payment (blocked if tied to a closed cash register).
     */
    public function deleteOpeningPayment(Request $request, $id, $paymentId)
    {
        $accounting = $this->accounting();
        if (!$accounting->schemaHasTable('supplier_opening_payments')) {
            return response()->json(['status' => 'error', 'message' => 'Opening balance payments table is not migrated yet.'], 500);
        }

        DB::beginTransaction();
        try {
            $supplier = Supplier::where('id', $id)->lockForUpdate()->first();
            if (!$supplier) {
                DB::rollBack();
                return response()->json(['status' => 'error', 'message' => 'Supplier not found'], 404);
            }

            $payment = SupplierOpeningPayment::where('supplier_id', $supplier->id)
                ->where(function ($q) use ($paymentId) {
                    if (is_numeric($paymentId)) {
                        $q->where('id', (int)$paymentId)->orWhere('reference_no', (string)$paymentId);
                    } else {
                        $q->where('reference_no', (string)$paymentId);
                    }
                })
                ->lockForUpdate()
                ->first();

            if (!$payment) {
                DB::rollBack();
                return response()->json(['status' => 'error', 'message' => 'Opening payment not found'], 404);
            }

            if ($payment->warehouse_id || $payment->warehouse_name) {
                $accounting->assertOutletAccess($request, $payment->warehouse_id, $payment->warehouse_name);
            }

            $amount = round((float)$payment->amount, 2);
            $isCash = $accounting->isCashPaymentType((string)$payment->payment_type);
            if ($isCash && !empty($payment->cash_register_id)) {
                $regId = (int)$payment->cash_register_id;
                if ($errMsg = $accounting->assertCashRegisterDeltaMutable([$regId => $amount], [])) {
                    DB::rollBack();
                    return response()->json(['status' => 'error', 'message' => $errMsg], 422);
                }
                $accounting->adjustOpenRegisterExpectedCash($regId, $amount);
            }

            $supplier->update([
                'balance_due' => round((float)$supplier->balance_due + $amount, 2),
            ]);
            $payment->delete();

            DB::commit();
            $accounting->invalidateAllCaches();

            $canViewCost = $accounting->canViewCost($request);
            $freshSupplier = $supplier->fresh();
            if (!$canViewCost && $freshSupplier) {
                $freshSupplier->setAttribute('balance_due', null);
                $freshSupplier->setAttribute('cost_masked', true);
            }

            return response()->json([
                'status' => 'success',
                'cost_masked' => !$canViewCost,
                'message' => 'Supplier opening balance payment deleted and balance restored.',
                'data' => [
                    'supplier' => $freshSupplier,
                ],
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Parse an uploaded .xlsx / .xls / .csv spreadsheet via PhpSpreadsheet and return RFC-4180 CSV text
     * so the interactive frontend import preview modal handles Excel workbooks natively.
     */
    public function parseSpreadsheet(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:10240',
        ]);

        try {
            $file = $request->file('file');
            $spreadsheet = IOFactory::load($file->getRealPath());
            $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);

            $stream = fopen('php://temp', 'r+');
            $nonEmptyRows = 0;
            foreach ($rows as $row) {
                $cells = array_map(static fn($v) => $v === null ? '' : trim((string)$v), (array)$row);
                if (count(array_filter($cells, static fn($c) => $c !== '')) === 0) {
                    continue;
                }
                fputcsv($stream, $cells);
                $nonEmptyRows++;
            }
            rewind($stream);
            $csvText = stream_get_contents($stream) ?: '';
            fclose($stream);

            return response()->json([
                'status' => 'success',
                'csv_text' => $csvText,
                'row_count' => max(0, $nonEmptyRows - 1),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to parse spreadsheet: ' . $e->getMessage(),
            ], 422);
        }
    }
}
