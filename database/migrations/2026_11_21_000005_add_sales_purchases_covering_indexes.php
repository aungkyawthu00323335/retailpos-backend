<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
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
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql' || $driver === 'mariadb') {
            $exists = DB::select(
                'SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
                [$table, $indexName]
            );
            if (!empty($exists)) {
                return;
            }

            // MariaDB / MySQL utf8mb4 InnoDB enforces a 3072-byte composite index key ceiling;
            // apply safe prefix lengths to wide VARCHAR(255) columns so fresh migrations never hit SQLSTATE 1071.
            $prefixMap = [
                'status' => 50,
                'payment_type' => 50,
            ];
            $colSql = implode(', ', array_map(
                static fn (string $col): string => isset($prefixMap[$col])
                    ? "`{$col}`({$prefixMap[$col]})"
                    : "`{$col}`",
                $columns
            ));
            DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$colSql})");
            return;
        } elseif ($driver === 'sqlite') {
            $indexes = DB::select("PRAGMA index_list('{$table}')");
            foreach ($indexes as $idx) {
                if (($idx->name ?? '') === $indexName) {
                    return;
                }
            }
        }
        Schema::table($table, function (Blueprint $t) use ($columns, $indexName) {
            $t->index($columns, $indexName);
        });
    }

    public function up(): void
    {
        $this->addIndexIfMissing(
            'purchases',
            ['status', 'payment_type', 'date', 'grand_total', 'paid_amount', 'due_amount', 'returned_credit_amount'],
            'idx_pur_rpt_status_pay_date_amt'
        );
        $this->addIndexIfMissing(
            'purchases',
            ['status', 'date', 'payment_type', 'grand_total', 'paid_amount', 'due_amount'],
            'idx_pur_rpt_status_date_pay_amt'
        );
    }

    public function down(): void
    {
        $drop = function (string $table, string $indexName) {
            if (Schema::hasTable($table)) {
                try {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($indexName));
                } catch (\Throwable $e) {
                }
            }
        };
        $drop('purchases', 'idx_pur_rpt_status_pay_date_amt');
        $drop('purchases', 'idx_pur_rpt_status_date_pay_amt');
    }
};
