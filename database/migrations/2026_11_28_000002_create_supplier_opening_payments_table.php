<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('supplier_opening_payments')) {
            return;
        }

        Schema::create('supplier_opening_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id')->index();
            $table->string('reference_no', 100)->unique();
            $table->unsignedBigInteger('warehouse_id')->nullable()->index();
            $table->string('warehouse_name', 150)->nullable();
            $table->unsignedBigInteger('cash_register_id')->nullable()->index();
            $table->string('payment_date', 32)->index();
            $table->string('payment_type', 100)->default('Cash');
            $table->decimal('amount', 15, 2);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name', 150)->nullable();
            $table->string('user_role', 100)->nullable();
            $table->string('created_by', 150)->nullable();
            $table->timestamps();

            $table->index(['supplier_id', 'payment_date'], 'sup_open_pay_sup_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_opening_payments');
    }
};
