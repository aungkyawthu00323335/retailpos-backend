<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Centralized, reference-counted cleanup for managed image files on the `public` disk.
 *
 * Guarantees:
 * - Only deletes files under allowed managed folders on the Laravel `public` disk
 *   (external URLs such as Unsplash or third-party CDNs are never touched).
 * - Prevents directory traversal and malformed path inputs.
 * - Verifies that no remaining database record still references the same path before deleting,
 *   so shared or duplicated images remain intact.
 * - Supports post-commit deletion via DB::afterCommit() so rolled-back transactions never lose files.
 */
class ImageCleanupService
{
    public const ALLOWED_FOLDERS = [
        'products',
        'brands',
        'categories',
        'company',
        'users',
        'avatars',
        'settings',
        'payment_methods',
        'payments',
    ];

    /**
     * Extract a normalized relative path on the `public` disk from a full URL or relative path.
     * Returns null for empty values, external URLs, disallowed folders, or traversal attempts.
     */
    public function extractStoragePath(?string $rawUrlOrPath): ?string
    {
        $raw = trim((string) $rawUrlOrPath);
        if ($raw === '' || str_contains($raw, "\0")) {
            return null;
        }

        $candidate = $raw;

        if (preg_match('#^https?://#i', $raw) === 1) {
            $parsedPath = parse_url($raw, PHP_URL_PATH);
            if (!is_string($parsedPath) || $parsedPath === '') {
                return null;
            }
            $storageMarkerPos = strpos($parsedPath, '/storage/');
            if ($storageMarkerPos === false) {
                return null;
            }
            $candidate = substr($parsedPath, $storageMarkerPos + strlen('/storage/'));
        } else {
            // Strip query string / fragment if present
            $candidate = preg_replace('/[?#].*$/', '', $candidate) ?? $candidate;
            $candidate = str_replace('\\', '/', $candidate);
            $candidate = ltrim($candidate, '/');
            if (str_starts_with($candidate, 'storage/')) {
                $candidate = substr($candidate, strlen('storage/'));
            }
        }

        $candidate = urldecode(str_replace('\\', '/', $candidate));
        $candidate = ltrim($candidate, '/');

        if ($candidate === '' || str_contains($candidate, '..')) {
            return null;
        }

        $segments = explode('/', $candidate);
        if (count($segments) < 2) {
            return null;
        }

        $folder = strtolower($segments[0]);
        if (!in_array($folder, self::ALLOWED_FOLDERS, true)) {
            return null;
        }

        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return null;
            }
        }

        return implode('/', $segments);
    }

    /**
     * Returns true if any active database record still references this storage path.
     *
     * Uses a database-agnostic candidate query (compatible with SQLite, MySQL, MariaDB, PostgreSQL)
     * followed by exact normalized-path verification in PHP so underscores/percent signs in filenames
     * never misfire on SQLite LIKE escape rules and wildcards never cause false positives.
     */
    public function isPathReferencedInDatabase(string $relativePath): bool
    {
        $suffixPattern = '%/storage/' . $relativePath . '%';
        $altPrefix = 'storage/' . $relativePath;
        $leadingSlashPrefix = '/storage/' . $relativePath;

        $matchesColumn = function (string $table, string $column, ?callable $scope = null) use (
            $relativePath,
            $altPrefix,
            $leadingSlashPrefix,
            $suffixPattern
        ): bool {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
                return false;
            }

            $query = DB::table($table)->where(function ($q) use (
                $column,
                $relativePath,
                $altPrefix,
                $leadingSlashPrefix,
                $suffixPattern
            ) {
                $q->where($column, $relativePath)
                    ->orWhere($column, $altPrefix)
                    ->orWhere($column, $leadingSlashPrefix)
                    ->orWhere($column, 'like', $suffixPattern);
            });

            if ($scope !== null) {
                $scope($query);
            } elseif (Schema::hasColumn($table, 'deleted_at')) {
                $query->whereNull('deleted_at');
            }

            foreach ($query->pluck($column) as $rawValue) {
                if ($this->extractStoragePath((string) $rawValue) === $relativePath) {
                    return true;
                }
            }

            return false;
        };

        // 1. Products (active records)
        if ($matchesColumn('products', 'image_url', fn ($q) => $q->whereNull('deleted_at'))) {
            return true;
        }

        // 2. Product Images table
        if ($matchesColumn('product_images', 'path')) {
            return true;
        }

        // 3. Product Variants
        if ($matchesColumn('product_variants', 'image_url')) {
            return true;
        }

        // 4. Brands
        if ($matchesColumn('brands', 'image_url')) {
            return true;
        }

        // 5. Payment Methods QR codes
        if ($matchesColumn('payment_methods', 'qr_code_image')) {
            return true;
        }

        // 6. Users avatars
        if ($matchesColumn('users', 'avatar')) {
            return true;
        }

        // 7. Customers avatars
        if ($matchesColumn('customers', 'avatar')) {
            return true;
        }

        // 8. Outlets logos
        if ($matchesColumn('outlets', 'logo')) {
            return true;
        }

        // 9. Settings company logo
        if ($matchesColumn('settings', 'value', fn ($q) => $q->where('key', 'logo_url'))) {
            return true;
        }

        return false;
    }

    /**
     * Deletes a single managed public-disk image if no database record still references it.
     */
    public function deleteIfUnreferenced(?string $rawUrlOrPath): bool
    {
        $relativePath = $this->extractStoragePath($rawUrlOrPath);
        if ($relativePath === null) {
            return false;
        }

        if ($this->isPathReferencedInDatabase($relativePath)) {
            return false;
        }

        try {
            $disk = Storage::disk('public');
            if ($disk->exists($relativePath)) {
                return (bool) $disk->delete($relativePath);
            }
        } catch (\Throwable $e) {
            Log::warning('[ImageCleanupService] Failed to delete orphaned image', [
                'path' => $relativePath,
                'error' => $e->getMessage(),
            ]);
        }

        return false;
    }

    /**
     * Deletes multiple candidate URLs/paths (deduplicated) if unreferenced in the database.
     */
    public function deleteManyIfUnreferenced(iterable $urlsOrPaths): int
    {
        $uniquePaths = [];
        foreach ($urlsOrPaths as $raw) {
            if (!is_string($raw) || trim($raw) === '') {
                continue;
            }
            $normalized = $this->extractStoragePath($raw);
            if ($normalized !== null) {
                $uniquePaths[$normalized] = true;
            }
        }

        $deletedCount = 0;
        foreach (array_keys($uniquePaths) as $relativePath) {
            if ($this->deleteIfUnreferenced($relativePath)) {
                $deletedCount++;
            }
        }

        return $deletedCount;
    }

    /**
     * Schedules deletion after the current DB transaction commits (or runs immediately if not in a transaction).
     */
    public function scheduleDeleteAfterCommit(iterable $urlsOrPaths): void
    {
        $candidates = [];
        foreach ($urlsOrPaths as $raw) {
            if (!is_string($raw) || trim($raw) === '') {
                continue;
            }
            $normalized = $this->extractStoragePath($raw);
            if ($normalized !== null) {
                $candidates[$normalized] = true;
            }
        }

        if (empty($candidates)) {
            return;
        }

        $paths = array_keys($candidates);
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(function () use ($paths) {
                $this->deleteManyIfUnreferenced($paths);
            });
        } else {
            $this->deleteManyIfUnreferenced($paths);
        }
    }
}
