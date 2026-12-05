<?php

namespace App\Http\Controllers\Concerns;

use App\Support\ListCursorHelper;
use Illuminate\Http\Request;

/**
 * Shared keyset-cursor pagination helper for master-data controllers.
 */
trait PaginatesMasterList
{
    /**
     * Wildcard-safe multi-token search across one or more columns.
     * Splits input on whitespace (up to 5 tokens) and requires every token
     * to match at least one target column.
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $query
     * @param  array<int, string>  $columns
     */
    protected function applyMasterTokenSearch($query, string $rawSearch, array $columns): void
    {
        $trimmed = trim($rawSearch);
        if ($trimmed === '' || empty($columns)) {
            return;
        }

        $tokens = array_values(array_slice(
            array_filter(
                preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: [],
                static fn (string $t): bool => $t !== ''
            ),
            0,
            5
        ));
        if (empty($tokens)) {
            return;
        }

        $query->where(static function ($outer) use ($tokens, $columns): void {
            foreach ($tokens as $tok) {
                $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $tok);
                $like = "%{$escaped}%";
                $outer->where(static function ($q) use ($columns, $like): void {
                    foreach ($columns as $idx => $col) {
                        if ($idx === 0) {
                            $q->whereRaw("{$col} LIKE ? ESCAPE '!'", [$like]);
                        } else {
                            $q->orWhereRaw("{$col} LIKE ? ESCAPE '!'", [$like]);
                        }
                    }
                });
            }
        });
    }

    /**
     * Case-insensitive, NULL-safe status filter (treats NULL status as Active).
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $query
     */
    protected function applyMasterStatusFilter($query, mixed $rawStatus, string $column): void
    {
        $status = trim((string) ($rawStatus ?? ''));
        if ($status === '' || strcasecmp($status, 'All') === 0) {
            return;
        }

        if (strcasecmp($status, 'Active') === 0) {
            $query->where(static function ($q) use ($column): void {
                $q->whereRaw("LOWER(COALESCE({$column}, 'active')) = 'active'");
            });
        } elseif (strcasecmp($status, 'Inactive') === 0) {
            $query->whereRaw("LOWER(COALESCE({$column}, '')) = 'inactive'");
        } else {
            $query->where($column, $status);
        }
    }

    /**
     * Resolve paginated slice + cursor metadata for a qualified base-table query.
     *
     * @param  callable(\Illuminate\Database\Query\Builder): void  $applyFilters
     * @param  array<int, string>  $allowedCursorSorts
     * @return array{rows: \Illuminate\Support\Collection, total: int, pagination: array<string, mixed>}
     */
    protected function executeMasterListPagination(
        Request $request,
        $baseQueryFactory,
        callable $applyFilters,
        string $tableAlias,
        string $sortBy,
        string $sortOrder,
        array $allowedCursorSorts,
        int $defaultPerPage = 50,
        int $maxPerPage = 200,
        array $intColumns = ['id'],
        array $floatColumns = []
    ): array {
        $perPage = min(max((int) $request->input('per_page', $defaultPerPage), 1), $maxPerPage);
        $currentPage = max(1, (int) $request->input('page', 1));
        $supportsCursor = in_array($sortBy, $allowedCursorSorts, true);
        $cursorData = $supportsCursor
            ? ListCursorHelper::decode((string) $request->input('cursor', ''), $sortBy, $sortOrder, $allowedCursorSorts, $intColumns, $floatColumns)
            : null;

        $knownTotal = $request->filled('known_total') ? max(0, (int) $request->input('known_total')) : null;
        if (($currentPage > 1 || $cursorData !== null) && $knownTotal !== null) {
            $totalCount = $knownTotal;
        } else {
            $countQuery = $baseQueryFactory(false);
            $applyFilters($countQuery);
            $totalCount = (int) $countQuery->count();
        }

        $listQuery = $baseQueryFactory(true);
        $applyFilters($listQuery);

        $qualifiedSort = "{$tableAlias}.{$sortBy}";
        $qualifiedId = "{$tableAlias}.id";

        if ($cursorData !== null) {
            ListCursorHelper::apply($listQuery, $qualifiedSort, $sortOrder, $cursorData, $qualifiedId);
        }

        if ($supportsCursor) {
            $listQuery->orderBy($qualifiedSort, $sortOrder);
            if ($sortBy !== 'id') {
                $listQuery->orderBy($qualifiedId, $sortOrder);
            }
        } else {
            $listQuery->orderBy($sortBy, $sortOrder)->orderBy($qualifiedId, $sortOrder);
        }

        $offset = $cursorData !== null ? 0 : (($currentPage - 1) * $perPage);
        $fetched = $listQuery->offset($offset)->limit($perPage + 1)->get();
        $hasMore = $fetched->count() > $perPage;
        $pageRows = $hasMore ? $fetched->slice(0, $perPage)->values() : $fetched;

        if ($totalCount === 0 && $pageRows->isNotEmpty()) {
            $totalCount = $offset + $pageRows->count() + ($hasMore ? 1 : 0);
        }

        $lastRowObj = $pageRows->last();
        $nextCursor = ($hasMore && $supportsCursor && $lastRowObj !== null)
            ? ListCursorHelper::encode((object) $lastRowObj, $sortBy, $sortOrder, $allowedCursorSorts, 'id')
            : null;
        $lastPage = max(1, (int) ceil($totalCount / max(1, $perPage)));

        $pagination = [
            'current_page' => $currentPage,
            'per_page' => $perPage,
            'total' => $totalCount,
            'last_page' => $lastPage,
            'has_more' => $hasMore,
        ];
        if ($nextCursor !== null) {
            $pagination['next_cursor'] = $nextCursor;
        }

        return [
            'rows' => $pageRows,
            'total' => $totalCount,
            'pagination' => $pagination,
        ];
    }
}
