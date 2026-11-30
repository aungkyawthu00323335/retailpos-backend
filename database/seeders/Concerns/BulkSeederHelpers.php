<?php

namespace Database\Seeders\Concerns;

use App\Models\Outlet;
use App\Models\User;
use Illuminate\Support\Facades\DB;

trait BulkSeederHelpers
{
    /**
     * Prepare PHP and Laravel database connection for fast, low-memory bulk inserts.
     */
    protected function prepareForBulkSeeding(): void
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(0);
        DB::disableQueryLog();
    }

    /**
     * Insert rows in safe chunks for MariaDB/MySQL prepared-statement placeholder limits.
     */
    protected function insertChunks(string $table, array &$rows, int $chunkSize = 500): void
    {
        if (empty($rows)) {
            return;
        }

        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            DB::table($table)->insert($chunk);
        }

        $rows = [];
    }

    /**
     * Ensure 4 active warehouses/outlets exist and are assigned to Super Admin.
     *
     * @return array<int, array{id: int, name: string}>
     */
    protected function ensureEnterpriseOutlets(): array
    {
        $definitions = [
            [
                'name' => 'defaultwarehouse',
                'phone' => '+95 9 1234 5678',
                'email' => 'warehouse@retailpos.com',
                'address' => 'Yangon Main Hub, Myanmar',
                'manager_name' => 'Super Admin',
            ],
            [
                'name' => 'Yangon Central Branch',
                'phone' => '+95 9 2234 5678',
                'email' => 'yangon@retailpos.com',
                'address' => 'Downtown Yangon, Myanmar',
                'manager_name' => 'U Kyaw Zin',
            ],
            [
                'name' => 'Mandalay North Branch',
                'phone' => '+95 9 3234 5678',
                'email' => 'mandalay@retailpos.com',
                'address' => 'Chanayethazan, Mandalay, Myanmar',
                'manager_name' => 'Daw Hnin Wai',
            ],
            [
                'name' => 'Taunggyi Hills Outlet',
                'phone' => '+95 9 4234 5678',
                'email' => 'taunggyi@retailpos.com',
                'address' => 'Bogyoke Road, Taunggyi, Myanmar',
                'manager_name' => 'U Sai Aung',
            ],
        ];

        $outlets = [];
        foreach ($definitions as $def) {
            $outlet = Outlet::firstOrCreate(
                ['name' => $def['name']],
                [
                    'phone' => $def['phone'],
                    'email' => $def['email'],
                    'address' => $def['address'],
                    'manager_name' => $def['manager_name'],
                    'logo' => null,
                    'is_active' => true,
                ]
            );
            $outlets[] = [
                'id' => (int) $outlet->id,
                'name' => (string) $outlet->name,
            ];
        }

        $admin = User::where('email', 'admin@pos.com')->first() ?? User::first();
        if ($admin) {
            $allActiveIds = Outlet::where('is_active', true)->pluck('id')->all();
            $admin->outlets()->syncWithoutDetaching($allActiveIds);
        }

        return $outlets;
    }

    /**
     * Resolve the default actor (Super Admin) used as created_by on seeded vouchers.
     *
     * @return array{id: ?int, name: string, role: string}
     */
    protected function resolveSeedActor(): array
    {
        $user = DB::table('users')->where('email', 'admin@pos.com')->first(['id', 'name', 'role'])
            ?? DB::table('users')->first(['id', 'name', 'role']);

        return [
            'id' => $user ? (int) $user->id : null,
            'name' => $user ? (string) $user->name : 'Super Admin',
            'role' => $user && !empty($user->role) ? (string) $user->role : 'Super Admin',
        ];
    }

    /**
     * Keep reference_counters ahead of all seeded reference codes to prevent UI collisions.
     */
    protected function syncReferenceCounter(string $type, string $prefix, int $lastSeq): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $existing = DB::table('reference_counters')
            ->where('type', $type)
            ->where('prefix', $prefix)
            ->where('outlet_id', 0)
            ->first();

        if ($existing) {
            if ((int) $existing->last_seq < $lastSeq) {
                DB::table('reference_counters')
                    ->where('id', $existing->id)
                    ->update(['last_seq' => $lastSeq, 'updated_at' => $now]);
            }
            return;
        }

        DB::table('reference_counters')->insert([
            'type' => $type,
            'prefix' => $prefix,
            'outlet_id' => 0,
            'last_seq' => $lastSeq,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Apply accumulated FIFO batch deductions in fast chunked CASE UPDATE statements.
     *
     * @param array<int, float> $deductionsByBatchId Map of inventory_batch_id => qty_to_deduct
     */
    protected function applyBatchDeductions(array $deductionsByBatchId): void
    {
        if (empty($deductionsByBatchId)) {
            return;
        }

        $now = now()->format('Y-m-d H:i:s');
        foreach (array_chunk($deductionsByBatchId, 500, true) as $chunk) {
            $cases = [];
            $ids = [];
            foreach ($chunk as $batchId => $deductQty) {
                $id = (int) $batchId;
                $qty = number_format((float) $deductQty, 4, '.', '');
                $cases[] = "WHEN {$id} THEN GREATEST(0, remaining_quantity - {$qty})";
                $ids[] = $id;
            }
            $idList = implode(',', $ids);
            $caseSql = implode(' ', $cases);
            DB::statement(
                "UPDATE inventory_batches
                 SET remaining_quantity = CASE id {$caseSql} ELSE remaining_quantity END,
                     status = CASE WHEN (CASE id {$caseSql} ELSE remaining_quantity END) <= 0.00001 THEN 'depleted' ELSE 'active' END,
                     updated_at = ?
                 WHERE id IN ({$idList})",
                [$now]
            );
        }
    }

    /**
     * Load current stock balance map keyed by "warehouseId:productId:variantKey".
     *
     * @return array<string, float>
     */
    protected function loadStockBalanceMap(): array
    {
        $map = [];
        $rows = DB::table('stock_balances')->select(['warehouse_id', 'product_id', 'variant_key', 'quantity'])->get();
        foreach ($rows as $r) {
            $key = "{$r->warehouse_id}:{$r->product_id}:{$r->variant_key}";
            $map[$key] = (float) $r->quantity;
        }
        return $map;
    }

    /**
     * Reconcile stock_balances and products.stock_quantity directly from inventory_batches
     * so every FIFO ledger, warehouse stock, and product total stays 100% consistent.
     */
    protected function syncStockBalancesAndProductTotals(): void
    {
        $now = now()->format('Y-m-d H:i:s');

        // 1. Insert or update stock_balances from aggregated inventory_batches
        DB::statement(
            "INSERT INTO stock_balances (warehouse_id, product_id, product_variant_id, quantity, created_at, updated_at)
             SELECT warehouse_id, product_id, product_variant_id, SUM(remaining_quantity) AS qty, ?, ?
             FROM inventory_batches
             GROUP BY warehouse_id, product_id, product_variant_id
             ON DUPLICATE KEY UPDATE
               quantity = VALUES(quantity),
               updated_at = VALUES(updated_at)",
            [$now, $now]
        );

        // 2. Sync products.stock_quantity from summed stock_balances
        DB::statement(
            "UPDATE products p
             LEFT JOIN (
                 SELECT product_id, SUM(quantity) AS total_qty
                 FROM stock_balances
                 GROUP BY product_id
             ) sb ON sb.product_id = p.id
             SET p.stock_quantity = COALESCE(sb.total_qty, 0),
                 p.updated_at = ?",
            [$now]
        );
    }

    /**
     * Deterministic timestamp spread across the past 365 days for realistic reports.
     */
    protected function spreadDateTime(int $index, int $total, int $daysBack = 365): string
    {
        $endTs = time() - 3600;
        $startTs = $endTs - ($daysBack * 86400);
        $ratio = $total > 1 ? ($index / ($total - 1)) : 1.0;
        $ts = (int) round($startTs + ($ratio * ($endTs - $startTs)));
        return date('Y-m-d H:i:s', $ts);
    }
}
