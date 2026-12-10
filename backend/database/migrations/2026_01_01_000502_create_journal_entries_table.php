<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PK-05, table 2 of 3 (database section 2): journal_entries, database section 4. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('fiscal_year_id')->nullable();
            $table->unsignedBigInteger('period_id')->nullable();
            $table->string('number', 30)->nullable();
            $table->date('entry_date');
            $table->string('type', 20)->default('manual');
            $table->string('status', 20)->default('draft');
            $table->string('description', 500);
            $table->string('reference', 50)->nullable();
            $table->string('source_type', 30)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('reversal_of_id')->nullable();
            $table->unsignedBigInteger('reversed_by_id')->nullable();
            $table->decimal('total_debit', 18, 4)->default(0);
            $table->decimal('total_credit', 18, 4)->default(0);
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'reversal_of_id']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'entry_date']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'source_type', 'source_id']);
            $table->index(['tenant_id', 'period_id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            foreach (['branch_id' => 'branches', 'fiscal_year_id' => 'fiscal_years', 'period_id' => 'periods', 'reversal_of_id' => 'journal_entries',
                'reversed_by_id' => 'journal_entries', 'created_by' => 'users', 'posted_by' => 'users'] as $column => $on) {
                $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete()->restrictOnUpdate();
            }
        });

        DB::statement("ALTER TABLE journal_entries ADD CONSTRAINT journal_entries_balanced_check
            CHECK (status = 'draft' OR (total_debit = total_credit AND total_debit > 0))");
        DB::statement("ALTER TABLE journal_entries ADD CONSTRAINT journal_entries_posted_check
            CHECK (status = 'draft' OR (number IS NOT NULL AND period_id IS NOT NULL AND fiscal_year_id IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entries');
    }
};
