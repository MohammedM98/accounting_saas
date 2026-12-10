<?php

namespace App\Modules\Accounting\Enums;

/** journal_entries.status (database section 4). Only a draft changes; a posted entry only becomes reversed (R-02). */
enum JournalEntryStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Reversed = 'reversed';
}
