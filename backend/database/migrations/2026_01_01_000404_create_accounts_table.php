<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PK-04, table 4 of 4 (database section 2): accounts, database section 4. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('code', 20);
            $table->string('name_ar', 150);
            $table->string('name_en', 150)->nullable();
            $table->string('type', 20);
            $table->string('normal_balance', 6);
            $table->boolean('is_group')->default(false);
            $table->unsignedTinyInteger('level')->default(1);
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->string('system_key', 40)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'system_key']);
            $table->unique(['tenant_id', 'id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'parent_id'])->references(['tenant_id', 'id'])->on('accounts')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'currency_id'])->references(['tenant_id', 'id'])->on('currencies')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement('ALTER TABLE accounts ADD CONSTRAINT accounts_system_key_check CHECK (system_key IS NULL OR is_group = 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
