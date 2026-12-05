<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function indexExists(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if (($row->name ?? '') === $indexName) {
                    return true;
                }
            }
            return false;
        }
        $rows = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);
        return !empty($rows);
    }

    private function addIndexIfMissing(string $table, array $columns, string $indexName): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }
        foreach ($columns as $col) {
            if (!Schema::hasColumn($table, $col)) {
                return;
            }
        }
        if ($this->indexExists($table, $indexName)) {
            return;
        }
        Schema::table($table, function (Blueprint $t) use ($columns, $indexName) {
            $t->index($columns, $indexName);
        });
    }

    public function up(): void
    {
        // 1. Add indexed line_tax_total on sale_returns so Dashboard & P&L aggregate in pure SQL
        //    without fetching and JSON-decoding thousands of items_payload blobs in PHP.
        if (Schema::hasTable('sale_returns') && !Schema::hasColumn('sale_returns', 'line_tax_total')) {
            Schema::table('sale_returns', function (Blueprint $table) {
                $table->decimal('line_tax_total', 15, 2)->nullable()->after('tax_amount');
            });

            // Fast backfill: rows without non-zero line tax get 0.00 in a single set-based UPDATE;
            // only rows containing a potentially non-zero item "tax" key are parsed in PHP.
            DB::table('sale_returns')
                ->whereNull('line_tax_total')
                ->where(function ($q) {
                    $q->whereNull('items_payload')
                      ->orWhere('items_payload', '')
                      ->orWhere('items_payload', '[]')
                      ->orWhere('items_payload', 'not like', '%"tax"%');
                })
                ->update(['line_tax_total' => 0.0]);

            DB::table('sale_returns')
                ->whereNull('line_tax_total')
                ->select(['id', 'items_payload'])
                ->orderBy('id')
                ->chunkById(500, function ($rows) {
                    $zeroIds = [];
                    foreach ($rows as $row) {
                        $lineTax = 0.0;
                        $decoded = json_decode((string)$row->items_payload, true);
                        if (is_array($decoded)) {
                            foreach ($decoded as $item) {
                                if (is_array($item)) {
                                    $lineTax += max(0.0, (float)($item['tax'] ?? 0));
                                }
                            }
                        }
                        $lineTax = round($lineTax, 2);
                        if ($lineTax <= 0.0001) {
                            $zeroIds[] = (int)$row->id;
                        } else {
                            DB::table('sale_returns')
                                ->where('id', (int)$row->id)
                                ->update(['line_tax_total' => $lineTax]);
                        }
                    }
                    if (!empty($zeroIds)) {
                        DB::table('sale_returns')
                            ->whereIn('id', $zeroIds)
                            ->update(['line_tax_total' => 0.0]);
                    }
                });
        }

        // 2. Dashboard covering & fast-check indexes (MariaDB/MySQL & SQLite safe)
        $this->addIndexIfMissing(
            'sale_returns',
            ['date', 'status', 'warehouse_id', 'grand_total', 'tax_amount', 'shipping', 'return_cost_total', 'line_tax_total'],
            'idx_sr_dash_cover'
        );

        $this->addIndexIfMissing(
            'sales',
            ['date', 'status', 'warehouse_id', 'grand_total', 'tax_amount', 'shipping', 'paid_amount', 'due_amount', 'total_cogs'],
            'idx_sales_dash_cover'
        );
        $this->addIndexIfMissing('sales', ['total_cogs'], 'idx_sales_total_cogs');
        $this->addIndexIfMissing('sale_items', ['total_cogs'], 'idx_si_total_cogs');

        $this->addIndexIfMissing(
            'purchases',
            ['status', 'date', 'warehouse_id', 'is_tax_recoverable', 'payment_type', 'grand_total', 'tax_amount', 'paid_amount', 'due_amount'],
            'idx_pur_dash_cover'
        );

        $this->addIndexIfMissing(
            'purchase_returns',
            ['status', 'date', 'warehouse_id', 'is_tax_recoverable', 'grand_total', 'cost_variance'],
            'idx_pr_dash_cover'
        );

        $this->addIndexIfMissing(
            'stock_adjustments',
            ['affects_pnl', 'date', 'warehouse_id', 'type', 'total_value'],
            'idx_sa_dash_pnl_cover'
        );
    }

    public function down(): void
    {
        $drops = [
            ['sale_returns', 'idx_sr_dash_cover'],
            ['sales', 'idx_sales_dash_cover'],
            ['sales', 'idx_sales_total_cogs'],
            ['sale_items', 'idx_si_total_cogs'],
            ['purchases', 'idx_pur_dash_cover'],
            ['purchase_returns', 'idx_pr_dash_cover'],
            ['stock_adjustments', 'idx_sa_dash_pnl_cover'],
        ];
        foreach ($drops as [$tbl, $idx]) {
            if (Schema::hasTable($tbl) && $this->indexExists($tbl, $idx)) {
                Schema::table($tbl, function (Blueprint $t) use ($idx) {
                    $t->dropIndex($idx);
                });
            }
        }
        if (Schema::hasTable('sale_returns') && Schema::hasColumn('sale_returns', 'line_tax_total')) {
            Schema::table('sale_returns', function (Blueprint $table) {
                $table->dropColumn('line_tax_total');
            });
        }
    }
};
