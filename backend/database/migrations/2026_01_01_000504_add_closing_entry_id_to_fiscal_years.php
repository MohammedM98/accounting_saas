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
            // The index MySQL made for that key would otherwise stay behind on tenant_id alone.
            $table->dropIndex('fiscal_years_tenant_id_closing_entry_id_foreign');
            $table->dropColumn('closing_entry_id');
        });
    }
};
