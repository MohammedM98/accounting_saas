<?php

namespace Tests\Rules\R01;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Models\JournalLine;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Books;

/*
| R-01: a booked entry has at least two lines, and its base debits equal its base credits, above zero
| (docs/rules.md). PK-05-P3-03 starts the file with the service's cases (PostingService::post);
| PK-05-P6-01 adds the API, postNew of a document, the model and the database check.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
});

afterEach(fn () => app(TenantContext::class)->clear());

it('R-01 refuses 100 against 99.99 through the service', function () {
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '99.99')]);

    Books::refused(fn () => Books::posting()->post($draft), 'entry_unbalanced', 'lines');
    expect($draft->refresh()->status)->toBe(JournalEntryStatus::Draft)->and($draft->number)->toBeNull();
});

it('R-01 refuses a one-line entry', function () {
    $draft = Books::draft([Books::line('1101', '100.00')]);

    Books::refused(fn () => Books::posting()->post($draft), 'entry_too_few_lines', 'lines');
});

it('R-01 refuses 0.06 and accepts 0.01 with a rounding line', function () {
    $off = Books::draft([Books::usd('1111', '100.00', '0', '3.70'), Books::line('3101', '0', '369.94')]);
    Books::refused(fn () => Books::posting()->post($off), 'entry_unbalanced', 'lines');

    $close = Books::draft([Books::usd('1111', '100.00', '0', '3.70'), Books::line('3101', '0', '369.99')]);
    $entry = Books::posting()->post($close);

    $rounding = JournalLine::query()->where('journal_entry_id', $entry->id)->where('account_id', Books::acc('5302')->id)->sole();
    expect([$rounding->base_debit, $rounding->base_credit])->toBe(['0.0000', '0.0100'])
        ->and([$entry->total_debit, $entry->total_credit])->toBe(['370.0000', '370.0000']);
});
