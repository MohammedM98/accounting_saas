<?php

namespace Tests\Rules\R01;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\User;
use App\Support\Money;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;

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

/**
 * POST /api/v1/journal-entries/{id}/post as the owner, checked to write no row; the company context set again after the request.
 *
 * @return TestResponse<Response>
 */
function postThroughApi(JournalEntry $draft): TestResponse
{
    /** @var User $owner */
    $owner = Auth::user();
    [$entries, $lines] = [JournalEntry::count(), JournalLine::count()];
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test
    $response = actingAs($owner, 'web')->postJson("/api/v1/journal-entries/{$draft->id}/post");
    app(TenantContext::class)->set((int) $owner->tenant_id);
    Auth::setUser($owner);
    // A refusal writes nothing and leaves the guard closed.
    expect([JournalEntry::count(), JournalLine::count()])->toBe([$entries, $lines])->and(JournalWriteGuard::isOpen())->toBeFalse();

    return $response;
}

/**
 * A sales invoice's entry for postNew (a document's type; the source is left out, postNew does not read it).
 *
 * @param  array<int, array<string, mixed>>  $lines
 */
function invoiceEntry(array $lines): EntryData
{
    return new EntryData(JournalEntryType::SalesInvoice, '2026-03-10', 'فاتورة مبيعات', $lines);
}

it('R-01 refuses 100 against 99.99 through the API and the service', function () {
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '99.99')]);

    postThroughApi($draft)->assertStatus(422)->assertJsonPath('code', 'entry_unbalanced')->assertJsonValidationErrors(['lines']);
    Books::refused(fn () => Books::posting()->post($draft), 'entry_unbalanced', 'lines');
    expect($draft->refresh()->status)->toBe(JournalEntryStatus::Draft)->and($draft->number)->toBeNull();

    // The model: a line of 0.01 added to a balanced posted entry, even inside the guard, is refused (R-02's draft check).
    $entry = Books::posting()->post(Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]));
    Books::refused(fn () => JournalWriteGuard::run(fn () => (new JournalLine)->forceFill([
        'journal_entry_id' => $entry->id, 'line_no' => 3, 'account_id' => Books::acc('3101')->id, 'currency_id' => Books::cur('ILS')->id,
        'exchange_rate' => '1', 'debit' => '0', 'credit' => '0.01', 'base_debit' => '0', 'base_credit' => '0.01',
    ])->save()), 'entry_not_draft', status: 409);
});

it('R-01 refuses a one-line entry', function () {
    $draft = Books::draft([Books::line('1101', '100.00')]);

    postThroughApi($draft)->assertStatus(422)->assertJsonPath('code', 'entry_too_few_lines')->assertJsonValidationErrors(['lines']);
    Books::refused(fn () => Books::posting()->post($draft), 'entry_too_few_lines', 'lines');
    Books::refused(fn () => Books::posting()->postNew(invoiceEntry([Books::line('1101', '100.00')])), 'entry_too_few_lines', 'lines');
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

it('R-01 the database refuses changed totals and zero totals on a posted entry', function () {
    // Raw SQL, as someone with database access would write it: the CHECK journal_entries_balanced_check refuses unequal and
    // zero totals (equal totals changed together, or a line's base amount, pass it: owner point 7, a trigger for PK-12),
    // so the row stays as posted and the books are whole after the test (no books-unchecked group).
    $entry = Books::posting()->post(Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]));
    $raw = fn (string $sql) => fn () => DB::update($sql, [$entry->id]);

    expect($raw('UPDATE journal_entries SET total_debit = 200 WHERE id = ?'))->toThrow(QueryException::class, 'journal_entries_balanced_check')
        ->and($raw('UPDATE journal_entries SET total_credit = 99.9999 WHERE id = ?'))->toThrow(QueryException::class, 'journal_entries_balanced_check')
        ->and($raw('UPDATE journal_entries SET total_debit = 0, total_credit = 0 WHERE id = ?'))->toThrow(QueryException::class, 'journal_entries_balanced_check')
        ->and($raw('UPDATE journal_entries SET total_debit = -5, total_credit = -5 WHERE id = ?'))->toThrow(QueryException::class, 'journal_entries_balanced_check');

    // A draft with zero totals is allowed; posting it by hand without totals is not.
    $draft = Books::draft([Books::line('1101', '5.00'), Books::line('3101', '0', '5.00')]);
    expect(fn () => DB::update("UPDATE journal_entries SET status = 'posted', number = 'JV-2026-09999', fiscal_year_id = ?, period_id = ? WHERE id = ?",
        [$entry->fiscal_year_id, $entry->period_id, $draft->id]))->toThrow(QueryException::class, 'journal_entries_balanced_check');

    $entry->refresh();
    $draft->refresh();
    expect([$entry->total_debit, $entry->total_credit])->toBe(['100.0000', '100.0000'])
        ->and($draft->status)->toBe(JournalEntryStatus::Draft)->and($draft->number)->toBeNull();
});

