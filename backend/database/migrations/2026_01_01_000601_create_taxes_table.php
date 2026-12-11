<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PK-06, table 1 of 3 (database section 2): taxes, database section 4. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taxes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('code', 20);
            $table->string('name', 100);
            $table->decimal('rate', 7, 4);
            $table->unsignedBigInteger('sales_account_id');
            $table->unsignedBigInteger('purchase_account_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'sales_account_id'])->references(['tenant_id', 'id'])->on('accounts')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'purchase_account_id'])->references(['tenant_id', 'id'])->on('accounts')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement('ALTER TABLE taxes ADD CONSTRAINT taxes_rate_check CHECK (rate >= 0 AND rate <= 100)');
    }

    public function down(): void
    {
        Schema::dropIfExists('taxes');
    }
};
