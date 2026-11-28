<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sale_payments')) {
            return;
        }

        if (!Schema::hasColumn('sale_payments', 'preserved_on_void')) {
            Schema::table('sale_payments', function (Blueprint $table) {
                $table->boolean('preserved_on_void')->default(false);
                if (Schema::hasColumn('sale_payments', 'cash_register_id')) {
                    $table->index(['cash_register_id', 'preserved_on_void'], 'sale_payments_reg_preserved_idx');
                }
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('sale_payments') || !Schema::hasColumn('sale_payments', 'preserved_on_void')) {
            return;
        }

        Schema::table('sale_payments', function (Blueprint $table) {
            try {
                $table->dropIndex('sale_payments_reg_preserved_idx');
            } catch (\Throwable $e) {
            }
            $table->dropColumn('preserved_on_void');
        });
    }
};
