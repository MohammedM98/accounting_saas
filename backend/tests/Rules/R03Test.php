<?php

namespace Tests\Rules\R03;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Books;

/*
| R-03: a locked period accepts nothing; the year's closing entry is the one exception (docs/rules.md).
| PK-05-P3-03 starts the file with the service's case (PostingService::post); PK-05-P6-03 adds
| postNew, the draft save, the reversal, postClosing and the race of a post and a lock.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
});

afterEach(fn () => app(TenantContext::class)->clear());

it('R-03 refuses a manual post dated in a locked March', function () {
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')], ['entry_date' => '2026-03-15']);
    Books::lockThrough(3);

    Books::refused(fn () => Books::posting()->post($draft), 'period_locked', 'entry_date', 409);
    expect($draft->refresh()->status)->toBe(JournalEntryStatus::Draft)->and($draft->period_id)->toBeNull();
});
