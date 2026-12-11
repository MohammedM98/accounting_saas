<?php

namespace Tests\Arch\fixtures\pure\Modules\Trade\Services;

use Illuminate\Support\Facades\DB;

/** Not a calculator: queries here are not the scan's business. */
final class InvoiceList
{
    public function page(): array
    {
        return DB::table('invoices')->get()->all();
    }
}
