<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PK-04, table 1 of 4 (database section 2): exchange_rates, database section 4. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('currency_id');
            $table->date('rate_date');
            $table->decimal('rate', 18, 8);
            $table->unsignedBigInteger('created_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'currency_id', 'rate_date']);
            $table->unique(['tenant_id', 'id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'currency_id'])->references(['tenant_id', 'id'])->on('currencies')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement('ALTER TABLE exchange_rates ADD CONSTRAINT exchange_rates_rate_check CHECK (rate > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
