<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PK-06, table 2 of 3 (database section 2): partners, database section 5. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partners', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('code', 20);
            $table->string('name', 150);
            $table->boolean('is_customer')->default(false);
            $table->boolean('is_supplier')->default(false);
            $table->string('tax_number', 30)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 191)->nullable();
            $table->text('address')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->unsignedBigInteger('receivable_account_id')->nullable();
            $table->unsignedBigInteger('payable_account_id')->nullable();
            $table->decimal('credit_limit', 18, 4)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'name']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            foreach (['currency_id' => 'currencies', 'receivable_account_id' => 'accounts', 'payable_account_id' => 'accounts'] as $column => $on) {
                $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete()->restrictOnUpdate();
            }
        });

        DB::statement('ALTER TABLE partners ADD CONSTRAINT partners_kind_check CHECK (is_customer = 1 OR is_supplier = 1)');
        DB::statement('ALTER TABLE partners ADD CONSTRAINT partners_receivable_check CHECK (is_customer = 0 OR receivable_account_id IS NOT NULL)');
        DB::statement('ALTER TABLE partners ADD CONSTRAINT partners_payable_check CHECK (is_supplier = 0 OR payable_account_id IS NOT NULL)');
        DB::statement('ALTER TABLE partners ADD CONSTRAINT partners_credit_limit_check CHECK (credit_limit IS NULL OR credit_limit >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('partners');
    }
};
