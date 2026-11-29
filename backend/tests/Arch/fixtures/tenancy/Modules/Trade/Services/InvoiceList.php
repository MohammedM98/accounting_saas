<?php

namespace Tests\Arch\fixtures\tenancy\Modules\Trade\Services;

use Illuminate\Support\Facades\DB;
use Tests\Arch\fixtures\tenancy\Modules\Trade\Models\Invoice;

class InvoiceList
{
    public function everyCompany(): void
    {
        // A comment that says DB::table( or withoutGlobalScopes is not code.
        Invoice::withoutGlobalScopes()->get();
        Invoice::query()->withoutGlobalScope('tenant')->get();
        DB::table('invoices')->get();
        DB::connection('mysql')->table('invoices')->get();
        DB::query()->from('invoices')->get();
        DB::select('select * from invoices');
    }

    /** Allowed: a transaction, and the scoped model query. */
    public function scoped(): void
    {
        DB::transaction(fn () => Invoice::query()->get());
    }
}
