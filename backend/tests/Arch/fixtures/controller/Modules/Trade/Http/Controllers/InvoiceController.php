<?php

namespace Tests\Arch\fixtures\controller\Modules\Trade\Http\Controllers;

use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Arch\fixtures\tenancy\Modules\Trade\Models\Invoice;

class InvoiceController
{
    public function index(Request $request): mixed
    {
        DB::select('select 1');
        Invoice::query();
        Invoice::where('id', 1);
        Invoice::find(1);
        $invoices = Invoice::all()->where('state', 'approved');
        $page = $request->get('page') + 1;

        return [$invoices->sum('total'), Money::add('1', '2'), bcadd('1', '2', 4), $page];
    }
}
