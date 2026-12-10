<?php

namespace Tests\Rules\R04;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Services\YearCloseService;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\DocumentSequence;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use LogicException;
use RuntimeException;
use Tests\Support\Books;

/*
| R-04: a document and its entry are one transaction (docs/rules.md). PK-05-P3-11 starts the file with
| the year close; PK-07 adds the invoice, PK-08 the voucher and the cheque.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
});

afterEach(fn () => app(TenantContext::class)->clear());

it('R-04 a failed year close changes nothing', function () {
    Books::posting()->post(Books::draft([Books::line('1101', '1000.00'), Books::line('4101', '0', '1000.00')]));
    Books::lockThrough(12);
    $year = FiscalYear::query()->where('name', '2026')->sole();
    $next = fn () => DocumentSequence::query()->where('document_type', 'journal_entry')->where('series', '2026')->value('next_number');

    // A fault inside PostingService after the closing entry's head is written, at its first line.
    Event::listen('eloquent.created: '.JournalLine::class, fn () => throw new RuntimeException('the disk is full'));
    expect(fn () => app(YearCloseService::class)->close($year))->toThrow(RuntimeException::class, 'the disk is full');

    $year->refresh();
    expect([$year->status, $year->closed_at, $year->closed_by, $year->closing_entry_id])->toBe([FiscalYearStatus::Open, null, null, null])
        ->and(JournalEntry::count())->toBe(1)
        ->and(JournalEntry::query()->where('type', 'closing')->exists())->toBeFalse()
        ->and($next())->toBe(2)
        ->and(AuditLog::query()->where('event', 'closed')->count())->toBe(0)
        ->and(JournalWriteGuard::isOpen())->toBeFalse();

    // A fault after the closing entry is posted and numbered, when the year is saved closed: the entry and its number go too.
    Event::forget('eloquent.created: '.JournalLine::class);
    Event::listen('eloquent.updated: '.FiscalYear::class, fn () => throw new RuntimeException('the disk is full'));
    expect(fn () => app(YearCloseService::class)->close($year))->toThrow(RuntimeException::class, 'the disk is full');

    expect($year->refresh()->status)->toBe(FiscalYearStatus::Open)
        ->and(JournalEntry::count())->toBe(1)
        ->and($next())->toBe(2)
        ->and(AuditLog::query()->whereIn('event', ['closed', 'posted'])->count())->toBe(1);
});

it('a year close with no signed-in user writes nothing', function () {
    Books::lockThrough(12);
    $year = FiscalYear::query()->where('name', '2026')->sole();
    session()->flush(); // registration signed the owner in
    Auth::forgetGuards();

    expect(fn () => app(YearCloseService::class)->close($year))->toThrow(LogicException::class);
    expect($year->refresh()->status)->toBe(FiscalYearStatus::Open);
});
