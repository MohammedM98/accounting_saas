<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** PK-05 (database section 2): fiscal_years.closing_entry_id, the entry that closes the year. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_years', function (Blueprint $table) {
            $table->unsignedBigInteger('closing_entry_id')->nullable()->after('closed_by');
            $table->foreign(['tenant_id', 'closing_entry_id'])->references(['tenant_id', 'id'])->on('journal_entries')
                ->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_years', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'closing_entry_id']);
            $table->dropColumn('closing_entry_id');
        });
    }
};
