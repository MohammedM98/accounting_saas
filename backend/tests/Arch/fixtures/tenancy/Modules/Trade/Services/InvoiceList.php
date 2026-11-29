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
        DB::table('invoices')->get();
    }
}
