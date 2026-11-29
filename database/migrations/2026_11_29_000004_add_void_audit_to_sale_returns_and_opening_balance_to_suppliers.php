<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sale_returns')) {
            Schema::table('sale_returns', function (Blueprint $table) {
                if (!Schema::hasColumn('sale_returns', 'void_reason')) {
                    $table->text('void_reason')->nullable()->after('notes');
                }
                if (!Schema::hasColumn('sale_returns', 'voided_by')) {
                    $table->string('voided_by', 255)->nullable()->after('void_reason');
                }
                if (!Schema::hasColumn('sale_returns', 'voided_at')) {
                    $table->timestamp('voided_at')->nullable()->after('voided_by');
                }
            });
        }

        if (Schema::hasTable('suppliers')) {
            Schema::table('suppliers', function (Blueprint $table) {
                if (!Schema::hasColumn('suppliers', 'opening_balance')) {
                    $table->decimal('opening_balance', 15, 2)->nullable()->after('balance_due');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sale_returns')) {
            Schema::table('sale_returns', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['void_reason', 'voided_by', 'voided_at'],
                    static fn (string $c): bool => Schema::hasColumn('sale_returns', $c)
                ));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('suppliers') && Schema::hasColumn('suppliers', 'opening_balance')) {
            Schema::table('suppliers', function (Blueprint $table) {
                $table->dropColumn('opening_balance');
            });
        }
    }
};
