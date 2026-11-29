<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('purchases')) {
            return;
        }

        $existing = [];
        $driver = DB::getDriverName();
        if ($driver === 'mysql' || $driver === 'mariadb') {
            foreach (DB::select('SHOW INDEX FROM purchases') as $row) {
                $existing[$row->Key_name] = true;
            }
        }

        $indexes = [
            'idx_pur_wh_status_pay_rcov' => ['warehouse_id', 'status', 'payment_type', 'date', 'grand_total', 'paid_amount', 'due_amount', 'returned_credit_amount'],
            'idx_pur_pstat_status_rcov' => ['payment_status', 'status', 'date', 'grand_total', 'paid_amount', 'due_amount', 'returned_credit_amount'],
            'idx_pur_sup_status_pay_rcov' => ['supplier_id', 'status', 'payment_type', 'date', 'grand_total', 'paid_amount', 'due_amount', 'returned_credit_amount'],
        ];

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $prefixMap = [
                'status' => 50,
                'payment_type' => 50,
                'payment_status' => 50,
            ];
            foreach ($indexes as $name => $cols) {
                if (isset($existing[$name])) {
                    continue;
                }
                $colSql = implode(', ', array_map(
                    static fn (string $col): string => isset($prefixMap[$col])
                        ? "`{$col}`({$prefixMap[$col]})"
                        : "`{$col}`",
                    $cols
                ));
                DB::statement("ALTER TABLE `purchases` ADD INDEX `{$name}` ({$colSql})");
            }
            return;
        }

        Schema::table('purchases', function (Blueprint $table) use ($existing, $indexes) {
            foreach ($indexes as $name => $cols) {
                if (!isset($existing[$name])) {
                    $table->index($cols, $name);
                }
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('purchases')) {
            return;
        }

        Schema::table('purchases', function (Blueprint $table) {
            $table->dropIndex('idx_pur_wh_status_pay_rcov');
            $table->dropIndex('idx_pur_pstat_status_rcov');
            $table->dropIndex('idx_pur_sup_status_pay_rcov');
        });
    }
};
