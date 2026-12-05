<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesMasterList;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerGroup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

class CustomerController extends Controller
{
    use PaginatesMasterList;

    private const ALLOWED_CURSOR_SORTS = [
        'id',
        'customer_id',
        'name',
        'phone',
        'email',
        'tier',
        'total_spent',
        'total_visits',
        'status',
        'created_at',
    ];

    /**
     * Display a listing of customers with keyset cursor pagination (default 50/scroll).
     */
    public function index(Request $request)
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';

        if ($request->boolean('compact')) {
            $compactQuery = Customer::query()
                ->select(['id', 'customer_id', 'name', 'phone', 'email', 'tier', 'credit_limit', 'status']);

            $rawSearch = trim((string) $request->input('search', ''));
            $rawSearch = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $rawSearch) ?? $rawSearch;
            $rawSearch = str_replace(["\u{00A0}", '•', '|'], ' ', $rawSearch);
            $rawSearch = trim($rawSearch);
            $searchNoHash = ltrim($rawSearch, "# \t");

            $escapeLike = static fn (string $v): string => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $v);

            if ($searchNoHash !== '') {
                $tokens = array_slice(
                    array_values(array_filter(preg_split('/\s+/u', mb_strtolower($searchNoHash, 'UTF-8')) ?: [])),
                    0,
                    6
                );
                $fullDigits = preg_replace('/[^0-9]/', '', $searchNoHash) ?? '';
                $isPhoneQuery = strlen($fullDigits) >= 3 && preg_match('/^[\d\s\-+()]+$/', $searchNoHash);

                if ($isPhoneQuery) {
                    $digitLike = '%' . $escapeLike($fullDigits) . '%';
                    $intlLike = (str_starts_with($fullDigits, '09') && strlen($fullDigits) >= 5)
                        ? ('%' . $escapeLike('95' . substr($fullDigits, 1)) . '%')
                        : null;
                    $compactQuery->where(function ($q) use ($digitLike, $intlLike, $searchNoHash) {
                        $q->whereRaw(
                            "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') LIKE ? ESCAPE '!'",
                            [$digitLike]
                        )->orWhereRaw("LOWER(COALESCE(customer_id, '')) LIKE ? ESCAPE '!'", [$digitLike])
                         ->orWhereRaw("LOWER(COALESCE(name, '')) LIKE ? ESCAPE '!'", [$digitLike]);
                        if ($intlLike !== null) {
                            $q->orWhereRaw(
                                "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') LIKE ? ESCAPE '!'",
                                [$intlLike]
                            );
                        }
                        if (ctype_digit($searchNoHash) && strlen($searchNoHash) <= 18) {
                            $q->orWhere('id', (int) $searchNoHash);
                        }
                    });
                } else {
                    foreach ($tokens as $tok) {
                        $cleanTok = ltrim($tok, '#');
                        if ($cleanTok === '') {
                            continue;
                        }
                        $like = '%' . $escapeLike($cleanTok) . '%';
                        $foldedTok = preg_replace('/[\-\s_+()]+/u', '', $cleanTok) ?? '';
                        $digitsOnly = preg_replace('/[^0-9]/', '', $cleanTok) ?? '';
                        $compactQuery->where(function ($q) use ($like, $foldedTok, $digitsOnly, $cleanTok, $escapeLike) {
                            $q->whereRaw("LOWER(COALESCE(name, '')) LIKE ? ESCAPE '!'", [$like])
                              ->orWhereRaw("LOWER(COALESCE(customer_id, '')) LIKE ? ESCAPE '!'", [$like])
                              ->orWhereRaw("LOWER(COALESCE(phone, '')) LIKE ? ESCAPE '!'", [$like])
                              ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE ? ESCAPE '!'", [$like])
                              ->orWhereRaw("LOWER(COALESCE(tier, '')) LIKE ? ESCAPE '!'", [$like]);
                            if (ctype_digit($cleanTok) && strlen($cleanTok) <= 18) {
                                $q->orWhere('id', (int) $cleanTok);
                            }
                            if (strlen($digitsOnly) >= 3 && $digitsOnly !== $cleanTok) {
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
                                )->orWhereRaw(
                                    "REPLACE(REPLACE(LOWER(COALESCE(customer_id, '')), '-', ''), ' ', '') LIKE ? ESCAPE '!'",
                                    [$foldedLike]
                                );
                            }
                        });
                    }
                }
            }
            $statusParam = trim((string) $request->input('status', ''));
            if ($statusParam !== '' && strcasecmp($statusParam, 'All') !== 0) {
                if (strcasecmp($statusParam, 'Active') === 0) {
                    $compactQuery->where(static fn ($q) => $q->whereRaw("LOWER(TRIM(COALESCE(status, ''))) = 'active'")->orWhereNull('status'));
                } else {
                    $compactQuery->whereRaw("LOWER(TRIM(COALESCE(status, ''))) = ?", [mb_strtolower($statusParam, 'UTF-8')]);
                }
            }

            $isPaginatedCompact = $request->has('page') || $request->has('per_page');
            $page = max(1, (int) $request->input('page', 1));
            $perPage = $isPaginatedCompact
                ? min(5000, max(1, (int) $request->input('per_page', 50)))
                : 1000;
            $offset = ($page - 1) * $perPage;

            if ($searchNoHash !== '') {
                $prefixLike = $escapeLike(mb_strtolower($searchNoHash, 'UTF-8')) . '%';
                $compactQuery->orderByRaw(
                    "CASE WHEN LOWER(COALESCE(name, '')) LIKE ? ESCAPE '!' THEN 0 " .
                    "WHEN LOWER(COALESCE(phone, '')) LIKE ? ESCAPE '!' OR LOWER(COALESCE(customer_id, '')) LIKE ? ESCAPE '!' THEN 1 " .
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

            // Attach accurate real-time net AR balance (gross due - open return credits) strictly for
            // small paginated dropdown pages (<= 100 IDs) so client-side credit limit guards stay exact
            // without any full-table join overhead.
            if ($isPaginatedCompact && $perPage <= 100 && $count > 0) {
                $ids = $rows->pluck('id')->all();
                $excludedStatuses = [
                    'Voided', 'voided', 'VOIDED',
                    'Cancelled', 'cancelled', 'CANCELLED',
                    'Canceled', 'canceled', 'CANCELED',
                    'Draft', 'draft', 'DRAFT',
                    'Pending', 'pending', 'PENDING',
                    'Ordered', 'ordered', 'ORDERED',
                ];
                $grossByCustomer = DB::table('sales')
                    ->selectRaw('customer_id, COALESCE(SUM(CASE WHEN due_amount > 0 THEN due_amount ELSE 0 END), 0) as gross_due')
                    ->whereIn('customer_id', $ids)
                    ->where(static function ($sub) use ($excludedStatuses) {
                        $sub->whereNull('status')->orWhereNotIn('status', $excludedStatuses);
                    })
                    ->where(static function ($sub) {
                        $sub->whereNull('payment_status')
                            ->orWhereRaw("LOWER(TRIM(payment_status)) != 'paid'");
                    })
                    ->groupBy('customer_id')
                    ->pluck('gross_due', 'customer_id');

                $returnCreditByCustomer = DB::table('sale_returns')
                    ->selectRaw('customer_id, COALESCE(SUM(due_amount), 0) as return_credit')
                    ->whereIn('customer_id', $ids)
                    ->where(static function ($sub) use ($excludedStatuses) {
                        $sub->whereNull('status')->orWhereNotIn('status', $excludedStatuses);
                    })
                    ->where('due_amount', '>', 0)
                    ->groupBy('customer_id')
                    ->pluck('return_credit', 'customer_id');

                $rows->each(static function ($row) use ($grossByCustomer, $returnCreditByCustomer) {
                    $cid = $row->id;
                    $gross = (float) ($grossByCustomer[$cid] ?? 0.0);
                    $ret = (float) ($returnCreditByCustomer[$cid] ?? 0.0);
                    $row->setAttribute('total_due', round(max(0.0, $gross - $ret), 2));
                });
            }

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

        $sortBy = (string) $request->input('sort_by', 'id');
        if ($sortBy === 'spent') {
            $sortBy = 'total_spent';
        } elseif ($sortBy === 'due') {
            $sortBy = 'total_due';
        }
        $allowedAllSorts = [...self::ALLOWED_CURSOR_SORTS, 'total_due'];
        if (!in_array($sortBy, $allowedAllSorts, true)) {
            $sortBy = 'id';
        }
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $dueFilter = (string) $request->input('due', 'All');
        $needsDueJoin = $sortBy === 'total_due' || ($dueFilter !== '' && $dueFilter !== 'All');

        $excludedStatuses = [
            'Voided', 'voided', 'VOIDED',
            'Cancelled', 'cancelled', 'CANCELLED',
            'Canceled', 'canceled', 'CANCELED',
            'Draft', 'draft', 'DRAFT',
            'Pending', 'pending', 'PENDING',
            'Ordered', 'ordered', 'ORDERED',
        ];

        $dueExpr = 'CASE WHEN COALESCE(r_due.gross_due, 0) - COALESCE(rc_due.return_credit, 0) > 0 THEN COALESCE(r_due.gross_due, 0) - COALESCE(rc_due.return_credit, 0) ELSE 0 END';

        $baseQueryFactory = function (bool $withSelect) use ($needsDueJoin, $excludedStatuses, $dueExpr) {
            $q = DB::table('customers as c');
            if ($needsDueJoin) {
                $receivableSub = DB::table('sales')
                    ->selectRaw('customer_id, COUNT(*) as sales_count, SUM(CASE WHEN due_amount > 0 THEN due_amount ELSE 0 END) as gross_due')
                    ->where(function ($sub) use ($excludedStatuses) {
                        $sub->whereNull('status')->orWhereNotIn('status', $excludedStatuses);
                    })
                    ->whereNotNull('customer_id')
                    ->groupBy('customer_id');

                $returnCreditSub = DB::table('sale_returns')
                    ->selectRaw('customer_id, SUM(due_amount) as return_credit')
                    ->where(function ($sub) use ($excludedStatuses) {
                        $sub->whereNull('status')->orWhereNotIn('status', $excludedStatuses);
                    })
                    ->where('due_amount', '>', 0)
                    ->whereNotNull('customer_id')
                    ->groupBy('customer_id');

                $q->leftJoinSub($receivableSub, 'r_due', function ($join) {
                    $join->on('r_due.customer_id', '=', 'c.id');
                })->leftJoinSub($returnCreditSub, 'rc_due', function ($join) {
                    $join->on('rc_due.customer_id', '=', 'c.id');
                });
            }

            if (!$withSelect) {
                return $q;
            }

            $cols = [
                'c.id',
                'c.customer_id',
                'c.name',
                'c.phone',
                'c.email',
                'c.tier',
                'c.reward_points',
                'c.total_spent',
                'c.credit_limit',
                'c.total_visits',
                'c.avatar',
                'c.status',
                'c.notes',
                'c.created_at',
                'c.updated_at',
            ];
            if ($needsDueJoin) {
                $cols[] = DB::raw('COALESCE(r_due.sales_count, 0) as sales_count');
                $cols[] = DB::raw("{$dueExpr} as total_due");
            }
            return $q->select($cols);
        };

        $applyFilters = static function ($query) use ($request, $dueFilter, $dueExpr): void {
            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $query->where(function ($q) use ($search) {
                    $q->where('c.name', 'like', "%{$search}%")
                        ->orWhere('c.customer_id', 'like', "%{$search}%")
                        ->orWhere('c.phone', 'like', "%{$search}%")
                        ->orWhere('c.email', 'like', "%{$search}%")
                        ->orWhere('c.tier', 'like', "%{$search}%");
                });
            }

            if ($request->filled('tier') && $request->input('tier') !== 'All') {
                $query->where('c.tier', $request->input('tier'));
            }

            if ($request->filled('status') && $request->input('status') !== 'All') {
                $query->where('c.status', $request->input('status'));
            }

            $dueNorm = strtolower(trim($dueFilter));
            if (in_array($dueNorm, ['has due', 'has_due', 'with_due'], true)) {
                $query->whereRaw("{$dueExpr} > 0");
            } elseif (in_array($dueNorm, ['zero due', 'zero_due', 'no due', 'no_due'], true)) {
                $query->whereRaw("{$dueExpr} = 0");
            }
        };

        $result = $this->executeMasterListPagination(
            $request,
            $baseQueryFactory,
            $applyFilters,
            'c',
            $sortBy,
            $sortOrder,
            self::ALLOWED_CURSOR_SORTS,
            50,
            200,
            ['id', 'total_visits'],
            ['total_spent']
        );

        $pageRows = $result['rows'];
        if (!$needsDueJoin && $pageRows->isNotEmpty()) {
            $pageIds = $pageRows->pluck('id')->all();

            $salesCounts = DB::table('sales')
                ->selectRaw('customer_id, COUNT(*) as cnt')
                ->whereIn('customer_id', $pageIds)
                ->groupBy('customer_id')
                ->pluck('cnt', 'customer_id');

            $grossDues = DB::table('sales')
                ->selectRaw('customer_id, SUM(due_amount) as gross_due')
                ->whereIn('customer_id', $pageIds)
                ->where(function ($sub) use ($excludedStatuses) {
                    $sub->whereNull('status')->orWhereNotIn('status', $excludedStatuses);
                })
                ->where('due_amount', '>', 0)
                ->groupBy('customer_id')
                ->pluck('gross_due', 'customer_id');

            $returnCredits = DB::table('sale_returns')
                ->selectRaw('customer_id, SUM(due_amount) as return_credit')
                ->whereIn('customer_id', $pageIds)
                ->where(function ($sub) use ($excludedStatuses) {
                    $sub->whereNull('status')->orWhereNotIn('status', $excludedStatuses);
                })
                ->where('due_amount', '>', 0)
                ->groupBy('customer_id')
                ->pluck('return_credit', 'customer_id');

            foreach ($pageRows as $row) {
                $row->sales_count = (int) ($salesCounts[$row->id] ?? 0);
                $netDue = (float) ($grossDues[$row->id] ?? 0) - (float) ($returnCredits[$row->id] ?? 0);
                $row->total_due = max(0.0, round($netDue, 2));
            }
        }

        $formatted = $pageRows->map(static function ($row) {
            return [
                'id' => (int) $row->id,
                'customer_id' => $row->customer_id,
                'name' => $row->name,
                'phone' => $row->phone,
                'email' => $row->email,
                'tier' => $row->tier,
                'reward_points' => (int) ($row->reward_points ?? 0),
                'total_spent' => (float) ($row->total_spent ?? 0),
                'credit_limit' => $row->credit_limit !== null ? (float) $row->credit_limit : null,
                'total_visits' => (int) ($row->total_visits ?? 0),
                'avatar' => $row->avatar,
                'status' => $row->status,
                'notes' => $row->notes,
                'sales_count' => (int) ($row->sales_count ?? 0),
                'total_due' => max(0.0, round((float) ($row->total_due ?? 0), 2)),
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ];
        })->all();

        $summaryData = Customer::selectRaw("
            COUNT(*) as total_customers,
            SUM(CASE WHEN tier IN ('VIP Platinum', 'Gold VIP') THEN 1 ELSE 0 END) as vip_members,
            SUM(CASE WHEN status = 'Active' THEN 1 ELSE 0 END) as active_customers
        ")->first();

        return response()->json([
            'status' => 'success',
            'summary' => [
                'total_customers' => (int) ($summaryData->total_customers ?? 0),
                'vip_members' => (int) ($summaryData->vip_members ?? 0),
                'active_customers' => (int) ($summaryData->active_customers ?? 0),
            ],
            'data' => $formatted,
            'total' => $result['total'],
            'pagination' => $result['pagination'],
        ])->header('Cache-Control', $noStoreHeader);
    }

    /**
     * Generate the next sequential unique Customer ID (e.g. CUST-00021).
     */
    public function generateCustomerId(Request $request)
    {
        $existing = Customer::whereNotNull('customer_id')->pluck('customer_id');
        $maxNum = 0;

        foreach ($existing as $cid) {
            if (preg_match('/(?:CUST-)?([0-9]+)$/i', (string)$cid, $matches)) {
                $n = (int)$matches[1];
                if ($n > $maxNum && $n < 999999) {
                    $maxNum = $n;
                }
            }
        }

        $nextNum = $maxNum + 1;
        $candidateId = 'CUST-' . sprintf('%05d', $nextNum);
        while (Customer::where('customer_id', $candidateId)->exists()) {
            $nextNum++;
            $candidateId = 'CUST-' . sprintf('%05d', $nextNum);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'customer_id' => $candidateId,
            ],
            'customer_id' => $candidateId,
            'next_number' => $nextNum,
        ]);
    }

    /**
     * Store a newly created customer.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'customer_id' => 'nullable|string|max:50|unique:customers,customer_id',
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'tier' => 'nullable|string|max:100',
            'credit_limit' => 'nullable|numeric|min:0',
            'total_spent' => 'nullable|numeric',
            'total_visits' => 'nullable|integer',
            'avatar' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
            'notes' => 'nullable|string',
        ]);

        $customerId = !empty($validated['customer_id']) ? trim($validated['customer_id']) : null;
        if (empty($customerId)) {
            $existing = Customer::whereNotNull('customer_id')->pluck('customer_id');
            $maxNum = 0;
            foreach ($existing as $cid) {
                if (preg_match('/(?:CUST-)?([0-9]+)$/i', (string)$cid, $matches)) {
                    $n = (int)$matches[1];
                    if ($n > $maxNum && $n < 999999) $maxNum = $n;
                }
            }
            $nextNum = $maxNum + 1;
            $customerId = 'CUST-' . sprintf('%05d', $nextNum);
            while (Customer::where('customer_id', $customerId)->exists()) {
                $nextNum++;
                $customerId = 'CUST-' . sprintf('%05d', $nextNum);
            }
        }

        $customer = Customer::create([
            'customer_id' => $customerId,
            'name' => $validated['name'],
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'tier' => $validated['tier'] ?? 'Silver Regular',
            'credit_limit' => isset($validated['credit_limit']) ? (float)$validated['credit_limit'] : null,
            'total_spent' => $validated['total_spent'] ?? 0.00,
            'total_visits' => $validated['total_visits'] ?? 1,
            'avatar' => $validated['avatar'] ?? 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150',
            'status' => $validated['status'] ?? 'Active',
            'notes' => $validated['notes'] ?? null,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Customer created successfully',
            'data' => $customer,
        ], 201);
    }

    /**
     * Display the specified customer.
     */
    public function show($id)
    {
        $customer = Customer::withCount(['sales'])
            ->withSum(['sales as receivable_due_sum' => function ($q) {
                Customer::applyReceivableScope($q)->where('due_amount', '>', 0);
            }], 'due_amount')
            ->withSum(['saleReturns as open_return_credit_sum' => function ($q) {
                Customer::applyActiveReturnCreditScope($q);
            }], 'due_amount')
            ->find($id);

        if (!$customer) {
            return response()->json([
                'status' => 'error',
                'message' => 'Customer not found',
            ], 404);
        }

        $customer->total_due = $customer->total_due;

        return response()->json([
            'status' => 'success',
            'data' => $customer,
        ]);
    }

    /**
     * Identify protected system Walk-in / Guest customer records (BUG-010 / C-07).
     */
    private function isProtectedWalkInCustomer(Customer $customer): bool
    {
        $name = strtolower(trim((string) $customer->name));
        $cid = strtolower(trim((string) ($customer->customer_id ?? '')));

        return str_contains($name, 'walk-in')
            || str_contains($name, 'walk in')
            || str_contains($name, 'walkin')
            || $name === 'guest'
            || $cid === 'walk-in-customer'
            || $cid === 'cust-walk-in';
    }

    /**
     * Update the specified customer.
     */
    public function update(Request $request, $id)
    {
        $customer = Customer::find($id);

        if (!$customer) {
            return response()->json([
                'status' => 'error',
                'message' => 'Customer not found',
            ], 404);
        }

        $validated = $request->validate([
            'customer_id' => 'sometimes|nullable|string|max:50|unique:customers,customer_id,' . $id,
            'name' => 'sometimes|required|string|max:255',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'tier' => 'nullable|string|max:100',
            'credit_limit' => 'nullable|numeric|min:0',
            'avatar' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
            'notes' => 'nullable|string',
        ]);

        if ($this->isProtectedWalkInCustomer($customer)) {
            if (array_key_exists('name', $validated) && strcasecmp(trim((string) $validated['name']), trim((string) $customer->name)) !== 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'System Walk-in Customer is protected and cannot be renamed.',
                ], 422);
            }
            if (array_key_exists('status', $validated) && strcasecmp((string) $validated['status'], 'Active') !== 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'System Walk-in Customer is protected and cannot be deactivated.',
                ], 422);
            }
            if (isset($validated['credit_limit']) && (float) $validated['credit_limit'] > 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'System Walk-in Customer cannot be assigned a credit limit.',
                ], 422);
            }
        }

        // Never allow API update calls to tamper with ledger-driven lifetime totals
        unset($validated['total_spent'], $validated['total_visits']);

        $previousAvatar = trim((string) ($customer->avatar ?? ''));
        $customer->update($validated);
        if (array_key_exists('avatar', $validated)) {
            $nextAvatar = trim((string) ($customer->avatar ?? ''));
            if ($previousAvatar !== '' && $previousAvatar !== $nextAvatar) {
                app(\App\Services\ImageCleanupService::class)->deleteIfUnreferenced($previousAvatar);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Customer updated successfully',
            'data' => $customer,
        ]);
    }

    /**
     * Toggle active/inactive status of the customer.
     */
    public function toggleStatus($id)
    {
        $customer = Customer::find($id);

        if (!$customer) {
            return response()->json([
                'status' => 'error',
                'message' => 'Customer not found',
            ], 404);
        }

        if ($this->isProtectedWalkInCustomer($customer)) {
            return response()->json([
                'status' => 'error',
                'message' => 'System Walk-in Customer is protected and cannot be deactivated.',
            ], 422);
        }

        $customer->status = ($customer->status === 'Active') ? 'Inactive' : 'Active';
        $customer->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Customer status updated to ' . $customer->status,
            'data' => $customer,
        ]);
    }

    /**
     * Remove the specified customer with Senior Accountant safeguards.
     */
    public function destroy($id)
    {
        $customer = Customer::withCount(['sales', 'saleReturns', 'quotations'])->find($id);

        if (!$customer) {
            return response()->json([
                'status' => 'error',
                'message' => 'Customer not found',
            ], 404);
        }

        if ($this->isProtectedWalkInCustomer($customer)) {
            return response()->json([
                'status' => 'error',
                'message' => 'System Walk-in Customer is protected and cannot be deleted.',
            ], 422);
        }

        $salesCount = (int)($customer->sales_count ?? 0);
        $returnsCount = (int)($customer->sale_returns_count ?? 0);
        $quotationsCount = (int)($customer->quotations_count ?? 0);
        $totalDue = (float)($customer->sales()->sum('due_amount') ?? 0.0);

        if ($salesCount > 0 || $returnsCount > 0 || $quotationsCount > 0 || $totalDue > 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot delete customer because they have ' . $salesCount . ' active sales invoice(s), ' . $returnsCount . ' return(s), ' . $quotationsCount . ' quotation(s), or outstanding Accounts Receivable due debt ($' . number_format($totalDue, 2) . '). This is protected by accounting safeguards to prevent ledger corruption. Please deactivate the customer instead.',
                'sales_count' => $salesCount,
                'sale_returns_count' => $returnsCount,
                'quotations_count' => $quotationsCount,
                'total_due' => $totalDue,
            ], 422);
        }

        $customer->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Customer deleted successfully',
        ]);
    }

    /**
     * Download sample Excel / CSV template for Customer Import with UTF-8 BOM.
     */
    public function downloadTemplate()
    {
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="customer_import_template_utf8.csv"',
        ];

        $columns = [
            'Customer Name',
            'Phone',
            'Email',
            'Customer Group',
            'Total Spent',
            'Total Visits',
            'Status',
            'Notes',
        ];

        $sampleRows = [
            [
                'Mr. David Aung',
                '+95 9 1234 5678',
                'david.aung@gmail.com',
                'VIP Platinum',
                '3420.00',
                '48',
                'Active',
                'Corporate regular client',
            ],
            [
                'Ms. Emily Watson',
                '+95 9 9876 5432',
                'emily.w@restaurant.com',
                'Gold VIP',
                '1890.00',
                '26',
                'Active',
                'Executive partner account',
            ],
            [
                'Ko Aung Kyaw',
                '+95 9 5555 4444',
                'aungkyaw@myanmar.net',
                'Silver Regular',
                '840.00',
                '14',
                'Active',
                'Frequent buyer',
            ],
            [
                'Daw Khin Khin',
                '+95 9 7788 9900',
                'khin.khin@yangon.biz',
                'Gold VIP',
                '1450.00',
                '19',
                'Active',
                'Retail boutique owner',
            ],
            [
                'Mr. Michael Chen',
                '+95 9 3322 1100',
                'm.chen@venture.sg',
                'Bronze Club',
                '310.00',
                '5',
                'Active',
                'New club member',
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
     * Export customers to CSV with UTF-8 BOM and filtered criteria.
     */
    public function export(Request $request)
    {
        $query = Customer::withCount(['sales'])
            ->withSum(['sales as receivable_due_sum' => function ($q) {
                Customer::applyReceivableScope($q)->where('due_amount', '>', 0);
            }], 'due_amount')
            ->withSum(['saleReturns as open_return_credit_sum' => function ($q) {
                Customer::applyActiveReturnCreditScope($q);
            }], 'due_amount');

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('tier', 'like', "%{$search}%");
            });
        }

        if ($request->filled('tier') && $request->input('tier') !== 'All') {
            $query->where('tier', $request->input('tier'));
        }

        if ($request->filled('status') && $request->input('status') !== 'All') {
            $query->where('status', $request->input('status'));
        }

        $sortBy = $request->input('sort_by', 'id');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSorts = ['id', 'name', 'phone', 'email', 'tier', 'total_spent', 'total_visits', 'status'];
        if (in_array($sortBy, $allowedSorts)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('id', 'asc');
        }

        $columns = [
            'Customer ID',
            'Customer Name',
            'Phone',
            'Email',
            'Customer Group',
            'Total Spent',
            'Total Due',
            'Sales Count',
            'Total Visits',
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
            'Content-Disposition' => 'attachment; filename="customers_export_' . date('Ymd_His') . '.csv"',
            'Pragma' => 'no-cache',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
            'X-Accel-Buffering' => 'no',
        ];

        $callback = function () use ($query, $columns, $formatPhone, $formatNum, $sanitizeCsvCell) {
            $file = fopen('php://output', 'w');
            // Write UTF-8 BOM for Microsoft Excel on Windows
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, $columns);

            $rowCount = 0;
            foreach ($query->cursor() as $customer) {
                $totalDue = (float)($customer->total_due ?? 0.0);
                fputcsv($file, [
                    $sanitizeCsvCell($customer->customer_id ?: $customer->id),
                    $sanitizeCsvCell($customer->name),
                    $formatPhone($customer->phone),
                    $sanitizeCsvCell($customer->email ?? ''),
                    $sanitizeCsvCell($customer->tier ?? 'Silver Regular'),
                    $formatNum($customer->total_spent ?? 0),
                    $formatNum($totalDue),
                    $customer->sales_count ?? 0,
                    $customer->total_visits ?? 0,
                    $sanitizeCsvCell($customer->status ?? 'Active'),
                    $sanitizeCsvCell($customer->notes ?? ''),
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
     * Bulk import customers from JSON payload parsed from CSV / Excel.
     */
    public function bulkImport(Request $request)
    {
        $items = $request->input('customers', []);
        $strategy = $request->input('duplicate_strategy', 'update'); // 'update' | 'skip' | 'create_new'

        if (empty($items) || !is_array($items)) {
            return response()->json([
                'status' => 'error',
                'message' => 'No customers provided for import',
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

        $existingIds = Customer::whereNotNull('customer_id')->pluck('customer_id');
        $maxNum = 0;
        foreach ($existingIds as $cid) {
            if (preg_match('/(?:CUST-)?([0-9]+)$/i', (string)$cid, $matches)) {
                $n = (int)$matches[1];
                if ($n > $maxNum && $n < 999999) {
                    $maxNum = $n;
                }
            }
        }
        $nextCustomerId = function () use (&$maxNum): string {
            do {
                $maxNum++;
                $candidate = 'CUST-' . sprintf('%05d', $maxNum);
            } while (Customer::where('customer_id', $candidate)->exists());
            return $candidate;
        };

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
            $tier = !empty($item['tier']) ? trim($item['tier']) : (!empty($item['group']) ? trim($item['group']) : 'Silver Regular');
            $creditLimit = isset($item['credit_limit']) && $item['credit_limit'] !== '' && is_numeric($item['credit_limit']) && (float)$item['credit_limit'] >= 0
                ? (float)$item['credit_limit']
                : null;
            $totalSpent = isset($item['total_spent']) ? (float)$item['total_spent'] : 0.00;
            $totalVisits = isset($item['total_visits']) ? (int)$item['total_visits'] : 1;
            $status = !empty($item['status']) && in_array(ucfirst(strtolower(trim($item['status']))), ['Active', 'Inactive'])
                ? ucfirst(strtolower(trim($item['status'])))
                : 'Active';
            $notes = !empty($item['notes']) ? trim($item['notes']) : null;

            // Auto-register customer group if not exists (using correct discount_percentage column)
            if (!empty($tier)) {
                CustomerGroup::firstOrCreate(
                    ['name' => $tier],
                    ['discount_percentage' => 0, 'status' => 'Active']
                );
            }

            // Match existing by phone or name
            $existing = null;
            if ($strategy !== 'create_new') {
                $existing = Customer::where('phone', $phone)
                    ->orWhere('name', $name)
                    ->first();
            }

            if ($existing) {
                if ($strategy === 'skip') {
                    $skipped++;
                    continue;
                }

                // Update existing customer
                $updatePayload = [
                    'name' => $name,
                    'phone' => $phone,
                    'email' => $email ?? $existing->email,
                    'tier' => $tier ?: $existing->tier,
                    'status' => $status,
                    'notes' => $notes ?? $existing->notes,
                ];
                if ($creditLimit !== null) {
                    $updatePayload['credit_limit'] = $creditLimit;
                }
                if (empty($existing->customer_id)) {
                    $updatePayload['customer_id'] = $nextCustomerId();
                }
                $existing->update($updatePayload);
                $updated++;
            } else {
                $requestedCustomerId = !empty($item['customer_id']) ? trim((string)$item['customer_id']) : null;
                if ($requestedCustomerId !== null && Customer::where('customer_id', $requestedCustomerId)->exists()) {
                    $requestedCustomerId = null;
                }
                $assignedCustomerId = $requestedCustomerId ?: $nextCustomerId();

                Customer::create([
                    'customer_id' => $assignedCustomerId,
                    'name' => $name,
                    'phone' => $phone,
                    'email' => $email,
                    'tier' => $tier,
                    'credit_limit' => $creditLimit,
                    'total_spent' => $totalSpent,
                    'total_visits' => $totalVisits,
                    'status' => $status,
                    'notes' => $notes,
                    'avatar' => 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=150',
                ]);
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
