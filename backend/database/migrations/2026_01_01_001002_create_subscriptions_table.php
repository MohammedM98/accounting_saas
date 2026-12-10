<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** PK-10, table 2 of 2 (database section 2): subscriptions, database section 3. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('plan_id');
            $table->string('status', 20)->default('trial');
            $table->string('billing_cycle', 10)->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('current_period_ends_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->boolean('is_current')->default(true);
            // One current row per company: MySQL allows many NULLs in a unique key (database section 1).
            $table->tinyInteger('current_marker')->nullable()->storedAs('IF(is_current, 1, NULL)');
            $table->timestamps();

            $table->unique(['tenant_id', 'current_marker']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'status']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('plan_id')->references('id')->on('plans')->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
