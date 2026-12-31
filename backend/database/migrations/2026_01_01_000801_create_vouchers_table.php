<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PK-08, table 1 of 4 (database section 2): vouchers, database section 5. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('type', 20);
            $table->string('number', 30)->nullable();
            $table->string('status', 20)->default('draft');
            $table->date('voucher_date');
            $table->unsignedBigInteger('partner_id')->nullable();
            $table->unsignedBigInteger('counter_account_id')->nullable();
            $table->unsignedBigInteger('cash_account_id')->nullable();
            $table->string('payment_method', 20);
            $table->unsignedBigInteger('currency_id');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('amount', 18, 4);
            $table->decimal('base_amount', 18, 4);
            $table->string('description', 500)->nullable();
            $table->string('reference', 50)->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->unsignedBigInteger('reversal_of_id')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'type', 'number']);
            $table->unique(['tenant_id', 'journal_entry_id']);
            $table->unique(['tenant_id', 'reversal_of_id']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'partner_id', 'voucher_date']);
            $table->index(['tenant_id', 'cash_account_id', 'voucher_date']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete()->restrictOnUpdate();
            foreach (['branch_id' => 'branches', 'partner_id' => 'partners', 'counter_account_id' => 'accounts', 'cash_account_id' => 'cash_accounts',
                'currency_id' => 'currencies', 'journal_entry_id' => 'journal_entries', 'reversal_of_id' => 'vouchers', 'created_by' => 'users',
                'posted_by' => 'users'] as $column => $on) {
                $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete()->restrictOnUpdate();
            }
        });

        // Exactly one of the two: a party, or another account (V-27).
        DB::statement('ALTER TABLE vouchers ADD CONSTRAINT vouchers_party_check CHECK ((partner_id IS NULL) <> (counter_account_id IS NULL))');
        DB::statement('ALTER TABLE vouchers ADD CONSTRAINT vouchers_amounts_check CHECK (amount > 0 AND exchange_rate > 0)');
        // The cheques of a cheque voucher carry its money (V-30).
        DB::statement("ALTER TABLE vouchers ADD CONSTRAINT vouchers_cash_account_check CHECK ((payment_method = 'cheque') = (cash_account_id IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('vouchers');
    }
};
