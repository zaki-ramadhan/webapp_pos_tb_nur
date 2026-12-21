<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_shifts', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->unsignedBigInteger('cashier_id')->default(0)->index();
            $table->string('cashier_name', 160);
            $table->string('cashier_code', 60)->nullable();
            $table->unsignedBigInteger('branch_id')->default(0)->index();
            $table->string('branch_name', 160)->default('');
            $table->unsignedBigInteger('warehouse_id')->default(0);
            $table->string('warehouse_name', 160)->default('');
            $table->dateTime('opened_at')->index();
            $table->dateTime('closed_at')->nullable();
            $table->decimal('opening_cash', 18, 2)->default(0);
            $table->decimal('closing_cash_actual', 18, 2)->nullable();
            $table->decimal('total_cash_sales', 18, 2)->default(0);
            $table->decimal('total_non_cash_sales', 18, 2)->default(0);
            $table->decimal('total_cash_in', 18, 2)->default(0);
            $table->decimal('total_cash_out', 18, 2)->default(0);
            $table->string('status', 20)->default('OPEN')->index();
            $table->text('closing_notes')->nullable();
            $table->boolean('is_inspected')->default(false);
            $table->dateTime('inspected_at')->nullable();
            $table->string('inspected_by', 160)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_shifts');
    }
};

