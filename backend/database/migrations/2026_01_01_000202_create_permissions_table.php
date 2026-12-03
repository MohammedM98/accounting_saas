<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** PK-02, table 2 of 2 (database section 2): permissions, database section 3. One row per ability a role holds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('role_id');
            $table->string('ability', 100);
            $table->timestamps();

            $table->unique(['tenant_id', 'role_id', 'ability']);
            $table->unique(['tenant_id', 'id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            // Company-safe reference: a permission never points at another company's role (database section 1).
            $table->foreign(['tenant_id', 'role_id'])->references(['tenant_id', 'id'])->on('roles')
                ->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permissions');
    }
};
