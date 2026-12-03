<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PK-01, table 4 of 6 (database section 2): users, database section 3. role_id is added by PK-02. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('name', 150);
            $table->string('email', 191);
            $table->string('phone', 30)->nullable();
            $table->string('password', 255);
            $table->boolean('is_owner')->default(false);
            $table->boolean('is_platform_owner')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->unsignedSmallInteger('failed_login_count')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->rememberToken();
            $table->timestamps();

            // The one unique key that does not start with tenant_id: email is unique across the platform.
            $table->unique('email');
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'is_active']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            // Company-safe reference: a user never points at another company's branch (database section 1).
            $table->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        // PK-02 replaces this check with one that also asks for role_id (database section 3).
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_platform_owner_check CHECK '
            .'((is_platform_owner = 1 AND tenant_id IS NULL) OR (is_platform_owner = 0 AND tenant_id IS NOT NULL))');
        // The composite key to branches is not checked while tenant_id is NULL, so this keeps the
        // platform owner off every company's branch. PK-02 keeps it.
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_platform_owner_branch_check CHECK '
            .'(is_platform_owner = 0 OR branch_id IS NULL)');
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
