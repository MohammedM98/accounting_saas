<?php

namespace App\Modules\Accounting\Enums;

/** periods.status (database section 4). Locked: the period accepts nothing (R-03). */
enum PeriodStatus: string
{
    case Open = 'open';
    case Locked = 'locked';
}
