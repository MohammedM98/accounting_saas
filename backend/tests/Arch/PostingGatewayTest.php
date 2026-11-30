<?php

use Tests\Arch\Scan;

/*
| R-10: only App\Modules\Accounting\Services\PostingService writes JournalEntry or JournalLine,
| and no journal table name sits in DB::table( or an insert, update or delete string elsewhere.
*/

it('fails on its fixture', function () {
    $file = 'tests/Arch/fixtures/posting/Modules/Trade/Services/InvoicePoster.php';

    expect(Scan::postingGateway(Scan::fixture('posting')))->toBe([
        "{$file}:7  alias of JournalLine",
        "{$file}:14  JournalEntry::…create(",
        "{$file}:15  JournalEntry::…update(",
        "{$file}:16  JournalEntry::…delete(",
        "{$file}:17  new JournalLine",
        "{$file}:18  table('journal_lines')",
        "{$file}:19  delete on journal_entries",
        "{$file}:20  ->journalEntry()…update(",
        "{$file}:21  ->journalEntry…delete(",
        "{$file}:23  JournalLine::…incrementEach(",
        "{$file}:24  JournalEntry::…forceDeleteQuietly(",
        "{$file}:25  JournalEntry::…pushQuietly(",
        "{$file}:26  JournalLine::…fillAndInsert(",
    ]);
});

it('names every write method of Eloquent', function () {
    // A write verb anywhere in the name (fillAndInsert, rawUpdate): a write, or listed as not one.
    $writes = '/create|insert|update|upsert|save|push|increment|decrement|delete|destroy|truncate|restore|touch'
        .'|attach|detach|sync|toggle|prune/i';

    expect(array_diff(Scan::eloquentMethods($writes), Scan::WRITES, Scan::NOT_WRITES))->toBe([]);
});

it('passes on app/', function () {
    expect(Scan::postingGateway(Scan::backend().'/app'))->toBe([]);
});
