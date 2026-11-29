<?php

use Tests\Arch\Scan;

/*
| R-10: only App\Modules\Accounting\Services\PostingService writes JournalEntry or JournalLine,
| and no journal table name sits in DB::table( or an insert, update or delete string elsewhere.
*/

it('fails on its fixture', function () {
    $file = 'tests/Arch/fixtures/posting/Modules/Trade/Services/InvoicePoster.php';

    expect(Scan::postingGateway(Scan::fixture('posting')))->toBe([
        "{$file}:13  JournalEntry::…create(",
        "{$file}:14  JournalEntry::…update(",
        "{$file}:15  JournalEntry::…delete(",
        "{$file}:16  new JournalLine",
        "{$file}:17  table('journal_lines')",
        "{$file}:18  delete on journal_entries",
    ]);
});

it('passes on app/', function () {
    expect(Scan::postingGateway(Scan::backend().'/app'))->toBe([]);
});
