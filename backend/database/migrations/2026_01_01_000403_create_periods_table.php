<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PK-04, table 3 of 4 (database section 2): periods, database section 4. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('periods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('fiscal_year_id');
            $table->unsignedTinyInteger('number');
            $table->string('name', 50);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 20)->default('open');
            $table->timestamp('locked_at')->nullable();
            $table->unsignedBigInteger('locked_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'fiscal_year_id', 'number']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'start_date', 'end_date']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'fiscal_year_id'])->references(['tenant_id', 'id'])->on('fiscal_years')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'locked_by'])->references(['tenant_id', 'id'])->on('users')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement('ALTER TABLE periods ADD CONSTRAINT periods_number_check CHECK (number BETWEEN 1 AND 12)');
        DB::statement('ALTER TABLE periods ADD CONSTRAINT periods_dates_check CHECK (end_date >= start_date)');
    }

    public function down(): void
    {
        Schema::dropIfExists('periods');
    }
};
