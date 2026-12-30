<?php

namespace Tests\Unit\Accounting\PostingServiceReverse;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\AuditLog;
use App\Support\Money;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use LogicException;
use Tests\Support\Books;
use Tests\Support\Locks;

/*
| PostingService::reverse and reverseForDocument (docs/packages/PK-05.md section 1, PK-05-P3-04): the
| reversal examples of section 2, the refusals of V-16 in the contract's order, the reversing entry
| copying the original's lines with the sides and base sides swapped (the rounding line too), the
| period and year checks without the line checks (owner point 14), and the original changed only in
| status and reversed_by_id (R-02, database point 7). The parallel case of V-16 is PK-05-P6-04's.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
});

afterEach(fn () => app(TenantContext::class)->clear());

/** @param  array<int, array<string, mixed>>  $lines */
function posted(array $lines, string $date = '2026-03-10'): JournalEntry
{
    return Books::posting()->post(Books::draft($lines, ['entry_date' => $date]));
}

/** A document of $table with $id, standing in for PK-07 and PK-08's models. */
function source(string $table, int $id): Model
{
    $model = new class extends Model {};
    $model->setTable($table)->forceFill(['id' => $id]);
    $model->exists = true;

    return $model;
}

/** @param  array<int, array<string, mixed>>  $lines */
function invoiceEntry(array $lines): JournalEntry
{
    return Books::posting()->postNew(new EntryData(JournalEntryType::SalesInvoice, '2026-03-10', 'فاتورة مبيعات', $lines, source: source('invoices', 7)));
}

/** The booked balance (base debit minus base credit) of $code. */
function balance(string $code): string
{
    $booked = JournalEntry::query()->whereIn('status', [JournalEntryStatus::Posted, JournalEntryStatus::Reversed])->pluck('id');
    $total = '0.0000';
    foreach (JournalLine::query()->where('account_id', Books::acc($code)->id)->whereIn('journal_entry_id', $booked)->get() as $line) {
        $total = Money::add($total, Money::sub($line->base_debit, $line->base_credit));
    }

    return $total;
}

/** @return array<int, array<string, mixed>> the stored rows of $entry's lines, as the database holds them */
function rows(JournalEntry $entry): array
{
    return DB::table('journal_lines')->where('journal_entry_id', $entry->id)->orderBy('line_no')->get()->map(fn ($r) => (array) $r)->all();
}

// The reversal examples of section 2.

it('JV-2026-00001 reversed on 20/03/2026 gives JV-2026-00002 with the sides swapped and 1101 back to 0.00', function () {
    $original = posted([Books::line('1101', '1000.00'), Books::line('3101', '0', '1000.00')]);
    $before = rows($original);

    $reversal = Books::posting()->reverse($original, '2026-03-20', 'عكس القيد JV-2026-00001');

    $original->refresh();
    expect($reversal->number)->toBe('JV-2026-00002')
        ->and($reversal->type)->toBe(JournalEntryType::Reversal)
        ->and($reversal->status)->toBe(JournalEntryStatus::Posted)
        ->and($reversal->reversal_of_id)->toBe($original->id)
        ->and($reversal->entry_date->toDateString())->toBe('2026-03-20')
        ->and($reversal->lines()->get()->map(fn (JournalLine $l) => [$l->debit, $l->credit])->all())
        ->toBe([['0.0000', '1000.0000'], ['1000.0000', '0.0000']])
        ->and($original->status)->toBe(JournalEntryStatus::Reversed)
        ->and($original->reversed_by_id)->toBe($reversal->id)
        ->and(rows($original))->toBe($before)
        ->and(balance('1101'))->toBe('0.0000')
        ->and(balance('3101'))->toBe('0.0000');

    Books::refused(fn () => Books::posting()->reverse($original, '2026-03-21', 'مرة ثانية'), 'already_reversed', status: 409);
});

it('a reversal dated before its entry is refused with validation_failed on entry_date', function () {
    $entry = posted([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]);

    Books::refused(fn () => Books::posting()->reverse($entry, '2026-03-09', 'عكس'), 'validation_failed', 'entry_date');
    expect($entry->refresh()->status)->toBe(JournalEntryStatus::Posted);

    // A date not written as Y-m-d is refused, never compared as text ('2026-03-9' would pass '2026-03-10').
    foreach (['2026-03-9', '2026-3-20', '20/03/2026', '2026-02-30', ''] as $bad) {
        Books::refused(fn () => Books::posting()->reverse($entry, $bad, 'عكس'), 'validation_failed', 'entry_date');
    }

    // Its own date is allowed.
    expect(Books::posting()->reverse($entry, '2026-03-10', 'عكس')->entry_date->toDateString())->toBe('2026-03-10');
});

