<?php

namespace App\Modules\Accounting\Enums;

/** fiscal_years.status (database section 4). Closed: by the year close of PK-05 (V-07). */
enum FiscalYearStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