it('R-01 postNew of a document cannot skip the balance', function () {
    Books::refused(fn () => Books::posting()->postNew(invoiceEntry([Books::line('1101', '100.00'), Books::line('4101', '0', '99.99')])),
        'entry_unbalanced', 'lines');
    Books::refused(fn () => Books::posting()->postNew(invoiceEntry([Books::usd('1111', '100.00', '0', '3.70'), Books::line('4101', '0', '369.94')])),
        'entry_unbalanced', 'lines');
    // Zero totals: every line of zero is refused before the balance (V-10's line_amount_invalid).
    Books::refused(fn () => Books::posting()->postNew(invoiceEntry([Books::line('1101', '0'), Books::line('4101', '0', '0')])), 'line_amount_invalid', 'lines.0.debit');

    $entry = Books::posting()->postNew(invoiceEntry([Books::line('1101', '100.00'), Books::line('4101', '0', '100.00')]));
    expect($entry->type)->toBe(JournalEntryType::SalesInvoice)->and([$entry->total_debit, $entry->total_credit])->toBe(['100.0000', '100.0000']);
});

it('R-01 the limit grows with the lines of an invoice\'s or a return\'s entry only', function () {
    // 20 lines: 100.00 USD at 3.70 (370.00), 18 credits of 1.00 and one of 352.00 less $apart. Half an agora a line is 0.10.
    $lines = fn (string $apart) => [Books::usd('1111', '100.00', '0', '3.70'), ...array_fill(0, 18, Books::line('4101', '0', '1.00')),
        Books::line('4101', '0', Money::sub('352.00', $apart))];
    $post = fn (JournalEntryType $type, string $apart) => Books::posting()->postNew(new EntryData($type, '2026-03-10', 'قيد مستند', $lines($apart)));

    foreach ([JournalEntryType::SalesInvoice, JournalEntryType::PurchaseInvoice, JournalEntryType::SalesReturn, JournalEntryType::PurchaseReturn] as $type) {
        $entry = $post($type, '0.10');
        $rounding = $entry->lines()->where('account_id', Books::acc('5302')->id)->sole();
        expect([$rounding->line_no, $rounding->base_debit, $rounding->base_credit, $entry->total_debit, $entry->total_credit])
            ->toBe([21, '0.0000', '0.1000', '370.0000', '370.0000']);
        Books::refused(fn () => $post($type, '0.11'), 'entry_unbalanced', 'lines');
    }

    // Every other entry keeps 0.05, however many lines: posted from a draft, by the preview, or as another document's.
    foreach ([JournalEntryType::Opening, JournalEntryType::Receipt, JournalEntryType::Payment, JournalEntryType::Cheque] as $type) {
        Books::refused(fn () => $post($type, '0.06'), 'entry_unbalanced', 'lines');
    }
    $manual = Books::draft($lines('0.06'));
    postThroughApi($manual)->assertStatus(422)->assertJsonPath('code', 'entry_unbalanced');
    expect(Books::posting()->preview($lines('0.06'))->balanced)->toBeFalse()->and(Books::posting()->preview($lines('0.05'))->balanced)->toBeTrue()
        ->and(Books::posting()->post(Books::draft($lines('0.05')))->total_credit)->toBe('370.0000');
});
