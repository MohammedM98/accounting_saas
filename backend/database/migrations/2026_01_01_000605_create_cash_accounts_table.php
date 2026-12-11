<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** PK-06, table 3 of 3 (database section 2): cash_accounts, database section 5. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('type', 20);
            $table->string('name', 150);
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('currency_id');
            $table->string('bank_name', 100)->nullable();
            $table->string('bank_branch', 100)->nullable();
            $table->string('account_number', 50)->nullable();
            $table->string('iban', 34)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'account_id']);
            $table->unique(['tenant_id', 'id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            foreach (['branch_id' => 'branches', 'account_id' => 'accounts', 'currency_id' => 'currencies'] as $column => $on) {
                $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete()->restrictOnUpdate();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_accounts');
    }
};
