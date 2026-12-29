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
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use LogicException;
use RuntimeException;
use Tests\Support\Books;

/*
| R-04: a document and its entry are one transaction (docs/rules.md). PK-05-P3-11 starts the file with
| the year close, PK-05-P6-04 the document's entry of postNew, PK-07-P3-04
| the invoice's approval and PK-07-P3-06 the return's; PK-08 adds the voucher and the cheque.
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

it('R-04 an approval refused by posting changes nothing', function () {
    $customer = Partner::factory()->customer()->create();
    $branch = Branch::factory()->create();
    $draft = Books::invoice('sales', $customer, [Books::item('4101', '100.00'), Books::item('4102', '50.00')], ['branch_id' => $branch->id]);
    $rows = fn () => [DB::table('invoices')->orderBy('id')->get()->all(), DB::table('invoice_items')->orderBy('id')->get()->all(), JournalEntry::count(),
        JournalLine::count(), AuditLog::count(), DocumentSequence::query()->orderBy('id')->pluck('next_number', 'id')->all()];

    // Refused by PostingService itself, after the invoice's number was taken: the branch switched off since the save.
    DB::table('branches')->where('id', $branch->id)->update(['is_active' => false]);
    $before = $rows();
    Books::refused(fn () => Books::invoices()->approve($draft), 'validation_failed', 'branch_id');
    expect($rows())->toEqual($before)->and(JournalEntry::count())->toBe(0);
    DB::table('branches')->where('id', $branch->id)->update(['is_active' => true]);

    // A fault inside PostingService after the entry's head and first line, one after the entry's number, and one after the entry
    // is posted, when the invoice is saved approved. The listeners stay, so the audit hooks on the same events are never forgotten.
    $fault = new class
    {
        public ?string $on = null;
    };
    $throw = fn (string $on) => function (Model $model) use ($fault, $on) {
        if ($fault->on === $on && ($on !== 'line' || $model->getAttribute('line_no') === 2)) {
            throw new RuntimeException('the disk is full');
        }
    };
    Event::listen('eloquent.created: '.JournalLine::class, $throw('line'));
    Event::listen('eloquent.updated: '.JournalEntry::class, $throw('entry'));
    Event::listen('eloquent.updated: '.Invoice::class, $throw('invoice'));
    $before = $rows();
    foreach (['line', 'entry', 'invoice'] as $fault->on) {
        expect(fn () => Books::invoices()->approve($draft))->toThrow(RuntimeException::class, 'the disk is full');
        expect($rows())->toEqual($before)
            ->and($draft->only(['status', 'number', 'journal_entry_id']))->toBe(['status' => InvoiceStatus::Draft, 'number' => null, 'journal_entry_id' => null])
            ->and(JournalWriteGuard::isOpen())->toBeFalse();
    }

    // With no fault the same draft takes the first numbers.
    $fault->on = null;
    $approved = Books::invoices()->approve($draft);
    expect($approved->number)->toBe('SI-2026-00001')
        ->and($approved->journalEntry?->only(['number', 'branch_id']))->toBe(['number' => 'JV-2026-00001', 'branch_id' => $branch->id]);
});

it('R-04 a refused return leaves its original as it was', function () {
    $sale = Books::invoices()->approve(Books::invoice('sales', Partner::factory()->customer()->create(), [Books::item('4101', '100.00'), Books::item('4102', '50.00')]));
    $draft = Books::returnOf($sale, [1 => '1', 2 => '1']);
    $rows = fn () => [DB::table('invoices')->orderBy('id')->get()->all(), DB::table('invoice_items')->orderBy('id')->get()->all(), JournalEntry::count(),
        JournalLine::count(), AuditLog::count(), DocumentSequence::query()->orderBy('id')->pluck('next_number', 'id')->all()];

    // A fault at the entry's second line, after its number, when the return is saved approved, and when its original is saved cancelled.
    $fault = new class
    {
        public ?string $on = null;
    };
    $throw = fn (string $on) => function (Model $model) use ($fault, $on, $sale) {
        $here = match ($on) {
            'line' => $model->getAttribute('line_no') === 2,
            'return' => $model->getKey() !== $sale->id,
            'original' => $model->getKey() === $sale->id,
            default => true,
        };
        if ($fault->on === $on && $here) {
            throw new RuntimeException('the disk is full');
        }
    };
    Event::listen('eloquent.created: '.JournalLine::class, $throw('line'));
    Event::listen('eloquent.updated: '.JournalEntry::class, $throw('entry'));
    Event::listen('eloquent.updated: '.Invoice::class, $throw('return'));
    Event::listen('eloquent.updated: '.Invoice::class, $throw('original'));
    $before = $rows();
    foreach (['line', 'entry', 'return', 'original'] as $fault->on) {
        expect(fn () => Books::invoices()->approve($draft))->toThrow(RuntimeException::class, 'the disk is full');
        expect($rows())->toEqual($before)
            ->and($draft->only(['status', 'number', 'journal_entry_id']))->toBe(['status' => InvoiceStatus::Draft, 'number' => null, 'journal_entry_id' => null])
            ->and($sale->fresh()?->only(['status', 'returned_total']))->toBe(['status' => InvoiceStatus::Approved, 'returned_total' => '0.0000'])
            ->and(JournalWriteGuard::isOpen())->toBeFalse();
    }

    // With no fault the same draft takes the first numbers and cancels its original.
    $fault->on = null;
    expect(Books::invoices()->approve($draft)->number)->toBe('SR-2026-00001')
        ->and($sale->fresh()?->only(['status', 'returned_total']))->toBe(['status' => InvoiceStatus::Cancelled, 'returned_total' => '150.0000']);
});
