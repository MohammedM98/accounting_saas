<?php

namespace Tests\Rules\R02;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\JournalEntry;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Books;

/*
| R-02: a posted entry is never edited or deleted; it is reversed by a new entry (docs/rules.md).
| PK-05-P3-04 starts the file with the service's case of 'a reversal leaves the original byte for
| byte' (PostingService::reverse); PK-05-P6-01 completes it and adds the API, the model, the builder and the cascade.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
});

afterEach(fn () => app(TenantContext::class)->clear());

it('R-02 a reversal leaves the original byte for byte', function () {
    $entry = Books::posting()->post(Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]));
    $hash = fn () => md5(json_encode(DB::table('journal_lines')->where('journal_entry_id', $entry->id)->orderBy('line_no')->get(), JSON_THROW_ON_ERROR));
    $before = $hash();

    $reversal = Books::posting()->reverse($entry, '2026-03-20', 'عكس');

    expect($hash())->toBe($before)
        ->and($reversal->id)->not->toBe($entry->id)
        ->and($reversal->type)->toBe(JournalEntryType::Reversal)
        ->and($entry->refresh()->status)->toBe(JournalEntryStatus::Reversed)
        ->and(JournalEntry::count())->toBe(2);
});
