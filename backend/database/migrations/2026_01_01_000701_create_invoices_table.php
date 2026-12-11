<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PK-07, table 1 of 3 (database section 2): invoices, database section 5. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('type', 20);
            $table->string('number', 30)->nullable();
            $table->string('status', 20)->default('draft');
            $table->unsignedBigInteger('partner_id');
            $table->date('invoice_date');
            $table->date('due_date')->nullable();
            $table->unsignedBigInteger('currency_id');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->boolean('prices_include_tax')->default(false);
            $table->unsignedBigInteger('original_invoice_id')->nullable();
            $table->string('reference', 50)->nullable();
            $table->text('notes')->nullable();
            foreach (['subtotal', 'discount_total', 'tax_total', 'total', 'paid_amount', 'returned_total', 'base_total'] as $money) {
                $table->decimal($money, 18, 4)->default(0);
            }
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'type', 'number']);
            $table->unique(['tenant_id', 'journal_entry_id']);
            $table->unique(['tenant_id', 'type', 'partner_id', 'reference']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'partner_id', 'status']);
            $table->index(['tenant_id', 'invoice_date']);
            $table->index(['tenant_id', 'due_date']);
            $table->index(['tenant_id', 'original_invoice_id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            foreach (['branch_id' => 'branches', 'partner_id' => 'partners', 'currency_id' => 'currencies', 'original_invoice_id' => 'invoices',
                'journal_entry_id' => 'journal_entries', 'created_by' => 'users', 'approved_by' => 'users'] as $column => $on) {
                $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete()->restrictOnUpdate();
            }
        });

        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoices_return_check
            CHECK ((type IN ('sales_return', 'purchase_return')) = (original_invoice_id IS NOT NULL))");
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_due_date_check CHECK (due_date IS NULL OR due_date >= invoice_date)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_rate_check CHECK (exchange_rate > 0)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_amounts_check CHECK (paid_amount >= 0 AND returned_total >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
