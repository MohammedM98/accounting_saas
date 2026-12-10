<?php

namespace App\Modules\Platform\Queries;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Period;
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

        $periods = Period::query()->count() + Period::query()->count();
        $message = 'paid periods and accounts overlap'; // a word of a message: not a finding

        return [$count, $invoices, $lines, $tenants, $report, $periods, $message, 'accounts'];
    }
}
