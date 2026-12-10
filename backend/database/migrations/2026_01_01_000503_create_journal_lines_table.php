<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PK-05, table 3 of 3 (database section 2): journal_lines, database section 4, without partner_id,
 * which PK-06 adds with partners. Lines go with their entry: only a draft is ever deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedSmallInteger('line_no');
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('cost_center_id')->nullable();
            $table->string('description', 255)->nullable();
            $table->unsignedBigInteger('currency_id');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('debit', 18, 4)->default(0);
            $table->decimal('credit', 18, 4)->default(0);
            $table->decimal('base_debit', 18, 4)->default(0);
            $table->decimal('base_credit', 18, 4)->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'journal_entry_id', 'line_no']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'account_id', 'journal_entry_id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'journal_entry_id'])->references(['tenant_id', 'id'])->on('journal_entries')
                ->cascadeOnDelete()->restrictOnUpdate();
            foreach (['account_id' => 'accounts', 'cost_center_id' => 'cost_centers', 'currency_id' => 'currencies'] as $column => $on) {
                $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete()->restrictOnUpdate();
            }
        });

        DB::statement('ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_sides_check
            CHECK (debit >= 0 AND credit >= 0 AND NOT (debit > 0 AND credit > 0))');
        DB::statement('ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_rate_check CHECK (exchange_rate > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_lines');
    }
};
