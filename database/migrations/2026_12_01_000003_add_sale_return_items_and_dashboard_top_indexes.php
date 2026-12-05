<?php

use App\Models\SaleReturn;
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
        // 1. Normalized sale_return_items projection table so Dashboard Top 5 & Top Selling
        //    deduct returned qty & tax-exclusive discount-prorated net revenue in pure SQL
        //    instead of streaming and JSON-decoding thousands of items_payload blobs in PHP.
        if (!Schema::hasTable('sale_return_items')) {
            Schema::create('sale_return_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sale_return_id');
                $table->unsignedBigInteger('product_id');
                $table->unsignedBigInteger('product_variant_id')->nullable();
                $table->decimal('base_quantity', 18, 4)->default(0);
                $table->decimal('net_revenue', 18, 4)->default(0);

                $table->index(
                    ['sale_return_id', 'product_id', 'base_quantity', 'net_revenue'],
                    'idx_sri_sr_prod_qty_rev'
                );
                $table->index(['product_id', 'sale_return_id'], 'idx_sri_prod_sr');
            });
        }

        // 2. Track projection sync status on sale_returns (defaults to 0 so raw DB inserts
        //    automatically fall back to JSON decoding until synced).
        if (Schema::hasTable('sale_returns') && !Schema::hasColumn('sale_returns', 'has_return_items')) {
            Schema::table('sale_returns', function (Blueprint $table) {
                $table->boolean('has_return_items')->default(false)->after('line_tax_total');
            });
        }

        // 3. Backfill sale_return_items in 500-row chunks for any existing sale_returns with has_return_items = 0.
        if (Schema::hasTable('sale_returns') && Schema::hasTable('sale_return_items') && Schema::hasColumn('sale_returns', 'has_return_items')) {
            // Empty payloads require zero projection rows -> mark synced in one set-based UPDATE
            DB::table('sale_returns')
                ->where('has_return_items', 0)
                ->where(function ($q) {
                    $q->whereNull('items_payload')
                      ->orWhere('items_payload', '')
                      ->orWhere('items_payload', '[]');
                })
                ->update(['has_return_items' => 1]);

            $hasPointsDisc = Schema::hasColumn('sale_returns', 'points_discount');
            $cols = ['id', 'subtotal', 'discount', 'tax_amount', 'tax_rate', 'items_payload'];
            if ($hasPointsDisc) {
                $cols[] = 'points_discount';
            }

            DB::table('sale_returns')
                ->where('has_return_items', 0)
                ->select($cols)
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($hasPointsDisc) {
                    $srIds = [];
                    $insertBatch = [];
                    foreach ($rows as $row) {
                        $srId = (int)$row->id;
                        $srIds[] = $srId;
                        $headerSub = (float)($row->subtotal ?? 0);
                        $headerDisc = (float)($row->discount ?? 0) + ($hasPointsDisc ? (float)($row->points_discount ?? 0) : 0.0);
                        $headerTax = (float)($row->tax_amount ?? 0);
                        $headerTaxRate = (float)($row->tax_rate ?? 0);

                        $projRows = SaleReturn::buildReturnItemsProjectionRows(
                            $srId,
                            $row->items_payload,
                            $headerSub,
                            $headerDisc,
                            $headerTax,
                            $headerTaxRate
                        );
                        foreach ($projRows as $pr) {
                            $insertBatch[] = $pr;
                        }
                    }

                    if (!empty($srIds)) {
                        DB::table('sale_return_items')->whereIn('sale_return_id', $srIds)->delete();
                        foreach (array_chunk($insertBatch, 500) as $insChunk) {
                            DB::table('sale_return_items')->insert($insChunk);
                        }
                        DB::table('sale_returns')->whereIn('id', $srIds)->update(['has_return_items' => 1]);
                    }
                });
        }

        // 4. Compact covering indexes for Dashboard Top 5 & Expenses aggregations
        $this->addIndexIfMissing(
            'sale_returns',
            ['date', 'status', 'warehouse_id', 'has_return_items', 'id'],
            'idx_sr_top_cover'
        );
        $this->addIndexIfMissing(
            'sale_returns',
            ['has_return_items', 'date', 'id'],
            'idx_sr_has_items_date'
        );

        $salesTopCols = Schema::hasTable('sales') && Schema::hasColumn('sales', 'points_discount')
            ? ['date', 'status', 'warehouse_id', 'id', 'subtotal', 'discount', 'points_discount']
            : ['date', 'status', 'warehouse_id', 'id', 'subtotal', 'discount'];
        $this->addIndexIfMissing('sales', $salesTopCols, 'idx_sales_top_cover');

        $this->addIndexIfMissing(
            'sale_items',
            ['sale_id', 'product_id', 'quantity', 'base_quantity', 'conversion_rate', 'subtotal'],
            'idx_si_top_cover'
        );

        $this->addIndexIfMissing(
            'expenses',
            ['date', 'warehouse_id', 'payment_status', 'amount'],
            'idx_exp_dash_cover'
        );
    }

    public function down(): void
    {
        $drops = [
            ['sale_returns', 'idx_sr_top_cover'],
            ['sale_returns', 'idx_sr_has_items_date'],
            ['sales', 'idx_sales_top_cover'],
            ['sale_items', 'idx_si_top_cover'],
            ['expenses', 'idx_exp_dash_cover'],
        ];
        foreach ($drops as [$tbl, $idx]) {
            if (Schema::hasTable($tbl) && $this->indexExists($tbl, $idx)) {
                Schema::table($tbl, function (Blueprint $t) use ($idx) {
                    $t->dropIndex($idx);
                });
            }
        }
        if (Schema::hasTable('sale_returns') && Schema::hasColumn('sale_returns', 'has_return_items')) {
            Schema::table('sale_returns', function (Blueprint $table) {
                $table->dropColumn('has_return_items');
            });
        }
        Schema::dropIfExists('sale_return_items');
    }
};
