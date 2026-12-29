<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_opening_balances', function (Blueprint $table): void {
            $table->id();
            $table->string('partner_type', 20);
            $table->unsignedBigInteger('partner_id');
            $table->date('entry_date');
            $table->decimal('amount', 18, 2);
            $table->string('currency', 10)->default('IDR');
            $table->string('reference_number', 60)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['partner_type', 'partner_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_opening_balances');
    }
};

