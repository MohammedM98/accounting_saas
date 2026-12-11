<?php

use App\Modules\Accounting\Models\GuardsJournalWrites;
use App\Modules\Accounting\Models\JournalBuilder;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use Tests\Arch\Scan;

/*
| R-10: only App\Modules\Accounting\Services\PostingService writes JournalEntry or JournalLine,
| and no journal table name sits in DB::table( or an insert, update or delete string elsewhere.
| PK-05-P6-02 adds the real models' names, who opens JournalWriteGuard, and the callers of postClosing and reverseForDocument.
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

it('scans the real journal models', function () {
    // The scans know the journal by these two names; a model of either table under another name would pass them.
    expect(Scan::journalModels(Scan::backend().'/app'))->toBe([
        JournalEntry::class => 'journal_entries',
        JournalLine::class => 'journal_lines',
    ]);
    foreach ([JournalEntry::class, JournalLine::class] as $model) {
        expect(class_uses_recursive($model))->toContain(GuardsJournalWrites::class)
            ->and((string) (new ReflectionMethod($model, 'newEloquentBuilder'))->getReturnType())->toBe(JournalBuilder::class);
    }
});

it('only PostingService opens the journal guard', function () {
    $fixture = 'tests/Arch/fixtures/callers/Modules/Reports/Services/Shortcut.php';
    expect(Scan::guardOpeners(Scan::fixture('callers')))->toBe([
        "{$fixture}:17  JournalWriteGuard::run",
        "{$fixture}:18  JournalWriteGuard::class",
    ])->and(Scan::guardOpeners(Scan::backend().'/app'))->toBe([]);
});

it('only YearCloseService calls postClosing', function () {
    $fixture = 'tests/Arch/fixtures/callers/Modules';
    expect(Scan::callers(Scan::fixture('callers'), 'postClosing'))->toBe([
        "{$fixture}/Accounting/Services/YearCloseService.php:11  postClosing",
        "{$fixture}/Reports/Services/Shortcut.php:13  postClosing",
        "{$fixture}/Reports/Services/Shortcut.php:15  postClosing",
        "{$fixture}/Reports/Services/Shortcut.php:16  'postClosing'",
        "{$fixture}/Trade/Services/ReturnPoster.php:12  postClosing",
    ]);

    $callers = Scan::callers(Scan::backend().'/app', 'postClosing');
    expect($callers)->not->toBe([])
        ->and(array_filter($callers, fn (string $line) => ! str_starts_with($line, 'app/Modules/Accounting/Services/YearCloseService.php:')))->toBe([]);
});

it('only document services call reverseForDocument', function () {
    $fixture = 'tests/Arch/fixtures/callers/Modules';
    $outside = fn (array $callers) => array_values(array_filter($callers, fn (string $line) => preg_match('#^(app|tests/Arch/fixtures/callers)/Modules/Trade/Services/#', $line) !== 1));
    expect($outside(Scan::callers(Scan::fixture('callers'), 'reverseForDocument')))->toBe([
        "{$fixture}/Accounting/Services/YearCloseService.php:12  reverseForDocument",
        "{$fixture}/Reports/Services/Shortcut.php:14  'reverseForDocument'",
    ]);

    // PK-07 and PK-08 bring the first callers; until then the list is empty, and the rule holds for every caller they add.
    expect($outside(Scan::callers(Scan::backend().'/app', 'reverseForDocument')))->toBe([]);
});
