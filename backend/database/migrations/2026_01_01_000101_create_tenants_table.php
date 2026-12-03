<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** PK-01, table 1 of 6 (database section 2): tenants, database section 3. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('legal_name', 200)->nullable();
            $table->string('tax_number', 30)->nullable();
            $table->char('country_code', 2)->default('PS');
            $table->char('base_currency_code', 3)->default('ILS');
            $table->string('locale', 10)->default('ar');
            $table->string('timezone', 40)->default('Asia/Hebron');
            $table->string('status', 20)->default('active');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
