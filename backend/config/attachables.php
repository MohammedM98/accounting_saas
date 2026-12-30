<?php

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Trade\Models\Invoice;

/*
| The documents a file can be attached to (SB-09, screens S3-06; PK-07-P3-07): the type sent as attachable_type, which is
| the document's table and its name in the morph map, with its model, the ability that reads its files, the one that adds and
| deletes them, and the refusal of a delete once the document is no draft (its stored status is not 'draft'). A return is an
| invoice. Any other type is refused. PK-08 adds vouchers.
*/

return [
    'invoices' => ['model' => Invoice::class, 'view' => 'invoices.view', 'create' => 'invoices.create', 'not_draft' => 'document_not_draft'],
    'journal_entries' => ['model' => JournalEntry::class, 'view' => 'journal.view', 'create' => 'journal.create', 'not_draft' => 'entry_not_draft'],
];
