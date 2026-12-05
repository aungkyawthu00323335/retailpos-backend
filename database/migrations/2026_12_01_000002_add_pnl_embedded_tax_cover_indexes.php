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
        // Compact 43-byte covering indexes for embedded line-item tax checks
        // (eliminates thousands of random clustered-index lookups on sale_items / purchase_items
        //  in P&L, Admin Dashboard, Commercial Tax & Top Selling reports).
        $this->addIndexIfMissing(
            'sale_items',
            ['tax', 'sale_id', 'quantity', 'unit_price', 'discount', 'subtotal'],
            'idx_si_tax_cover'
        );

        $this->addIndexIfMissing(
            'purchase_items',
            ['tax', 'purchase_id', 'quantity', 'unit_cost', 'discount', 'subtotal'],
            'idx_pi_tax_cover'
        );
    }

    public function down(): void
    {
        $drops = [
            ['sale_items', 'idx_si_tax_cover'],
            ['purchase_items', 'idx_pi_tax_cover'],
        ];
        foreach ($drops as [$tbl, $idx]) {
            if (Schema::hasTable($tbl) && $this->indexExists($tbl, $idx)) {
                Schema::table($tbl, function (Blueprint $t) use ($idx) {
                    $t->dropIndex($idx);
                });
            }
        }
    }
};
