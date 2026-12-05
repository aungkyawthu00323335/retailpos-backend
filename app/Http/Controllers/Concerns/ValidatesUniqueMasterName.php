<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Shared case-insensitive, whitespace-normalized duplicate name guard
 * for catalog master-data controllers.
 */
trait ValidatesUniqueMasterName
{
    protected function normalizeMasterName(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }
        $collapsed = preg_replace('/\s+/u', ' ', trim($raw));

        return is_string($collapsed) ? $collapsed : trim($raw);
    }

    protected function ensureUniqueMasterName(
        string $table,
        string $rawName,
        string $entityLabel,
        ?int $ignoreId = null
    ): ?JsonResponse {
        $cleanName = $this->normalizeMasterName($rawName);
        if ($cleanName === '') {
            return null;
        }

        $needle = mb_strtolower($cleanName, 'UTF-8');
        $query = DB::table($table)->whereRaw(
            "LOWER(TRIM(REPLACE(REPLACE(name, '  ', ' '), '  ', ' '))) = ?",
            [$needle]
        );

        if ($ignoreId !== null && $ignoreId > 0) {
            $query->where('id', '!=', $ignoreId);
        }

        if ($query->exists()) {
            $msg = "{$entityLabel} '{$cleanName}' already exists.";

            return response()->json([
                'status' => 'error',
                'code' => 'DUPLICATE_NAME',
                'message' => $msg,
                'errors' => [
                    'name' => [$msg],
                ],
            ], 422);
        }

        return null;
    }
}
