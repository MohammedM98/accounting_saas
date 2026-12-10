<?php

namespace App\Modules\Platform\Queries;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Core\Models\Tenant;
use App\Modules\Trade\Models\Invoice;
use Illuminate\Support\Facades\DB;

/** A platform query that reads the books: PlatformIsolationTest must find each line. */
final class Leaky
{
    public function run(): array
    {
        $count = JournalEntry::query()->count();
        $invoices = Invoice::query()->count();
        $lines = DB::select('select count(*) from journal_lines where tenant_id = ?', [1]);
        $tenants = Tenant::query()->count(); // a platform table: not a finding
        $report = app('App\\Modules\\Reports\\Services\\TrialBalance');

        return [$count, $invoices, $lines, $tenants, $report, 'accounts'];
    }
}
