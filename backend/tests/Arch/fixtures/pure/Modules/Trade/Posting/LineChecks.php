<?php

namespace Tests\Arch\fixtures\pure\Modules\Trade\Posting;

use Illuminate\Support\Facades\DB;

/** In a Posting folder but no entry builder: its queries are not the scan's business. */
final class LineChecks
{
    public function accounts(): array
    {
        return DB::table('accounts')->pluck('id')->all();
    }
}
