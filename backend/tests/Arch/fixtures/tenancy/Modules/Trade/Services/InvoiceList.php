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
        DB::connection('mysql')->select('select * from invoices');
        DB::getPdo()->query('select * from invoices');
        DB::getReadPdo()->query('select * from invoices');
        Invoice::query()->getConnection()->statement('delete from invoices');
        Invoice::query()->getQuery()->delete();
        Invoice::query()->toBase()->truncate();
        DB::getRawPdo()->exec('delete from invoices');
        DB::selectFromWriteConnection('select * from invoices');
        Invoice::resolveConnection()->statement('delete from invoices');
        (new Invoice)->newQueryWithoutScopes()->get();
        (new Invoice)->newModelQuery()->update(['status' => 'void']);
        Invoice::query()->withoutGlobalScopesExcept([])->get();
        (new Invoice)->newQueryWithoutScope('tenant')->get();
        (new Invoice)->newQueryForRestoration([1])->update(['status' => 'void']);
        Invoice::query()->get()->toQuery()->update(['status' => 'void']);
        (new Invoice)->lines()->rawUpdate(['status' => 'void']);
        Invoice::fromQuery('select * from invoices');
        Invoice::setAllGlobalScopes([]);
        (new Invoice)->lines()->getBaseQuery()->delete();
    }

    /** Allowed: a transaction, and the scoped model query. */
    public function scoped(): void
    {
        DB::transaction(fn () => Invoice::query()->get());
    }
}
