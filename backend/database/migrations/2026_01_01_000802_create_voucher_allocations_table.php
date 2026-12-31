<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PK-08, table 2 of 4 (database section 2): voucher_allocations, database section 5. They go with a deleted draft (cascade). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voucher_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('voucher_id');
            $table->unsignedBigInteger('invoice_id');
            $table->decimal('amount', 18, 4);
            $table->decimal('released_amount', 18, 4)->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'voucher_id', 'invoice_id']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'invoice_id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'voucher_id'])->references(['tenant_id', 'id'])->on('vouchers')->cascadeOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('invoices')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement('ALTER TABLE voucher_allocations ADD CONSTRAINT voucher_allocations_amount_check CHECK (amount > 0)');
        DB::statement('ALTER TABLE voucher_allocations ADD CONSTRAINT voucher_allocations_released_check CHECK (released_amount >= 0 AND released_amount <= amount)');
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_allocations');
    }
};
