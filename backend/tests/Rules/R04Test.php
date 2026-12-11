<?php

namespace Tests\Rules\R04;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Posting\EntryData;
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
| the year close, PK-05-P6-04 the document's entry of postNew; PK-07 adds the invoice, PK-08 the voucher and the cheque.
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

it('R-04 a postNew that fails half-way leaves no row', function () {
    $next = fn () => DocumentSequence::query()->where('document_type', 'journal_entry')->where('series', '2026')->value('next_number');
    $lines = [Books::line('1101', '300.00'), Books::line('4101', '0', '300.00')];
    $audits = AuditLog::count();

    // A fault inside PostingService after the head is written, at its second line; then one after the number, when the head is saved
    // posted. $fault->on names the one on; the listeners stay, so the audit hooks on the same events are never forgotten.
    $fault = new class
    {
        public ?string $on = null;
    };
    Event::listen('eloquent.created: '.JournalLine::class, function (JournalLine $line) use ($fault) {
        if ($fault->on === 'line' && $line->line_no === 2) {
            throw new RuntimeException('the disk is full');
        }
    });
    Event::listen('eloquent.updated: '.JournalEntry::class, function () use ($fault) {
        if ($fault->on === 'head') {
            throw new RuntimeException('the disk is full');
        }
    });
    foreach (['line', 'head'] as $fault->on) {
        foreach ([JournalEntryType::SalesInvoice, JournalEntryType::Opening] as $type) {
            expect(fn () => Books::posting()->postNew(new EntryData($type, '2026-03-20', 'فاتورة', $lines)))
                ->toThrow(RuntimeException::class, 'the disk is full');

            expect(JournalEntry::count())->toBe(0)
                ->and(JournalLine::count())->toBe(0)
                ->and($next())->toBe(1)
                ->and(AuditLog::count())->toBe($audits)
                ->and(JournalWriteGuard::isOpen())->toBeFalse();
        }
    }

    // With no fault the same call books the entry under the first number, audited as posted.
    $fault->on = null;
    expect(Books::posting()->postNew(new EntryData(JournalEntryType::SalesInvoice, '2026-03-20', 'فاتورة', $lines))->number)->toBe('JV-2026-00001')
        ->and(AuditLog::query()->where('event', 'posted')->count())->toBe(1);
});