it('a February entry reversed on 10/03/2026 in a locked March is refused with period_locked', function () {
    $february = posted([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')], '2026-02-10');
    Books::lockThrough(3);

    Books::refused(fn () => Books::posting()->reverse($february, '2026-03-10', 'عكس'), 'period_locked', 'entry_date', 409);
    expect($february->refresh()->status)->toBe(JournalEntryStatus::Posted)->and($february->reversed_by_id)->toBeNull();
});

it('an entry whose source_type is invoices is refused from the journal with reverse_through_document', function () {
    $entry = invoiceEntry([Books::line('1101', '100.00'), Books::line('4101', '0', '100.00')]);

    expect($entry->source_type)->toBe('invoices');
    Books::refused(fn () => Books::posting()->reverse($entry, '2026-03-20', 'عكس'), 'reverse_through_document', status: 409);
});

// The named cases of PK-05-P3-04.

it('V-16 reverses once and never a document\'s entry', function () {
    $entry = posted([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]);
    $stale = JournalEntry::query()->findOrFail($entry->id);
    Books::posting()->reverse($entry, '2026-03-20', 'عكس');
    Books::refused(fn () => Books::posting()->reverse($entry, '2026-03-20', 'عكس'), 'already_reversed', status: 409);
    // A copy read before the reversal still says posted: the original's row, read under its lock, decides.
    expect($stale->status)->toBe(JournalEntryStatus::Posted);
    Books::refused(fn () => Books::posting()->reverse($stale, '2026-03-20', 'عكس'), 'already_reversed', status: 409);

    $invoice = invoiceEntry([Books::line('1101', '50.00'), Books::line('4101', '0', '50.00')]);
    Books::refused(fn () => Books::posting()->reverse($invoice, '2026-03-20', 'عكس'), 'reverse_through_document', status: 409);

    // The closing entry has the year for its source.
    $closing = Books::posting()->postClosing(FiscalYear::query()->firstOrFail(), [Books::line('4101', '10.00'), Books::line('3103', '0', '10.00')]);
    Books::refused(fn () => Books::posting()->reverse($closing, '2026-12-31', 'عكس'), 'reverse_through_document', status: 409);

    // A document's type is reversed through its document even when it was posted with no source.
    $receipt = Books::posting()->postNew(new EntryData(JournalEntryType::Receipt, '2026-03-10', 'سند قبض', [Books::line('1101', '20.00'), Books::line('4101', '0', '20.00')]));
    Books::refused(fn () => Books::posting()->reverse($receipt, '2026-03-20', 'عكس'), 'reverse_through_document', status: 409);

    // An opening entry is reversed from the journal.
    $opening = Books::posting()->postNew(new EntryData(JournalEntryType::Opening, '2026-03-10', 'أرصدة افتتاحية', [Books::line('1101', '30.00'), Books::line('3101', '0', '30.00')]));
    Books::posting()->reverse($opening, '2026-03-10', 'عكس');

    expect(JournalEntry::query()->where('type', JournalEntryType::Reversal)->count())->toBe(2);
});

it('V-16 refuses a draft and a reversing entry', function () {
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]);
    Books::refused(fn () => Books::posting()->reverse($draft, '2026-03-20', 'عكس'), 'validation_failed');

    $entry = posted([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]);
    $reversal = Books::posting()->reverse($entry, '2026-03-20', 'عكس');
    Books::refused(fn () => Books::posting()->reverse($reversal, '2026-03-20', 'عكس العكس'), 'validation_failed');

    expect($draft->refresh()->status)->toBe(JournalEntryStatus::Draft)->and($reversal->refresh()->status)->toBe(JournalEntryStatus::Posted);
});

