<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PK-06: journal_lines.partner_id (database section 4). Nullable, with no backfill: a booked line of
 * PK-05 never changes (R-02), so its lines on receivables or payables keep NULL and
 * trade:partnerless-lines lists them for the owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('partner_id')->nullable()->after('account_id');
            $table->index(['tenant_id', 'partner_id', 'journal_entry_id']);
            $table->foreign(['tenant_id', 'partner_id'])->references(['tenant_id', 'id'])->on('partners')->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'partner_id']);
            $table->dropIndex(['tenant_id', 'partner_id', 'journal_entry_id']);
            $table->dropColumn('partner_id');
        });
    }
};
