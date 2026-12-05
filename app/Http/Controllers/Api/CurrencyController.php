<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesMasterList;
use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CurrencyController extends Controller
{
    use PaginatesMasterList;
    use ValidatesUniqueMasterName;

    private const ALLOWED_CURSOR_SORTS = [
        'id',
        'name',
        'code',
        'symbol',
        'rate',
        'is_default',
        'status',
        'created_at',
    ];

    public function index(Request $request)
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';

        if ($request->boolean('compact')) {
            $compactQuery = Currency::query()
                ->select(['id', 'name', 'code', 'symbol', 'rate', 'is_default', 'status']);
            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $compactQuery->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            }
            if ($request->filled('status') && strtolower((string) $request->input('status')) !== 'all') {
                $compactQuery->where('status', $request->input('status'));
            }

            return response()->json([
                'status' => 'success',
                'data' => $compactQuery->orderBy('id', 'desc')->get(),
            ])->header('Cache-Control', $noStoreHeader);
        }

        $isAll = $request->boolean('all') || $request->input('per_page') === 'all';
        $wantsPagination = !$isAll && ($request->has('per_page') || $request->has('page') || $request->has('cursor'));

        if ($wantsPagination) {
            $sortBy = (string) $request->input('sort_by', 'id');
            if ($sortBy === 'default') {
                $sortBy = 'is_default';
            }
            if (!in_array($sortBy, self::ALLOWED_CURSOR_SORTS, true)) {
                $sortBy = 'id';
            }
            $defaultOrder = in_array($sortBy, ['id', 'is_default', 'created_at'], true) ? 'desc' : 'asc';
            $sortOrder = strtolower((string) $request->input('sort_order', $defaultOrder)) === 'desc' ? 'desc' : 'asc';

            $applyFilters = static function ($query) use ($request): void {
                if ($request->filled('search')) {
                    $search = trim((string) $request->input('search'));
                    $query->where(function ($q) use ($search) {
                        $q->where('cur.name', 'like', "%{$search}%")
                            ->orWhere('cur.code', 'like', "%{$search}%")
                            ->orWhere('cur.symbol', 'like', "%{$search}%");
                    });
                }
                if ($request->filled('status') && strtolower((string) $request->input('status')) !== 'all') {
                    $query->where('cur.status', $request->input('status'));
                }
                if ($request->filled('type') && strtolower((string) $request->input('type')) !== 'all') {
                    $typeNorm = strtolower(trim((string) $request->input('type')));
                    if ($typeNorm === 'default') {
                        $query->where('cur.is_default', 1);
                    } elseif ($typeNorm === 'secondary') {
                        $query->where('cur.is_default', 0);
                    }
                }
            };

            $baseQueryFactory = static function (bool $withSelect) {
                $q = DB::table('currencies as cur');
                return $withSelect
                    ? $q->select([
                        'cur.id',
                        'cur.name',
                        'cur.code',
                        'cur.symbol',
                        'cur.rate',
                        'cur.is_default',
                        'cur.status',
                        'cur.created_at',
                        'cur.updated_at',
                    ])
                    : $q;
            };

            $result = $this->executeMasterListPagination(
                $request,
                $baseQueryFactory,
                $applyFilters,
                'cur',
                $sortBy,
                $sortOrder,
                self::ALLOWED_CURSOR_SORTS,
                50,
                200,
                ['id', 'is_default'],
                ['rate']
            );

            $formatted = $result['rows']->map(static fn ($row) => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'code' => $row->code,
                'symbol' => $row->symbol,
                'rate' => (float) ($row->rate ?? 1.0),
                'is_default' => (bool) $row->is_default,
                'status' => $row->status ?? 'Active',
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])->all();

            $summaryRow = DB::table('currencies')
                ->selectRaw("
                    COUNT(*) as total_currencies,
                    SUM(CASE WHEN LOWER(COALESCE(status, 'active')) = 'active' THEN 1 ELSE 0 END) as active_currencies,
                    MAX(CASE WHEN is_default = 1 THEN code ELSE NULL END) as default_code
                ")
                ->first();

            return response()->json([
                'status' => 'success',
                'summary' => [
                    'total_currencies' => (int) ($summaryRow->total_currencies ?? 0),
                    'active_currencies' => (int) ($summaryRow->active_currencies ?? 0),
                    'default_currency_code' => $summaryRow->default_code,
                ],
                'data' => $formatted,
                'total' => $result['total'],
                'pagination' => $result['pagination'],
            ])->header('Cache-Control', $noStoreHeader);
        }

        $currencies = Currency::orderBy('id', 'desc')->get();
        return response()->json(['status' => 'success', 'data' => $currencies])
            ->header('Cache-Control', $noStoreHeader);
    }

    private function syncDefaultCurrencySettings(Currency $currency): void
    {
        Setting::set('default_currency', $currency->code);
        Setting::set('currency_symbol', $currency->symbol);
        // Preserve owner-configured currency_position (only initialize default if unset — BUG-017)
        if (Setting::where('key', 'currency_position')->doesntExist()) {
            Setting::set('currency_position', 'Suffix');
        }
        try {
            app(\App\Services\TelegramNotificationService::class)->clearCaches();
        } catch (\Throwable $e) {
            // Best-effort cache invalidation
        }
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'code' => 'required|string|max:10',
            'symbol' => 'required|string|max:10',
            'rate' => 'nullable|numeric|min:0',
            'is_default' => 'nullable|boolean',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        $validated['name'] = $this->normalizeMasterName($validated['name']);
        $validated['code'] = strtoupper(trim($validated['code']));
        $validated['symbol'] = trim($validated['symbol']);

        $dupName = $this->ensureUniqueMasterName('currencies', $validated['name'], 'Currency');
        if ($dupName) {
            return $dupName;
        }

        if (DB::table('currencies')->whereRaw('LOWER(TRIM(code)) = ?', [strtolower($validated['code'])])->exists()) {
            return response()->json([
                'status' => 'error',
                'code' => 'DUPLICATE_CODE',
                'message' => "Currency code '{$validated['code']}' already exists. Duplicate codes are not allowed.",
                'errors' => ['code' => ["Currency code '{$validated['code']}' already exists."]],
            ], 422);
        }

        if (empty($validated['status'])) {
            $validated['status'] = 'Active';
        }
        $validated['rate'] = isset($validated['rate']) ? (float)$validated['rate'] : 1.0;

        $currency = Currency::create($validated);
        if ($currency->is_default) {
            Currency::where('id', '!=', $currency->id)->update(['is_default' => false]);
            $this->syncDefaultCurrencySettings($currency);
        }

        return response()->json(['status' => 'success', 'message' => 'Currency created', 'data' => $currency], 201);
    }

    public function update(Request $request, $id)
    {
        $currency = Currency::find($id);
        if (!$currency) {
            return response()->json(['status' => 'error', 'message' => 'Currency not found'], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:100',
            'code' => 'sometimes|required|string|max:10',
            'symbol' => 'sometimes|required|string|max:10',
            'rate' => 'nullable|numeric|min:0',
            'is_default' => 'nullable|boolean',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        if (isset($validated['name'])) {
            $validated['name'] = $this->normalizeMasterName($validated['name']);
            $dupName = $this->ensureUniqueMasterName('currencies', $validated['name'], 'Currency', (int) $currency->id);
            if ($dupName) {
                return $dupName;
            }
        }

        if (isset($validated['code'])) {
            $validated['code'] = strtoupper(trim($validated['code']));
            $dupCode = DB::table('currencies')
                ->where('id', '!=', (int) $currency->id)
                ->whereRaw('LOWER(TRIM(code)) = ?', [strtolower($validated['code'])])
                ->exists();
            if ($dupCode) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'DUPLICATE_CODE',
                    'message' => "Currency code '{$validated['code']}' already exists. Duplicate codes are not allowed.",
                    'errors' => ['code' => ["Currency code '{$validated['code']}' already exists."]],
                ], 422);
            }
        }

        if (isset($validated['symbol'])) {
            $validated['symbol'] = trim($validated['symbol']);
        }

        if (array_key_exists('rate', $validated) && $validated['rate'] === null) {
            $validated['rate'] = 1.0;
        }

        $currency->update($validated);
        if (isset($validated['is_default']) && $validated['is_default']) {
            Currency::where('id', '!=', $currency->id)->update(['is_default' => false]);
            $this->syncDefaultCurrencySettings($currency);
        }

        return response()->json(['status' => 'success', 'message' => 'Currency updated', 'data' => $currency]);
    }

    public function setDefault($id)
    {
        $currency = Currency::find($id);
        if (!$currency) {
            return response()->json(['status' => 'error', 'message' => 'Currency not found'], 404);
        }

        Currency::where('id', '!=', $currency->id)->update(['is_default' => false]);
        $currency->update(['is_default' => true, 'status' => 'Active']);

        $this->syncDefaultCurrencySettings($currency);

        return response()->json([
            'status' => 'success',
            'message' => "{$currency->name} ({$currency->symbol}) is now the default system currency",
            'data' => $currency,
        ]);
    }

    public function destroy($id)
    {
        $currency = Currency::find($id);
        if (!$currency) {
            return response()->json(['status' => 'error', 'message' => 'Currency not found'], 404);
        }
        if ($currency->is_default) {
            return response()->json([
                'status' => 'error',
                'message' => 'Default system currency cannot be deleted. Please set another currency as default first.',
            ], 422);
        }
        $currency->delete();
        return response()->json(['status' => 'success', 'message' => 'Currency deleted']);
    }
}