it('the reversing entry copies currency, rate and swapped base amounts, rounding line included', function () {
    Carbon::setTestNow('2026-03-21 08:00:00');
    $cc = CostCenter::query()->where('code', '11')->firstOrFail();
    $original = posted([Books::usd('1111', '100.00', '0', '3.7055'), Books::usd('1111', '0', '33.33', '3.7055'),
        Books::usd('1111', '0', '33.33', '3.7055'), [...Books::usd('3101', '0', '33.34', '3.7055'), 'cost_center_id' => $cc->id, 'description' => 'بند']]);

    $locks = Locks::during(fn () => Books::posting()->reverse($original, '2026-03-20', 'عكس'));
    $reversal = JournalEntry::query()->where('type', JournalEntryType::Reversal)->sole();

    $fields = ['line_no', 'account_id', 'cost_center_id', 'description', 'currency_id', 'exchange_rate'];
    $was = $original->lines()->get();
    $now = $reversal->lines()->get();
    expect($now)->toHaveCount(5)
        ->and($now->map->only($fields)->all())->toBe($was->map->only($fields)->all())
        ->and($now->map(fn (JournalLine $l) => [$l->debit, $l->credit, $l->base_debit, $l->base_credit])->all())
        ->toBe($was->map(fn (JournalLine $l) => [$l->credit, $l->debit, $l->base_credit, $l->base_debit])->all())
        ->and($now->last()?->account_id)->toBe(Books::acc('5302')->id)
        ->and([$now->last()?->debit, $now->last()?->base_debit, $now->last()?->exchange_rate])->toBe(['0.0100', '0.0100', '1.00000000'])
        ->and([$reversal->total_debit, $reversal->total_credit])->toBe(['370.5500', '370.5500'])
        ->and($reversal->branch_id)->toBe($original->branch_id)
        ->and($reversal->description)->toBe('عكس')
        ->and([$reversal->source_type, $reversal->source_id])->toBe([null, null])
        ->and($reversal->fiscal_year_id)->toBe($original->fiscal_year_id)
        ->and($reversal->period?->number)->toBe(3)
        ->and($reversal->posted_by)->toBe(Auth::id())
        ->and($reversal->created_by)->toBe(Auth::id())
        ->and($reversal->posted_at?->toDateTimeString())->toBe('2026-03-21 08:00:00')
        ->and(balance('1111'))->toBe('0.0000')
        ->and(balance('5302'))->toBe('0.0000')
        ->and(JournalWriteGuard::isOpen())->toBeFalse();

    // Decision 94: the company FOR SHARE, the original FOR UPDATE, the year FOR SHARE, the period FOR UPDATE, the sequence.
    Locks::assertCompanyFirst($locks, 'journal_entries');
    $tables = array_map(fn (string $sql) => preg_match('/from `(\w+)`/', $sql, $m) === 1 ? $m[1] : '', $locks);
    expect(array_values(array_unique(array_filter($tables, fn (string $t) => $t !== 'journal_lines'))))
        ->toBe(['tenants', 'journal_entries', 'fiscal_years', 'periods', 'document_sequences'])
        ->and(collect($locks)->first(fn (string $sql) => str_contains($sql, 'from `periods`')))->toEndWith('for update');
});

it('R-02 the original\'s lines are byte for byte the same after reversal', function () {
    $original = posted([Books::usd('1111', '100.00', '0', '3.70'), Books::line('3101', '0', '369.99')]);
    $lines = md5(json_encode(rows($original), JSON_THROW_ON_ERROR));
    $head = (array) DB::table('journal_entries')->where('id', $original->id)->first();

    $reversal = Books::posting()->reverse($original, '2026-03-20', 'عكس');

    $after = (array) DB::table('journal_entries')->where('id', $original->id)->first();
    $changed = array_keys(array_diff_assoc(array_map('strval', array_map(fn ($v) => $v ?? '', $after)), array_map('strval', array_map(fn ($v) => $v ?? '', $head))));
    sort($changed);
    expect(md5(json_encode(rows($original), JSON_THROW_ON_ERROR)))->toBe($lines)
        ->and(array_diff($changed, ['updated_at']))->toBe(['reversed_by_id', 'status'])
        ->and($after['status'])->toBe('reversed')
        ->and($after['reversed_by_id'])->toBe($reversal->id);
});

