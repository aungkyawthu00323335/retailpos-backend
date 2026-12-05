<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashRegister;
use App\Models\CashRegisterTransaction;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Expense;
use App\Models\Outlet;
use App\Models\User;
use App\Services\PurchaseAccountingService;
use App\Services\TelegramNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class CashRegisterController extends Controller
{
    private const OPEN_STATUSES = ['open', 'Open', 'OPEN', 'opened', 'Opened', 'OPENED'];

    private function noStoreJson(array $payload, int $status = 200)
    {
        return response()->json($payload, $status)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    private function resolveAuthUser(Request $request)
    {
        $resolved = User::resolveFromRequest($request);
        if ($resolved) {
            return $resolved->loadMissing('roleModel');
        }
        if ($request->filled('user_id')) {
            $user = User::with('roleModel')->find($request->input('user_id'));
            if ($user) {
                User::attachResolvedToRequest($request, $user);
                return $user;
            }
        }
        if ($request->user()) {
            return $request->user()->loadMissing('roleModel');
        }
        if (app()->environment('testing')) {
            return User::with('roleModel')->where('role', 'Super Admin')->first()
                ?: User::with('roleModel')->first();
        }
        return null;
    }

    private function isRegisterSupervisor(?User $user): bool
    {
        if (!$user) {
            return true;
        }
        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            return true;
        }
        $role = strtolower(trim((string)($user->roleModel?->name ?? $user->role ?? '')));
        if (in_array($role, ['super admin', 'super_admin', 'admin', 'administrator', 'owner', 'manager', 'store manager', 'accountant'], true)) {
            return true;
        }
        return $user->hasPermission('cash_register.manage') || $user->hasPermission('cash_register.view_all');
    }

    private function assertRegisterAccess(Request $request, ?User $user, CashRegister $register): void
    {
        app(PurchaseAccountingService::class)->assertOutletAccess(
            $request,
            $register->warehouse_id ? (int)$register->warehouse_id : null,
            $register->warehouse_name
        );

        if ($user && !$this->isRegisterSupervisor($user)) {
            $ownsById = $register->user_id && (int)$register->user_id === (int)$user->id;
            $ownsByName = !$register->user_id && $register->user_name && strcasecmp(trim((string)$register->user_name), trim((string)$user->name)) === 0;
            if (!$ownsById && !$ownsByName) {
                abort(403, 'You do not have permission to access another cashier\'s cash register.');
            }
        }
    }

    private function applyRegisterScopeFilter($query, Request $request, ?User $user, bool $allowRequestUserFilter = true)
    {
        $accounting = app(PurchaseAccountingService::class);
        $allowedOutlets = $accounting->extractAllowedOutletIds($request);
        if (!empty($allowedOutlets)) {
            $query->whereIn('warehouse_id', $allowedOutlets);
        }

        $isSupervisor = $this->isRegisterSupervisor($user);
        $requestedUserName = trim((string)$request->input('user_name', ''));

        if ($user && !$isSupervisor) {
            // Strict cashier ownership isolation: ignore spoofable user_name query params
            $query->where('user_id', $user->id);
        } elseif ($allowRequestUserFilter && $requestedUserName !== '') {
            $query->where('user_name', $requestedUserName);
        } elseif ($user && $user->id) {
            $query->where('user_id', $user->id);
        } elseif ($requestedUserName !== '') {
            $query->where('user_name', $requestedUserName);
        }

        return $query;
    }

    public function status(Request $request)
    {
        $user = $this->resolveAuthUser($request);
        $explicitRegId = $request->input('cash_register_id') ? (int)$request->input('cash_register_id') : null;
        $warehouseId = $request->input('warehouse_id') ? (int)$request->input('warehouse_id') : null;
        $warehouse = $request->input('warehouse', $request->input('warehouse_name'));

        if ($explicitRegId) {
            $register = CashRegister::find($explicitRegId);
            if ($register) {
                $this->assertRegisterAccess($request, $user, $register);
                if (!in_array(strtolower(trim((string)$register->status)), ['open', 'opened'], true)) {
                    $register = null;
                }
            }
        } else {
            $query = CashRegister::whereIn('status', self::OPEN_STATUSES);
            $this->applyRegisterScopeFilter($query, $request, $user, true);

            if ($warehouseId && $warehouseId > 0) {
                $query->where('warehouse_id', $warehouseId);
            } elseif ($warehouse && $warehouse !== 'All') {
                $query->where('warehouse_name', $warehouse);
            }

            $register = $query->orderBy('id', 'desc')->first();
        }

        if (!$register) {
            return $this->noStoreJson([
                'status' => 'success',
                'has_open_register' => false,
                'register' => null,
            ]);
        }

        $formatted = $this->buildRegisterDetailsPayload($register, $user);

        return $this->noStoreJson([
            'status' => 'success',
            'has_open_register' => true,
            'register' => $formatted,
        ]);
    }

    public function open(Request $request)
    {
        $validated = $request->validate([
            'opening_cash' => 'required|numeric|min:0',
            'warehouse_id' => 'nullable|integer',
            'warehouse_name' => 'nullable|string|max:255',
            'register_name' => 'nullable|string|max:100',
            'opening_notes' => 'nullable|string',
            'user_id' => 'nullable|integer',
            'user_name' => 'nullable|string|max:255',
        ]);

        $user = $this->resolveAuthUser($request);
        $isManager = $this->isRegisterSupervisor($user);
        $userId = ($isManager && !empty($validated['user_id'])) ? (int)$validated['user_id'] : ($user?->id ?? ($validated['user_id'] ?? null));
        $userName = ($isManager && !empty($validated['user_name'])) ? $validated['user_name'] : ($user?->name ?? ($validated['user_name'] ?? 'Super Admin'));

        $warehouseId = !empty($validated['warehouse_id']) ? (int)$validated['warehouse_id'] : null;
        $warehouseName = trim((string)($validated['warehouse_name'] ?? ''));
        if ($warehouseId && $warehouseName === '') {
            $outlet = Outlet::find($warehouseId);
            $warehouseName = $outlet?->name ?? 'Main Branch Outlet';
        } elseif (!$warehouseId && $warehouseName !== '') {
            $outlet = Outlet::where('name', $warehouseName)->first();
            $warehouseId = $outlet?->id ?? 1;
        } elseif (!$warehouseId && $warehouseName === '') {
            $outlet = Outlet::orderBy('id')->first();
            $warehouseId = $outlet?->id ?? 1;
            $warehouseName = $outlet?->name ?? 'Main Branch Outlet';
        }

        app(PurchaseAccountingService::class)->assertOutletAccess($request, $warehouseId, $warehouseName);

        return DB::transaction(function () use ($validated, $user, $userId, $userName, $warehouseId, $warehouseName) {
            // Atomic lock prevents duplicate open shifts on concurrent double-click
            $existing = CashRegister::whereIn('status', self::OPEN_STATUSES)
                ->when($userId, fn ($q) => $q->where('user_id', $userId), fn ($q) => $q->where('user_name', $userName))
                ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId), fn ($q) => $q->where('warehouse_name', $warehouseName))
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $this->noStoreJson([
                    'status' => 'success',
                    'message' => 'An active cash register is already open for this cashier.',
                    'has_open_register' => true,
                    'register' => $this->buildRegisterDetailsPayload($existing, $user),
                ]);
            }

            $refNo = 'REG-' . date('Ymd-His') . '-' . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            $openingCash = round((float)$validated['opening_cash'], 2);

            $register = CashRegister::create([
                'reference_no' => $refNo,
                'register_name' => $validated['register_name'] ?? 'Register 01',
                'user_id' => $userId,
                'user_name' => $userName,
                'warehouse_id' => $warehouseId,
                'warehouse_name' => $warehouseName,
                'opening_cash' => $openingCash,
                'expected_cash' => $openingCash,
                'status' => 'open',
                'opened_at' => now(),
                'opening_notes' => $validated['opening_notes'] ?? null,
            ]);

            return $this->noStoreJson([
                'status' => 'success',
                'message' => 'Cash register opened successfully',
                'has_open_register' => true,
                'register' => $this->buildInitialRegisterPayload($register, $user),
            ]);
        });
    }

    public function details(Request $request, $id = null)
    {
        $user = $this->resolveAuthUser($request);

        if ($id) {
            $register = CashRegister::find($id);
            if ($register) {
                $this->assertRegisterAccess($request, $user, $register);
            }
        } else {
            $query = CashRegister::whereIn('status', self::OPEN_STATUSES);
            $this->applyRegisterScopeFilter($query, $request, $user, true);
            $register = $query->orderBy('id', 'desc')->first();
        }

        if (!$register) {
            return $this->noStoreJson([
                'status' => 'error',
                'message' => 'No active or specified cash register found.',
            ], 404);
        }

        return $this->noStoreJson([
            'status' => 'success',
            'register' => $this->buildRegisterDetailsPayload($register, $user),
        ]);
    }

    public function close(Request $request, $id = null)
    {
        $validated = $request->validate([
            'closing_cash' => 'required|numeric|min:0',
            'closing_notes' => 'nullable|string',
            'denominations' => 'nullable|array',
            'pending_offline_count' => 'nullable|integer|min:0',
            'has_pending_offline_sales' => 'nullable|boolean',
        ]);

        if ((int)($validated['pending_offline_count'] ?? 0) > 0 || !empty($validated['has_pending_offline_sales'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot close cash register while unsynced offline sales remain. Please sync all offline sales first.',
            ], 422);
        }

        $user = $this->resolveAuthUser($request);
        $telegramPayload = null;

        $response = DB::transaction(function () use ($request, $validated, $id, $user, &$telegramPayload) {
            if ($id) {
                $register = CashRegister::lockForUpdate()->find($id);
                if ($register) {
                    $this->assertRegisterAccess($request, $user, $register);
                }
            } else {
                $query = CashRegister::whereIn('status', self::OPEN_STATUSES);
                $this->applyRegisterScopeFilter($query, $request, $user, true);
                $register = $query->orderBy('id', 'desc')->lockForUpdate()->first();
            }

            if (!$register) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No active open cash register found to close.',
                ], 404);
            }

            if (!in_array(strtolower(trim((string)$register->status)), ['open', 'opened'], true)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This cash register session is already closed.',
                ], 422);
            }

            $closedAt = now();
            $register->closed_at = $closedAt;
            $payload = $this->buildRegisterDetailsPayload($register, $user, true);
            $expectedCash = (float)$payload['expected_cash'];
            $closingCash = round((float)$validated['closing_cash'], 2);
            $difference = round($closingCash - $expectedCash, 2);

            $closingNotes = $validated['closing_notes'] ?? null;
            $denominations = $validated['denominations'] ?? null;

            $register->update([
                'closing_cash' => $closingCash,
                'expected_cash' => $expectedCash,
                'cash_difference' => $difference,
                'status' => 'closed',
                'closed_at' => $closedAt,
                'closing_notes' => $closingNotes,
                'denominations' => $denominations,
            ]);

            $payload['closing_cash'] = round($closingCash, 2);
            $payload['expected_cash'] = round($expectedCash, 2);
            $payload['difference'] = round($difference, 2);
            $payload['status'] = 'Closed';
            $payload['closed_at'] = (string)$closedAt;
            $payload['closing_notes'] = (string)($closingNotes ?? '');
            $payload['notes'] = (string)($closingNotes ?? $payload['notes']);
            $payload['denominations'] = $denominations;

            $telegramPayload = $payload;

            $canViewExpected = $user ? $user->hasPermission('cash_register.view_expected') : false;
            if (!$canViewExpected) {
                $payload = $this->applyBlindCountMask($payload, false);
            }

            return $this->noStoreJson([
                'status' => 'success',
                'message' => 'Cash register closed successfully',
                'register' => $payload,
            ]);
        });

        if ($telegramPayload !== null) {
            $userName = trim((string)($user?->name ?? 'POS Cashier'));
            $userRole = trim((string)($user?->role ?? ''));
            $triggeredBy = $userRole !== '' ? "{$userName} ({$userRole})" : $userName;

            // Send Telegram summary after HTTP response is flushed so POS register close never stalls on external network I/O.
            // Guard with ignore_user_abort(true) + one-shot flag so Windows loopback socket close never kills the send mid-flight.
            $telegramDispatched = false;
            app()->terminating(function () use ($telegramPayload, $triggeredBy, &$telegramDispatched) {
                if ($telegramDispatched) {
                    return;
                }
                $telegramDispatched = true;
                if (function_exists('ignore_user_abort')) {
                    @ignore_user_abort(true);
                }
                try {
                    app(TelegramNotificationService::class)->sendRegisterNotification($telegramPayload, $triggeredBy, true);
                } catch (\Throwable $e) {
                    Log::warning('Telegram auto-notify on register close failed: ' . $e->getMessage());
                }
            });
        }

        return $response;
    }

    /**
     * Normalize payment method names to eliminate generic "Digital / Mobile"
     * and accurately show individual tender types (KBZPay, WavePay, KPay, Card, Cash, etc.)
     */
    private function normalizePaymentMethodName(string $raw, ?PurchaseAccountingService $accounting = null): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return 'Other';
        }
        $lower = strtolower($trimmed);
        if ($lower === 'cash' || ($accounting !== null && $accounting->isCashPaymentType($trimmed))) {
            return 'Cash';
        }
        if (in_array($lower, ['kbzpay', 'kbz pay', 'kbz_pay'])) return 'KBZPay';
        if (in_array($lower, ['kpay', 'k pay', 'k-pay'])) return 'KPay';
        if (in_array($lower, ['wave', 'wavepay', 'wave pay', 'wave_pay'])) return 'WavePay';
        if (in_array($lower, ['aya pay', 'ayapay'])) return 'AYA Pay';
        if (in_array($lower, ['cb pay', 'cbpay'])) return 'CB Pay';
        if (in_array($lower, ['one pay', 'onepay'])) return 'OnePay';
        if (in_array($lower, ['uab pay', 'uabpay'])) return 'UABPay';
        if (in_array($lower, ['card', 'credit card', 'pos card', 'credit_card'])) return 'Credit Card';
        if (in_array($lower, ['debit card', 'debit_card'])) return 'Debit Card';
        if (in_array($lower, ['visa'])) return 'Visa';
        if (in_array($lower, ['mastercard'])) return 'MasterCard';
        if (in_array($lower, ['bank transfer', 'bank_transfer', 'wire', 'bank'])) return 'Bank Transfer';
        if (in_array($lower, ['cheque', 'check'])) return 'Cheque';
        if (in_array($lower, ['digital', 'digital / mobile', 'mobile money', 'wallet'])) {
            return 'Mobile Wallet';
        }
        return ucwords($trimmed);
    }

    private function buildInitialRegisterPayload(CashRegister $register, ?User $user = null): array
    {
        $openedAt = (string)$register->opened_at;
        $userName = $register->user_name ?? ($user?->name ?? 'Super Admin');
        $userRole = $user?->role ?? ($user?->roleModel?->name ?? 'Lead Cashier');
        $openingCash = (float)$register->opening_cash;
        $canViewExpected = $user ? $user->hasPermission('cash_register.view_expected') : true;
        $hideExpected = !$canViewExpected;

        return [
            'id' => (int)$register->id,
            'reference_no' => $register->reference_no,
            'register_id' => $register->register_name ?? 'Register 01',
            'warehouse_id' => (int)($register->warehouse_id ?? 1),
            'warehouse_name' => $register->warehouse_name ?? 'Main Branch Outlet',
            'date' => substr($openedAt, 0, 10),
            'opened_at' => $openedAt,
            'closed_at' => '',
            'total_transactions' => 0,
            'opening_cash' => $openingCash,
            'total_sales' => 0.0,
            'cash_sales' => 0.0,
            'cheque_sales' => 0.0,
            'bank_transfer_sales' => 0.0,
            'card_sales' => 0.0,
            'digital_sales' => 0.0,
            'other_sales' => 0.0,
            'total_collections' => 0.0,
            'total_payment' => $openingCash,
            'total_refunds' => 0.0,
            'cash_refunds' => 0.0,
            'total_expenses' => 0.0,
            'cash_expenses' => 0.0,
            'digital_expenses' => 0.0,
            'expected_cash' => $hideExpected ? null : $openingCash,
            'closing_cash' => $hideExpected ? null : $openingCash,
            'difference' => $hideExpected ? null : 0.0,
            'blind_count_masked' => $hideExpected,
            'status' => 'Open',
            'primary_payment_type' => 'Cash',
            'notes' => (string)($register->opening_notes ?? ''),
            'closing_notes' => '',
            'created_by' => $userName,
            'cashier_name' => $userName,
            'user_name' => $userName,
            'user_role' => $userRole,
            'payment_breakdown' => [
                ['method' => 'Cash', 'amount' => 0.0, 'count' => 0],
            ],
            'recent_transactions' => [],
            'denominations' => null,
            'late_offline_reconciliations' => [],
            'register_transactions' => [],
        ];
    }

    public function buildRegisterDetailsPayload(CashRegister $register, ?User $user = null, bool $forInternalCalculation = false): array
    {
        $accounting = app(PurchaseAccountingService::class);
        $openedAt = $register->opened_at;
        $closedAt = $register->closed_at ?? now();

        // 1. Index-native split queries for posted Completed sales strictly associated with this register
        $hasLateOfflineCol = $accounting->schemaHasColumn('sales', 'late_offline_reconciliation');
        $saleCols = ['id', 'reference_no', 'customer_name', 'grand_total', 'paid_amount', 'due_amount', 'payment_status', 'payment_type', 'date', 'created_at'];

        $linkedSales = DB::table('sales')
            ->where('cash_register_id', $register->id)
            ->whereNotIn('status', ['Voided', 'Cancelled', 'Draft', 'Pending', 'Ordered'])
            ->when($hasLateOfflineCol, fn ($q) => $q->where(function ($sub) {
                $sub->whereNull('late_offline_reconciliation')->orWhere('late_offline_reconciliation', false);
            }))
            ->orderByDesc('id')
            ->get($saleCols);

        $unlinkedSales = DB::table('sales')
            ->whereNull('cash_register_id')
            ->where('pos_flag', true)
            ->when(
                $register->warehouse_id,
                fn ($q) => $q->where('warehouse_id', $register->warehouse_id),
                fn ($q) => $q->where('warehouse_name', $register->warehouse_name)
            )
            ->whereBetween('created_at', [$openedAt, $closedAt])
            ->when($register->user_id, fn ($q) => $q->where('user_id', $register->user_id))
            ->whereNotIn('status', ['Voided', 'Cancelled', 'Draft', 'Pending', 'Ordered'])
            ->when($hasLateOfflineCol, fn ($q) => $q->where(function ($sub) {
                $sub->whereNull('late_offline_reconciliation')->orWhere('late_offline_reconciliation', false);
            }))
            ->orderByDesc('id')
            ->get($saleCols);

        $sales = $unlinkedSales->isEmpty()
            ? $linkedSales
            : $linkedSales->concat($unlinkedSales)->unique('id')->sortByDesc('id')->values();

        $totalSales = (float)$sales->sum('grand_total');
        $txCount = $sales->count();
        $saleIds = $sales->pluck('id')->all();

        // 2. Index-native split queries for SalePayments collected directly during this register session (zero OR index-merge, zero N+1)
        $hasSpRegCol = $accounting->schemaHasColumn('sale_payments', 'cash_register_id');
        $hasSpPreservedCol = $accounting->schemaHasColumn('sale_payments', 'preserved_on_void');
        $payments = collect();
        $seenPaymentIds = [];
        $allPaymentSaleIdSet = [];

        if ($hasSpRegCol) {
            // 2a. Directly linked payments for this register (uses cash_register_id index cleanly)
            // Include closed-shift Cash legs marked preserved_on_void=1 so historical Z-Report/shift expected_cash stays balanced after cross-shift void.
            $linkedPayments = DB::table('sale_payments')
                ->join('sales', 'sale_payments.sale_id', '=', 'sales.id')
                ->where(function ($q) use ($hasSpPreservedCol) {
                    $q->whereNotIn('sales.status', ['Voided', 'Cancelled', 'Draft', 'Pending', 'Ordered']);
                    if ($hasSpPreservedCol) {
                        $q->orWhere('sale_payments.preserved_on_void', true);
                    }
                })
                ->when($hasLateOfflineCol, fn ($q) => $q->where(function ($sub) {
                    $sub->whereNull('sales.late_offline_reconciliation')->orWhere('sales.late_offline_reconciliation', false);
                }))
                ->where('sale_payments.cash_register_id', $register->id)
                ->get(['sale_payments.*']);

            foreach ($linkedPayments as $pRow) {
                $seenPaymentIds[$pRow->id] = true;
                $allPaymentSaleIdSet[(int)$pRow->sale_id] = true;
                $payments->push($pRow);
            }

            // 2b. Unlinked legacy payments on this session's sales (uses sale_id index cleanly, no OR)
            if (!empty($saleIds)) {
                foreach (array_chunk($saleIds, 400) as $idChunk) {
                    $unlinkedPq = DB::table('sale_payments')
                        ->join('sales', 'sale_payments.sale_id', '=', 'sales.id')
                        ->whereNotIn('sales.status', ['Voided', 'Cancelled', 'Draft', 'Pending', 'Ordered'])
                        ->when($hasLateOfflineCol, fn ($q) => $q->where(function ($sub) {
                            $sub->whereNull('sales.late_offline_reconciliation')->orWhere('sales.late_offline_reconciliation', false);
                        }))
                        ->whereNull('sale_payments.cash_register_id')
                        ->whereIn('sale_payments.sale_id', $idChunk)
                        ->whereBetween('sale_payments.created_at', [$openedAt, $closedAt])
                        ->when($register->user_id, fn ($q) => $q->where('sale_payments.user_id', $register->user_id))
                        ->get(['sale_payments.*']);
                    foreach ($unlinkedPq as $pRow) {
                        if (!isset($seenPaymentIds[$pRow->id])) {
                            $seenPaymentIds[$pRow->id] = true;
                            $allPaymentSaleIdSet[(int)$pRow->sale_id] = true;
                            $payments->push($pRow);
                        }
                    }
                }
            }
        } elseif (!empty($saleIds)) {
            foreach (array_chunk($saleIds, 400) as $idChunk) {
                $pq = DB::table('sale_payments')
                    ->join('sales', 'sale_payments.sale_id', '=', 'sales.id')
                    ->whereNotIn('sales.status', ['Voided', 'Cancelled', 'Draft', 'Pending', 'Ordered'])
                    ->when($hasLateOfflineCol, fn ($q) => $q->where(function ($sub) {
                        $sub->whereNull('sales.late_offline_reconciliation')->orWhere('sales.late_offline_reconciliation', false);
                    }))
                    ->whereIn('sale_payments.sale_id', $idChunk)
                    ->whereBetween('sale_payments.created_at', [$openedAt, $closedAt])
                    ->get(['sale_payments.*']);
                foreach ($pq as $pRow) {
                    $allPaymentSaleIdSet[(int)$pRow->sale_id] = true;
                    $payments->push($pRow);
                }
            }
        }

        // Lazy fallback check: only hit sale_payments for paid sales not already covered by $payments
        $missingPaymentSaleIds = [];
        foreach ($sales as $s) {
            if (!isset($allPaymentSaleIdSet[(int)$s->id]) && (float)$s->paid_amount > 0) {
                $missingPaymentSaleIds[] = (int)$s->id;
            }
        }
        if (!empty($missingPaymentSaleIds)) {
            foreach (array_chunk($missingPaymentSaleIds, 400) as $idChunk) {
                foreach (DB::table('sale_payments')->whereIn('sale_id', $idChunk)->distinct()->pluck('sale_id') as $psId) {
                    $allPaymentSaleIdSet[(int)$psId] = true;
                }
            }
        }

        $tenderTotals = [];
        $tenderCounts = [];

        foreach ($payments as $p) {
            $rawMethod = (string)($p->payment_type ?? 'Cash');
            $methodName = $this->normalizePaymentMethodName($rawMethod, $accounting);
            $netAmount = max(0.0, (float)$p->amount);

            $tenderTotals[$methodName] = ($tenderTotals[$methodName] ?? 0.0) + $netAmount;
            $tenderCounts[$methodName] = ($tenderCounts[$methodName] ?? 0) + 1;
        }

        // Include any sales in this session that had no sale_payments records at all (O(1) hash check)
        foreach ($sales as $s) {
            if (isset($allPaymentSaleIdSet[(int)$s->id])) {
                continue;
            }
            $rawMethod = (string)($s->payment_type ?? 'Cash');
            $methodName = $this->normalizePaymentMethodName($rawMethod, $accounting);
            $paid = (float)$s->paid_amount;
            if ($paid > 0) {
                $tenderTotals[$methodName] = ($tenderTotals[$methodName] ?? 0.0) + $paid;
                $tenderCounts[$methodName] = ($tenderCounts[$methodName] ?? 0) + 1;
            }
        }

        // Categorize tenders for backward compatibility with root scalar fields
        $cashSales = (float)($tenderTotals['Cash'] ?? 0.0);
        $chequeSales = (float)($tenderTotals['Cheque'] ?? 0.0);
        $bankTransferSales = (float)($tenderTotals['Bank Transfer'] ?? 0.0);
        $cardSales = 0.0;
        $digitalSales = 0.0;
        $otherSales = 0.0;

        foreach ($tenderTotals as $m => $amt) {
            if ($m === 'Cash' || $m === 'Cheque' || $m === 'Bank Transfer') {
                continue;
            }
            $mLower = strtolower($m);
            if (str_contains($mLower, 'card') || in_array($mLower, ['visa', 'mastercard'])) {
                $cardSales += $amt;
            } elseif (in_array($m, ['KBZPay', 'KPay', 'WavePay', 'AYA Pay', 'CB Pay', 'OnePay', 'UABPay', 'Mobile Wallet']) || str_contains($mLower, 'pay') || str_contains($mLower, 'wallet')) {
                $digitalSales += $amt;
            } else {
                $otherSales += $amt;
            }
        }

        // 3. Index-native split queries for Completed refunds/returns (strictly register-isolated, zero cross-register double counting)
        $hasSrRegCol = $accounting->schemaHasColumn('sale_returns', 'cash_register_id');
        $hasSrSplitCol = $accounting->schemaHasColumn('sale_returns', 'has_register_split');
        $retCols = ['id', 'cash_register_id', 'grand_total', 'paid_amount', 'refund_tender', 'payment_type', 'payments_payload'];
        $returnsById = [];

        if ($hasSrRegCol) {
            foreach (DB::table('sale_returns')->where('status', 'Completed')->where('cash_register_id', $register->id)->get($retCols) as $r) {
                $returnsById[(int)$r->id] = $r;
            }
            if ($hasSrSplitCol) {
                foreach (DB::table('sale_returns')->where('status', 'Completed')->where('has_register_split', true)->get($retCols) as $r) {
                    $returnsById[(int)$r->id] = $r;
                }
            } else {
                foreach (DB::table('sale_returns')->where('status', 'Completed')->where('payments_payload', 'like', '%"cash_register_id":' . $register->id . '%')->get($retCols) as $r) {
                    $returnsById[(int)$r->id] = $r;
                }
            }
            $unlinkedReturns = DB::table('sale_returns')
                ->where('status', 'Completed')
                ->whereNull('cash_register_id')
                ->when(
                    $register->warehouse_id,
                    fn ($q) => $q->where('warehouse_id', $register->warehouse_id),
                    fn ($q) => $q->where('warehouse_name', $register->warehouse_name)
                )
                ->whereBetween('created_at', [$openedAt, $closedAt])
                ->when($register->user_id, fn ($q) => $q->where('user_id', $register->user_id))
                ->get($retCols);
            foreach ($unlinkedReturns as $r) {
                $returnsById[(int)$r->id] = $r;
            }
        } else {
            $unlinkedReturns = DB::table('sale_returns')
                ->where('status', 'Completed')
                ->when(
                    $register->warehouse_id,
                    fn ($q) => $q->where('warehouse_id', $register->warehouse_id),
                    fn ($q) => $q->where('warehouse_name', $register->warehouse_name)
                )
                ->whereBetween('created_at', [$openedAt, $closedAt])
                ->when($register->user_id, fn ($q) => $q->where('user_id', $register->user_id))
                ->get($retCols);
            foreach ($unlinkedReturns as $r) {
                $returnsById[(int)$r->id] = $r;
            }
        }

        $totalRefunds = 0.0;
        $cashRefunds = 0.0;
        foreach ($returnsById as $r) {
            $retTotal = (float)($r->grand_total ?? 0);
            $payloadLines = !empty($r->payments_payload) ? json_decode((string)$r->payments_payload, true) : null;
            if (is_array($payloadLines) && !empty($payloadLines)) {
                $matchedLegTotal = 0.0;
                $matchedCash = 0.0;
                $belongsToThisReg = false;
                $headerMatchesReg = !empty($r->cash_register_id) && (int)$r->cash_register_id === (int)$register->id;
                $headerIsNull = empty($r->cash_register_id);

                foreach ($payloadLines as $line) {
                    if (!is_array($line)) continue;
                    $hasExplicitLegReg = isset($line['cash_register_id']) && $line['cash_register_id'] !== '' && $line['cash_register_id'] !== null;
                    $legRegId = $hasExplicitLegReg
                        ? (int)$line['cash_register_id']
                        : ($headerMatchesReg ? (int)$register->id : ($headerIsNull ? null : (int)$r->cash_register_id));

                    if ($legRegId !== null && $legRegId !== (int)$register->id) {
                        continue;
                    }
                    if ($legRegId === null && !$headerIsNull) {
                        continue;
                    }
                    if ($legRegId === null && $hasSrSplitCol && !empty($r->payments_payload) && str_contains((string)$r->payments_payload, '"cash_register_id"')) {
                        continue;
                    }

                    $belongsToThisReg = true;
                    $legAmt = max(0.0, (float)($line['amount'] ?? 0));
                    $matchedLegTotal += $legAmt;
                    $legType = (string)($line['payment_type'] ?? '');
                    if ($accounting->isCashPaymentType($legType)) {
                        $matchedCash += $legAmt;
                    }
                }

                if ($belongsToThisReg) {
                    $totalRefunds += $matchedLegTotal;
                    $cashRefunds += $matchedCash;
                }
            } else {
                if (!empty($r->cash_register_id) && (int)$r->cash_register_id !== (int)$register->id) {
                    continue;
                }
                $tender = (string)($r->refund_tender ?? $r->payment_type ?? 'Cash');
                $paidOut = max(0.0, (float)($r->paid_amount ?? 0));
                // Only count actual disbursed refund payouts (exclude 100% AR credit offsets with paid_amount == 0)
                $totalRefunds += $paidOut;
                if ($paidOut > 0 && $accounting->isCashPaymentType($tender)) {
                    $cashRefunds += $paidOut;
                }
            }
        }

        // 4. Index-native split queries for paid expenses (eliminates 1,000ms+ OR ref_or_null full table scan)
        $hasExpRegCol = $accounting->schemaHasColumn('expenses', 'cash_register_id');
        $hasEpRegCol = $accounting->schemaHasColumn('expense_payments', 'cash_register_id');
        $hasExpStatusCol = $accounting->schemaHasColumn('expenses', 'status');
        $hasExpPayStatusCol = $accounting->schemaHasColumn('expenses', 'payment_status');
        $applyActiveExpenseFilter = function ($q) use ($hasExpStatusCol, $hasExpPayStatusCol) {
            if ($hasExpStatusCol) {
                $q->where(fn ($s) => $s->whereNull('expenses.status')->orWhereNotIn('expenses.status', ['Voided', 'Draft', 'Pending', 'Cancelled']));
            }
            if ($hasExpPayStatusCol) {
                $q->where(fn ($s) => $s->whereNull('expenses.payment_status')->orWhereNotIn('expenses.payment_status', ['Voided', 'Cancelled']));
            }
        };
        $expensePaymentRows = collect();
        $seenEpIds = [];

        if ($hasEpRegCol) {
            $linkedEps = DB::table('expense_payments')
                ->join('expenses', 'expense_payments.expense_id', '=', 'expenses.id')
                ->where('expense_payments.cash_register_id', $register->id)
                ->tap($applyActiveExpenseFilter)
                ->get(['expense_payments.id', 'expense_payments.amount', 'expense_payments.payment_type']);
            foreach ($linkedEps as $ep) {
                $seenEpIds[(int)$ep->id] = true;
                $expensePaymentRows->push($ep);
            }

            if ($hasExpRegCol) {
                $expLinkedEps = DB::table('expense_payments')
                    ->join('expenses', 'expense_payments.expense_id', '=', 'expenses.id')
                    ->whereNull('expense_payments.cash_register_id')
                    ->where('expenses.cash_register_id', $register->id)
                    ->tap($applyActiveExpenseFilter)
                    ->get(['expense_payments.id', 'expense_payments.amount', 'expense_payments.payment_type']);
                foreach ($expLinkedEps as $ep) {
                    if (!isset($seenEpIds[(int)$ep->id])) {
                        $seenEpIds[(int)$ep->id] = true;
                        $expensePaymentRows->push($ep);
                    }
                }
            }

            $windowEps = DB::table('expense_payments')
                ->join('expenses', 'expense_payments.expense_id', '=', 'expenses.id')
                ->whereBetween('expense_payments.created_at', [$openedAt, $closedAt])
                ->whereNull('expense_payments.cash_register_id')
                ->when($hasExpRegCol, fn ($q) => $q->whereNull('expenses.cash_register_id'))
                ->when(
                    $register->warehouse_id,
                    fn ($q) => $q->where('expenses.warehouse_id', $register->warehouse_id),
                    fn ($q) => $q->where('expenses.warehouse_name', $register->warehouse_name)
                )
                ->when($register->user_id, fn ($q) => $q->where('expense_payments.user_id', $register->user_id))
                ->tap($applyActiveExpenseFilter)
                ->get(['expense_payments.id', 'expense_payments.amount', 'expense_payments.payment_type']);
            foreach ($windowEps as $ep) {
                if (!isset($seenEpIds[(int)$ep->id])) {
                    $seenEpIds[(int)$ep->id] = true;
                    $expensePaymentRows->push($ep);
                }
            }
        } else {
            $expensePaymentRows = DB::table('expense_payments')
                ->join('expenses', 'expense_payments.expense_id', '=', 'expenses.id')
                ->whereBetween('expense_payments.created_at', [$openedAt, $closedAt])
                ->when(
                    $register->warehouse_id,
                    fn ($q) => $q->where('expenses.warehouse_id', $register->warehouse_id),
                    fn ($q) => $q->where('expenses.warehouse_name', $register->warehouse_name)
                )
                ->when($register->user_id, fn ($q) => $q->where('expense_payments.user_id', $register->user_id))
                ->tap($applyActiveExpenseFilter)
                ->get(['expense_payments.id', 'expense_payments.amount', 'expense_payments.payment_type']);
        }

        $totalExpenses = 0.0;
        $cashExpenses = 0.0;
        $digitalExpenses = 0.0;
        foreach ($expensePaymentRows as $ep) {
            $amt = max(0.0, (float)($ep->amount ?? 0));
            $totalExpenses += $amt;
            $pMethod = (string)($ep->payment_type ?? 'Cash');
            if ($accounting->isCashPaymentType($pMethod)) {
                $cashExpenses += $amt;
            } else {
                $digitalExpenses += $amt;
            }
        }

        // Legacy expenses without expense_payments rows (split linked vs unlinked for index performance)
        $legacyExpRows = [];
        if ($hasExpRegCol) {
            foreach (
                DB::table('expenses')
                    ->where('cash_register_id', $register->id)
                    ->where('paid_amount', '>', 0)
                    ->whereIn('payment_status', ['Paid', 'Partial'])
                    ->when($hasExpStatusCol, fn ($q) => $q->where(fn ($s) => $s->whereNull('status')->orWhereNotIn('status', ['Voided', 'Draft', 'Pending', 'Cancelled'])))
                    ->whereNotExists(function ($q) {
                        $q->select(DB::raw(1))->from('expense_payments')->whereColumn('expense_payments.expense_id', 'expenses.id');
                    })
                    ->get(['id', 'paid_amount', 'payment_method']) as $exp
            ) {
                $legacyExpRows[(int)$exp->id] = $exp;
            }
        }
        foreach (
            DB::table('expenses')
                ->when($hasExpRegCol, fn ($q) => $q->whereNull('cash_register_id'))
                ->when(
                    $register->warehouse_id,
                    fn ($q) => $q->where('warehouse_id', $register->warehouse_id),
                    fn ($q) => $q->where('warehouse_name', $register->warehouse_name)
                )
                ->whereBetween('created_at', [$openedAt, $closedAt])
                ->when($register->user_id, fn ($q) => $q->where('user_id', $register->user_id))
                ->where('paid_amount', '>', 0)
                ->whereIn('payment_status', ['Paid', 'Partial'])
                ->when($hasExpStatusCol, fn ($q) => $q->where(fn ($s) => $s->whereNull('status')->orWhereNotIn('status', ['Voided', 'Draft', 'Pending', 'Cancelled'])))
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))->from('expense_payments')->whereColumn('expense_payments.expense_id', 'expenses.id');
                })
                ->get(['id', 'paid_amount', 'payment_method']) as $exp
        ) {
            $legacyExpRows[(int)$exp->id] = $exp;
        }
        foreach ($legacyExpRows as $exp) {
            $paidAmt = max(0.0, (float)($exp->paid_amount ?? 0));
            $totalExpenses += $paidAmt;
            $pMethod = (string)($exp->payment_method ?? 'Cash');
            if ($accounting->isCashPaymentType($pMethod)) {
                $cashExpenses += $paidAmt;
            } else {
                $digitalExpenses += $paidAmt;
            }
        }

        // 5. Query cross-shift void_refund drawer transactions (Safe Drop / Float In module decommissioned)
        $registerTxList = DB::table('cash_register_transactions')
            ->where('cash_register_id', $register->id)
            ->where('type', 'void_refund')
            ->orderBy('id', 'desc')
            ->get();

        foreach ($registerTxList as $rtx) {
            $amt = (float)($rtx->amount ?? 0);
            $cashRefunds += $amt;
            $totalRefunds += $amt;
        }

        // 5b. Query linked Cash Purchases Paid (outflow) & Cash Purchase Return Refunds (inflow) on this register
        $purchaseCashFlow = $accounting->summarizeRegisterPurchaseCashFlow((int)$register->id);
        $cashPurchasesPaid = $purchaseCashFlow['cash_purchases_paid'];
        $cashPurchaseRefunds = $purchaseCashFlow['cash_purchase_refunds'];

        $openingCash = (float)$register->opening_cash;
        // Accurate GAAP/IFRS Till Reconciliation Formula (Safe Drop / Float In decommissioned):
        // Expected Cash = Opening Cash + Net Cash Sales + Cash Purchase Refunds - Cash Refunds - Cash Expenses - Cash Purchases Paid
        $isClosedReg = !in_array(strtolower(trim((string)$register->status)), ['open', 'opened'], true);
        $recomputedExpected = round($openingCash + $cashSales + $cashPurchaseRefunds - $cashRefunds - $cashExpenses - $cashPurchasesPaid, 2);
        // Closed shift expected_cash stays frozen at closing snapshot (prevents retroactive mutation)
        $expectedCash = ($isClosedReg && $register->expected_cash !== null)
            ? (float)$register->expected_cash
            : $recomputedExpected;
        $closingCash = $register->closing_cash !== null ? (float)$register->closing_cash : $expectedCash;
        $difference = $register->cash_difference !== null ? (float)$register->cash_difference : ($closingCash - $expectedCash);

        $hasLorResolutionCols = $accounting->schemaHasTable('late_offline_reconciliations')
            && $accounting->schemaHasColumn('late_offline_reconciliations', 'resolution_action');
        $lorCols = ['id', 'sale_reference_no', 'sale_grand_total', 'cash_amount', 'non_cash_amount', 'sale_date', 'synced_at', 'reason', 'status', 'notes'];
        if ($hasLorResolutionCols) {
            $lorCols = array_merge($lorCols, ['resolution_action', 'resolved_by_name', 'resolved_at']);
        }
        $lateOfflineRows = $accounting->schemaHasTable('late_offline_reconciliations')
            ? DB::table('late_offline_reconciliations')
                ->where(function ($q) use ($register) {
                    $q->where('original_cash_register_id', $register->id)
                      ->orWhere('syncing_open_register_id', $register->id);
                })
                ->orderByDesc('id')
                ->get($lorCols)
            : collect();

        // ACC-04 & BUG-014: True Blind Cash Reconciliation — mask expected_cash & cash-flow scalars
        // on BOTH open and closed shifts whenever caller lacks cash_register.view_expected.
        $canViewExpected = $forInternalCalculation || ($user ? $user->hasPermission('cash_register.view_expected') : false);
        $hideExpected = !$canViewExpected;

        $paymentBreakdown = [];
        // Cash is always listed first (masked during blind open shift)
        $paymentBreakdown[] = [
            'method' => 'Cash',
            'amount' => $hideExpected ? null : round($cashSales, 2),
            'count' => (int)($tenderCounts['Cash'] ?? 0),
        ];

        // Add every other tender that has recorded sales
        foreach ($tenderTotals as $m => $amt) {
            if ($m === 'Cash') continue;
            $cnt = (int)($tenderCounts[$m] ?? 0);
            if ($amt > 0 || $cnt > 0) {
                $paymentBreakdown[] = [
                    'method' => $m,
                    'amount' => round($amt, 2),
                    'count' => $cnt,
                ];
            }
        }

        $totalCollections = round(array_sum($tenderTotals), 2);
        // Ultimate POS Standard: Total Payment in Register Summary is Gross Inflow (Cash In Hand + Total Collections)
        $totalPayment = round($openingCash + $totalCollections, 2);

        return [
            'id' => (int)$register->id,
            'reference_no' => $register->reference_no,
            'register_id' => $register->register_name ?? 'Register 01',
            'warehouse_id' => (int)($register->warehouse_id ?? 1),
            'warehouse_name' => $register->warehouse_name ?? 'Main Branch Outlet',
            'date' => substr((string)$openedAt, 0, 10),
            'opened_at' => (string)$openedAt,
            'closed_at' => $register->closed_at ? (string)$register->closed_at : '',
            'total_transactions' => $txCount,
            'opening_cash' => $openingCash,
            'total_sales' => round($totalSales, 2),
            'cash_sales' => $hideExpected ? null : round($cashSales, 2),
            'cheque_sales' => round($chequeSales, 2),
            'bank_transfer_sales' => round($bankTransferSales, 2),
            'card_sales' => round($cardSales, 2),
            'digital_sales' => round($digitalSales, 2),
            'other_sales' => round($otherSales, 2),
            'total_collections' => $hideExpected ? null : $totalCollections,
            'total_payment' => $hideExpected ? null : $totalPayment,
            'total_refunds' => $hideExpected ? null : round($totalRefunds, 2),
            'cash_refunds' => $hideExpected ? null : round($cashRefunds, 2),
            'cash_purchases_paid' => $hideExpected ? null : round($cashPurchasesPaid, 2),
            'cash_purchase_refunds' => $hideExpected ? null : round($cashPurchaseRefunds, 2),
            'total_expenses' => $hideExpected ? null : round($totalExpenses, 2),
            'cash_expenses' => $hideExpected ? null : round($cashExpenses, 2),
            'digital_expenses' => round($digitalExpenses, 2),
            'expected_cash' => $hideExpected ? null : round($expectedCash, 2),
            'closing_cash' => ($hideExpected && !$isClosedReg) ? null : round($closingCash, 2),
            'difference' => $hideExpected ? null : round($difference, 2),
            'blind_count_masked' => $hideExpected,
            'status' => ucfirst($register->status),
            'primary_payment_type' => 'Cash',
            'notes' => (string)($register->opening_notes ?? $register->closing_notes ?? ''),
            'closing_notes' => (string)($register->closing_notes ?? ''),
            'created_by' => $register->user_name ?? 'Super Admin',
            'cashier_name' => $register->user_name ?? 'Super Admin',
            'user_name' => $register->user_name ?? 'Super Admin',
            'user_role' => $user?->roleModel?->name ?? ($user?->role ?? 'Cashier'),
            'payment_breakdown' => $paymentBreakdown,
            'recent_transactions' => $sales->take(20)->values(),
            'denominations' => $register->denominations,
            'late_offline_reconciliations' => $lateOfflineRows->map(fn ($r) => [
                'id' => (int)$r->id,
                'sale_reference_no' => (string)$r->sale_reference_no,
                'sale_grand_total' => (float)$r->sale_grand_total,
                'cash_amount' => (float)$r->cash_amount,
                'non_cash_amount' => (float)$r->non_cash_amount,
                'sale_date' => (string)$r->sale_date,
                'synced_at' => (string)$r->synced_at,
                'reason' => (string)$r->reason,
                'status' => (string)$r->status,
                'resolution_action' => $r->resolution_action ?? null,
                'resolved_by_name' => $r->resolved_by_name ?? null,
                'resolved_at' => isset($r->resolved_at) && $r->resolved_at ? (string)$r->resolved_at : null,
                'notes' => (string)($r->notes ?? ''),
            ])->values(),
            'register_transactions' => $registerTxList->map(function ($rtx) {
                return [
                    'id' => (int)$rtx->id,
                    'type' => $rtx->type,
                    'amount' => (float)$rtx->amount,
                    'reason' => $rtx->reason ?? '',
                    'authorized_by' => $rtx->authorized_by ?? '',
                    'created_at' => (string)$rtx->created_at,
                ];
            })->values(),
        ];
    }

    /**
     * ACC-04 Blind Cash Count masking: redact expected_cash AND all cash-flow scalars
     * that can reconstruct expected_cash on endpoints where caller lacks cash_register.view_expected.
     */
    private function applyBlindCountMask(array $payload, bool $maskClosingCash = true): array
    {
        $maskedFields = [
            'cash_sales',
            'total_collections',
            'total_payment',
            'total_refunds',
            'cash_refunds',
            'cash_purchases_paid',
            'cash_purchase_refunds',
            'total_expenses',
            'cash_expenses',
            'expected_cash',
            'difference',
        ];
        if ($maskClosingCash) {
            $maskedFields[] = 'closing_cash';
        }
        foreach ($maskedFields as $field) {
            if (array_key_exists($field, $payload)) {
                $payload[$field] = null;
            }
        }
        if (isset($payload['payment_breakdown']) && is_array($payload['payment_breakdown'])) {
            foreach ($payload['payment_breakdown'] as &$pb) {
                if (is_array($pb) && strcasecmp(trim((string)($pb['method'] ?? '')), 'Cash') === 0) {
                    $pb['amount'] = null;
                }
            }
            unset($pb);
        }
        $payload['blind_count_masked'] = true;
        return $payload;
    }

    /**
     * List Late-Offline Reconciliation audit records (BUG-007 / C-03).
     */
    public function listLateReconciliations(Request $request)
    {
        $accounting = app(\App\Services\PurchaseAccountingService::class);
        if (!$accounting->schemaHasTable('late_offline_reconciliations')) {
            return response()->json(['status' => 'success', 'data' => []]);
        }

        $allowedOutlets = $accounting->extractAllowedOutletIds($request);
        $query = \App\Models\LateOfflineReconciliation::query()->orderByDesc('id');
        if ($allowedOutlets !== null) {
            if (empty($allowedOutlets)) {
                return response()->json(['status' => 'success', 'data' => []]);
            }
            $query->whereIn('warehouse_id', $allowedOutlets);
        }
        if ($request->filled('status') && strtolower((string)$request->input('status')) !== 'all') {
            $query->where('status', trim((string)$request->input('status')));
        }
        if ($request->filled('warehouse_id') && (int)$request->input('warehouse_id') > 0) {
            $query->where('warehouse_id', (int)$request->input('warehouse_id'));
        }
        if ($request->filled('register_id') && (int)$request->input('register_id') > 0) {
            $regId = (int)$request->input('register_id');
            $query->where(function ($q) use ($regId) {
                $q->where('original_cash_register_id', $regId)
                  ->orWhere('syncing_open_register_id', $regId);
            });
        }

        $rows = $query->limit(200)->get();

        return response()->json([
            'status' => 'success',
            'data' => $rows,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    /**
     * Resolve / settle a pending_review LateOfflineReconciliation audit record (BUG-007 / C-03).
     */
    public function resolveLateReconciliation(Request $request, $id)
    {
        $validated = $request->validate([
            'resolution_action' => 'required|string|in:acknowledged,deposited_to_safe,adjusted_in_open_shift,voided_sale',
            'notes' => 'nullable|string|max:1000',
        ]);

        $accounting = app(\App\Services\PurchaseAccountingService::class);
        if (!$accounting->schemaHasTable('late_offline_reconciliations')) {
            return response()->json(['status' => 'error', 'message' => 'Late offline reconciliations table not available.'], 404);
        }

        $authUser = User::resolveFromRequest($request) ?? $request->user() ?? auth()->user();

        DB::beginTransaction();
        try {
            $record = \App\Models\LateOfflineReconciliation::lockForUpdate()->find($id);
            if (!$record) {
                DB::rollBack();
                return response()->json(['status' => 'error', 'message' => 'Late offline reconciliation record not found.'], 404);
            }

            $accounting->assertOutletAccess($request, $record->warehouse_id, $record->warehouse_name);

            if (strtolower((string)$record->status) === 'reconciled') {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'This late offline reconciliation record has already been settled.',
                ], 422);
            }

            $resolverName = $authUser?->name ?: 'Manager';
            $resolutionNote = trim((string)($validated['notes'] ?? ''));
            $combinedNotes = trim((string)($record->notes ?? ''));
            if ($resolutionNote !== '') {
                $combinedNotes = $combinedNotes !== ''
                    ? ($combinedNotes . ' | Resolution (' . $validated['resolution_action'] . ' by ' . $resolverName . '): ' . $resolutionNote)
                    : ('Resolution (' . $validated['resolution_action'] . ' by ' . $resolverName . '): ' . $resolutionNote);
            }

            $updateData = [
                'status' => 'reconciled',
                'notes' => $combinedNotes,
            ];
            if ($accounting->schemaHasColumn('late_offline_reconciliations', 'resolution_action')) {
                $updateData['resolution_action'] = $validated['resolution_action'];
                $updateData['resolved_by'] = $authUser?->id;
                $updateData['resolved_by_name'] = $resolverName;
                $updateData['resolved_at'] = now();
            }

            $record->update($updateData);
            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Late offline reconciliation settled successfully.',
                'data' => $record->fresh(),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }
}
