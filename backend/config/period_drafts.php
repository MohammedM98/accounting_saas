<?php

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Trade\Models\Invoice;

/*
| The draft sources PeriodDrafts counts for a period's drafts_count (S2-04): each a model of a document
| that carries a status of 'draft' and the name of its date column. PK-05 added journal_entries;
| PK-07 adds invoices, PK-08 vouchers.
*/

return [
    [JournalEntry::class, 'entry_date'],
    [Invoice::class, 'invoice_date'],
];