it('reverseForDocument sets the new source and refuses a manual entry', function () {
    $invoice = invoiceEntry([Books::line('1101', '100.00'), Books::line('4101', '0', '100.00')]);

    $reversal = Books::posting()->reverseForDocument($invoice, '2026-03-20', 'إلغاء الفاتورة', source('vouchers', 9));

    expect([$reversal->source_type, $reversal->source_id])->toBe(['vouchers', 9])
        ->and($reversal->type)->toBe(JournalEntryType::Reversal)
        ->and($reversal->reversal_of_id)->toBe($invoice->id)
        ->and($invoice->refresh()->status)->toBe(JournalEntryStatus::Reversed)
        ->and(balance('4101'))->toBe('0.0000');

    // A manual entry is reversed from the journal, the closing entry never through a document.
    $manual = posted([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]);
    expect(fn () => Books::posting()->reverseForDocument($manual, '2026-03-20', 'عكس', source('vouchers', 10)))->toThrow(LogicException::class);
    $closing = Books::posting()->postClosing(FiscalYear::query()->firstOrFail(), [Books::line('4101', '10.00'), Books::line('3103', '0', '10.00')]);
    expect(fn () => Books::posting()->reverseForDocument($closing, '2026-12-31', 'عكس', source('vouchers', 11)))->toThrow(LogicException::class)
        ->and($manual->refresh()->status)->toBe(JournalEntryStatus::Posted)
        ->and($closing->refresh()->status)->toBe(JournalEntryStatus::Posted)
        ->and(JournalWriteGuard::isOpen())->toBeFalse();

    // An opening entry is the journal's, and the source must be a saved document.
    $opening = Books::posting()->postNew(new EntryData(JournalEntryType::Opening, '2026-03-10', 'أرصدة افتتاحية', [Books::line('1101', '30.00'), Books::line('3101', '0', '30.00')]));
    expect(fn () => Books::posting()->reverseForDocument($opening, '2026-03-20', 'عكس', source('vouchers', 15)))->toThrow(LogicException::class);
    $unsaved = invoiceEntry([Books::line('1101', '5.00'), Books::line('4101', '0', '5.00')]);
    $new = source('vouchers', 16);
    $new->exists = false;
    expect(fn () => Books::posting()->reverseForDocument($unsaved, '2026-03-20', 'عكس', $new))->toThrow(LogicException::class)
        ->and($unsaved->refresh()->status)->toBe(JournalEntryStatus::Posted);

    // The refusals of reverse hold here too: a draft, a date before the entry, a second reversal.
    $draft = Books::draft([Books::line('1101', '5.00'), Books::line('3101', '0', '5.00')]);
    Books::refused(fn () => Books::posting()->reverseForDocument($draft, '2026-03-20', 'عكس', source('vouchers', 12)), 'validation_failed');
    $other = invoiceEntry([Books::line('1101', '5.00'), Books::line('4101', '0', '5.00')]);
    Books::refused(fn () => Books::posting()->reverseForDocument($other, '2026-03-09', 'عكس', source('vouchers', 13)), 'validation_failed', 'entry_date');
    Books::refused(fn () => Books::posting()->reverseForDocument($invoice, '2026-03-20', 'عكس', source('vouchers', 14)), 'already_reversed', status: 409);
});

it('an invoice\'s entry whose rounding line is above 0.05 is reversed line for line', function () {
    // 20 credits of 33.33 USD at 3.7055, 123.50 each, against 666.60 USD, 2,470.09: a rounding credit of 0.09 (decision 167).
    $invoice = invoiceEntry([Books::usd('1111', '666.60', '0', '3.7055'), ...array_fill(0, 20, Books::usd('4101', '0', '33.33', '3.7055'))]);
    $swapped = array_map(fn (array $row) => [$row['line_no'], $row['account_id'], $row['credit'], $row['debit'], $row['base_credit'], $row['base_debit']], rows($invoice));

    $reversal = Books::posting()->reverseForDocument($invoice, '2026-03-20', 'إلغاء الفاتورة', source('vouchers', 9));

    expect(array_map(fn (array $row) => [$row['line_no'], $row['account_id'], $row['debit'], $row['credit'], $row['base_debit'], $row['base_credit']], rows($reversal)))->toBe($swapped)
        ->and($swapped[21])->toBe([22, Books::acc('5302')->id, '0.0900', '0.0000', '0.0900', '0.0000'])
        ->and([$reversal->total_debit, $reversal->total_credit])->toBe(['2470.0900', '2470.0900'])
        ->and([balance('1111'), balance('4101'), balance('5302')])->toBe(['0.0000', '0.0000', '0.0000']);
});

it('a line whose account was switched off after posting is still reversed', function () {
    $cc = CostCenter::query()->where('code', '11')->firstOrFail();
    $original = posted([[...Books::line('5206', '100.00'), 'cost_center_id' => $cc->id], Books::line('1101', '0', '100.00')]);
    Books::acc('5206')->forceFill(['is_active' => false])->save();
    $cc->forceFill(['is_active' => false])->save();

    $reversal = Books::posting()->reverse($original, '2026-03-20', 'عكس');

    $first = $reversal->lines()->firstOrFail();
    expect($first->account_id)->toBe(Books::acc('5206')->id)
        ->and($first->cost_center_id)->toBe($cc->id)
        ->and($first->credit)->toBe('100.0000')
        ->and(balance('5206'))->toBe('0.0000');
});

it('the audit rows are reversed on the original and posted on the reversal', function () {
    $original = posted([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]);
    $since = (int) AuditLog::query()->max('id');

    $reversal = Books::posting()->reverse($original, '2026-03-20', 'عكس');

    $rows = AuditLog::query()->where('id', '>', $since)->where('auditable_type', 'journal_entries')->whereIn('event', ['reversed', 'posted', 'updated'])->get();
    $reversed = $rows->where('event', 'reversed')->sole();
    expect($rows)->toHaveCount(2)
        ->and($reversed->auditable_id)->toBe($original->id)
        ->and($reversed->old_values)->toBe(['status' => 'posted', 'reversed_by_id' => null])
        ->and($reversed->new_values)->toBe(['status' => 'reversed', 'reversed_by_id' => $reversal->id])
        ->and($rows->where('event', 'posted')->sole()->auditable_id)->toBe($reversal->id);
});
