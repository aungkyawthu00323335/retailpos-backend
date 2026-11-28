<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * BUG-007 / C-03: Add manager review & settlement audit fields to late_offline_reconciliations
     * so pending_review late-offline records can be formally reconciled and closed.
     */
    public function up(): void
    {
        if (!Schema::hasTable('late_offline_reconciliations')) {
            return;
        }

        Schema::table('late_offline_reconciliations', function (Blueprint $table) {
            if (!Schema::hasColumn('late_offline_reconciliations', 'resolution_action')) {
                $table->string('resolution_action', 64)->nullable()->after('status');
            }
            if (!Schema::hasColumn('late_offline_reconciliations', 'resolved_by')) {
                $table->unsignedBigInteger('resolved_by')->nullable()->after('resolution_action');
            }
            if (!Schema::hasColumn('late_offline_reconciliations', 'resolved_by_name')) {
                $table->string('resolved_by_name', 255)->nullable()->after('resolved_by');
            }
            if (!Schema::hasColumn('late_offline_reconciliations', 'resolved_at')) {
                $table->dateTime('resolved_at')->nullable()->after('resolved_by_name');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('late_offline_reconciliations')) {
            return;
        }

        Schema::table('late_offline_reconciliations', function (Blueprint $table) {
            foreach (['resolved_at', 'resolved_by_name', 'resolved_by', 'resolution_action'] as $col) {
                if (Schema::hasColumn('late_offline_reconciliations', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
