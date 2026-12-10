<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** PK-10, table 1 of 2 (database section 2): plans, database section 3. A global table. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name_ar', 100);
            $table->decimal('price_monthly', 18, 4)->default(0);
            $table->decimal('price_yearly', 18, 4)->default(0);
            // The platform's billing currency; not a foreign key, because currencies belongs to companies.
            $table->char('currency_code', 3)->default('USD');
            $table->unsignedSmallInteger('max_users')->nullable();
            $table->unsignedSmallInteger('max_branches')->nullable();
            $table->json('features')->nullable();
            $table->unsignedSmallInteger('trial_days')->default(14);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plans');
    }
};
