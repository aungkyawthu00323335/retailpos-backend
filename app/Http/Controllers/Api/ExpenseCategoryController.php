<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\PaginatesMasterList;
use App\Http\Controllers\Concerns\ValidatesUniqueMasterName;
use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExpenseCategoryController extends Controller
{
    use PaginatesMasterList;
    use ValidatesUniqueMasterName;

    private const SYSTEM_CATEGORIES = ['transfer shipping'];

    private const ALLOWED_CURSOR_SORTS = [
        'id',
        'name',
        'code',
        'status',
        'created_at',
    ];

    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * @return array<int, string>
     */
    private function normalizeSearchTokens(string $rawSearch): array
    {
        $cleaned = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $rawSearch) ?? $rawSearch;
        $cleaned = str_replace("\xC2\xA0", ' ', $cleaned);
        $cleaned = trim($cleaned);
        if ($cleaned === '') {
            return [];
        }
        $tokens = preg_split('/\s+/u', $cleaned, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($tokens)) {
            return [];
        }
        return array_slice($tokens, 0, 6);
    }

    private function applyCategoryFilters($query, Request $request, string $alias = ''): void
    {
        $col = static fn (string $name): string => $alias !== '' ? "{$alias}.{$name}" : $name;

        if ($request->filled('search')) {
            $tokens = $this->normalizeSearchTokens((string) $request->input('search'));
            foreach ($tokens as $token) {
                $trimmed = ltrim($token, '#');
                if ($trimmed === '') {
                    $trimmed = $token;
                }
                $lower = mb_strtolower($trimmed, 'UTF-8');
                $escapedLike = '%' . $this->escapeLike($lower) . '%';
                $exactId = preg_match('/^\d+$/', $trimmed) ? (int) $trimmed : null;

                $query->where(function ($q) use ($col, $escapedLike, $exactId) {
                    $q->whereRaw("LOWER(COALESCE({$col('name')}, '')) LIKE ? ESCAPE '!'", [$escapedLike])
                        ->orWhereRaw("LOWER(COALESCE({$col('code')}, '')) LIKE ? ESCAPE '!'", [$escapedLike])
                        ->orWhereRaw("LOWER(COALESCE({$col('description')}, '')) LIKE ? ESCAPE '!'", [$escapedLike]);
                    if ($exactId !== null) {
                        $q->orWhere($col('id'), $exactId);
                    }
                });
            }
        }

        $statusInput = trim((string) ($request->input('status') ?? ''));
        if ($statusInput !== '' && strcasecmp($statusInput, 'all') !== 0) {
            $query->whereRaw(
                "LOWER(TRIM(COALESCE({$col('status')}, 'Active'))) = ?",
                [mb_strtolower($statusInput, 'UTF-8')]
            );
        }

        if ($request->boolean('exclude_system')) {
            foreach (self::SYSTEM_CATEGORIES as $sysName) {
                $query->whereRaw("LOWER(TRIM(COALESCE({$col('name')}, ''))) != ?", [$sysName]);
            }
        }
    }

    public function index(Request $request)
    {
        $noStoreHeader = 'no-store, no-cache, must-revalidate, private';
        $isCompact = $request->boolean('compact');
        $isAll = $request->boolean('all') || $request->input('per_page') === 'all';
        $wantsPagination = !$isAll && ($request->has('per_page') || $request->has('page') || $request->has('cursor'));

        if ($wantsPagination) {
            $sortBy = (string) $request->input('sort_by', 'id');
            if (!in_array($sortBy, self::ALLOWED_CURSOR_SORTS, true)) {
                $sortBy = 'id';
            }
            $defaultOrder = $sortBy === 'id' ? 'desc' : 'asc';
            $sortOrder = strtolower((string) $request->input('sort_order', $defaultOrder)) === 'desc' ? 'desc' : 'asc';

            $applyFilters = function ($query) use ($request): void {
                $this->applyCategoryFilters($query, $request, 'ec');
            };

            $baseQueryFactory = static function (bool $withSelect) use ($isCompact) {
                $q = DB::table('expense_categories as ec');
                if (!$withSelect) {
                    return $q;
                }
                return $q->select(
                    $isCompact
                        ? ['ec.id', 'ec.name', 'ec.code', 'ec.description', 'ec.status']
                        : [
                            'ec.id',
                            'ec.name',
                            'ec.code',
                            'ec.description',
                            'ec.status',
                            'ec.created_at',
                            'ec.updated_at',
                        ]
                );
            };

            $result = $this->executeMasterListPagination(
                $request,
                $baseQueryFactory,
                $applyFilters,
                'ec',
                $sortBy,
                $sortOrder,
                self::ALLOWED_CURSOR_SORTS,
                50,
                200,
                ['id']
            );

            $formatted = $result['rows']->map(static function ($row) use ($isCompact) {
                $item = [
                    'id' => (int) $row->id,
                    'name' => $row->name,
                    'code' => $row->code ?? '',
                    'description' => $row->description ?? '',
                    'status' => $row->status ?? 'Active',
                ];
                if (!$isCompact) {
                    $item['created_at'] = $row->created_at;
                    $item['updated_at'] = $row->updated_at;
                }
                return $item;
            })->all();

            $payload = [
                'status' => 'success',
                'data' => $formatted,
                'total' => $result['total'],
                'pagination' => $result['pagination'],
            ];

            if (!$isCompact) {
                $summaryRow = DB::table('expense_categories')
                    ->selectRaw("
                        COUNT(*) as total_categories,
                        SUM(CASE WHEN LOWER(COALESCE(status, 'active')) = 'active' THEN 1 ELSE 0 END) as active_categories
                    ")
                    ->first();
                $payload['summary'] = [
                    'total_categories' => (int) ($summaryRow->total_categories ?? 0),
                    'active_categories' => (int) ($summaryRow->active_categories ?? 0),
                ];
            }

            return response()->json($payload)->header('Cache-Control', $noStoreHeader);
        }

        if ($isCompact) {
            $compactQuery = ExpenseCategory::query()->select(['id', 'name', 'code', 'description', 'status']);
            $this->applyCategoryFilters($compactQuery, $request);
            return response()->json(['status' => 'success', 'data' => $compactQuery->orderBy('id', 'desc')->get()])
                ->header('Cache-Control', $noStoreHeader);
        }

        $query = ExpenseCategory::query();
        $this->applyCategoryFilters($query, $request);
        $categories = $query->orderBy('id', 'desc')->get();
        return response()->json(['status' => 'success', 'data' => $categories])
            ->header('Cache-Control', $noStoreHeader);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:100',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        $name = $this->normalizeMasterName($validated['name']);
        $dup = $this->ensureUniqueMasterName('expense_categories', $name, 'Expense category');
        if ($dup) {
            return $dup;
        }

        $category = ExpenseCategory::create([
            'name' => $name,
            'code' => !empty($validated['code']) ? trim($validated['code']) : strtoupper(substr($name, 0, 3)),
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'Active',
        ]);

        return response()->json(['status' => 'success', 'message' => 'Expense category created', 'data' => $category], 201);
    }

    public function update(Request $request, $id)
    {
        $category = ExpenseCategory::find($id);
        if (!$category) {
            return response()->json(['status' => 'error', 'message' => 'Category not found'], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'code' => 'nullable|string|max:100',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:Active,Inactive',
        ]);

        $oldName = (string)$category->name;
        if (isset($validated['name'])) {
            $validated['name'] = $this->normalizeMasterName($validated['name']);
            if (in_array(strtolower(trim($oldName)), self::SYSTEM_CATEGORIES, true)
                && strcasecmp($validated['name'], $oldName) !== 0
            ) {
                return response()->json([
                    'status' => 'error',
                    'message' => "System category '{$oldName}' cannot be renamed.",
                ], 422);
            }
            $dup = $this->ensureUniqueMasterName('expense_categories', $validated['name'], 'Expense category', (int) $category->id);
            if ($dup) {
                return $dup;
            }
        }

        DB::transaction(function () use ($category, $validated, $oldName) {
            $category->update($validated);
            if (isset($validated['name']) && $validated['name'] !== $oldName) {
                Expense::where('expense_category_id', $category->id)
                    ->update(['expense_category_name' => $validated['name']]);
            }
        });

        return response()->json(['status' => 'success', 'message' => 'Expense category updated', 'data' => $category->fresh()]);
    }

    public function destroy($id)
    {
        $category = ExpenseCategory::find($id);
        if (!$category) {
            return response()->json(['status' => 'error', 'message' => 'Category not found'], 404);
        }

        if (in_array(strtolower(trim((string)$category->name)), self::SYSTEM_CATEGORIES, true)) {
            return response()->json([
                'status' => 'error',
                'message' => "System category '{$category->name}' cannot be deleted.",
            ], 422);
        }

        $inUse = Expense::where('expense_category_id', $category->id)
            ->orWhereRaw('LOWER(TRIM(expense_category_name)) = ?', [strtolower(trim((string)$category->name))])
            ->exists();
        if ($inUse) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot delete category '{$category->name}' because it is referenced by existing expenses. Mark it Inactive instead.",
            ], 422);
        }

        $category->delete();
        return response()->json(['status' => 'success', 'message' => 'Expense category deleted']);
    }
}
