<?php

namespace Tests\Unit\Accounting\CashBoxNotNegative;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\CashAccount;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Books;
use Tests\Support\Locks;

/*
| The PostingService part of V-29 (docs/packages/PK-06.md section 1, PK-06-P3-07): an entry that
| credits the ledger account of a cash box is refused with 409 cash_box_negative when the box would
| end any day from the entry's date onward below zero, the balance before that date counted; a bank
| is never checked. post, postNew, reverse and reverseForDocument all run it, under a lock on the
| cash account taken after the period and before the number (decision 94). The company of section 2:
| Books' company, the box "الصندوق الرئيسي" on 1101 limited to ILS, the bank "بنك فلسطين" on 1111
| limited to USD, and the box "صندوق المحل" on 1108 limited to ILS. The race is PK-06-P6-02's.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
    $ils = Books::cur('ILS')->id;
    Books::acc('1101')->forceFill(['currency_id' => $ils])->save();
    Account::create(['parent_id' => Books::acc('11')->id, 'code' => '1108', 'name_ar' => 'صندوق المحل', 'type' => 'asset',
        'normal_balance' => 'debit', 'level' => 3, 'currency_id' => $ils]);
    CashAccount::create(['type' => 'cash', 'name' => 'الصندوق الرئيسي', 'account_id' => Books::acc('1101')->id, 'currency_id' => $ils]);
    CashAccount::create(['type' => 'bank', 'name' => 'بنك فلسطين', 'account_id' => Books::acc('1111')->id, 'currency_id' => Books::cur('USD')->id]);
    CashAccount::create(['type' => 'cash', 'name' => 'صندوق المحل', 'account_id' => Books::acc('1108')->id, 'currency_id' => $ils]);
});

afterEach(fn () => app(TenantContext::class)->clear());

/** A manual draft of $amount into (debit) or out of (credit) $box against 3101, dated $date. */
function move(string $box, string $amount, bool $in, string $date): JournalEntry
{
    $lines = $in ? [Books::line($box, $amount), Books::line('3101', '0', $amount)] : [Books::line('3101', $amount), Books::line($box, '0', $amount)];

    return Books::draft($lines, ['entry_date' => $date]);
}

function posted(string $box, string $amount, bool $in, string $date): JournalEntry
{
    return Books::posting()->post(move($box, $amount, $in, $date));
}

function refusedPost(JournalEntry $draft): void
{
    Books::refused(fn () => Books::posting()->post($draft), 'cash_box_negative', status: 409);
    expect($draft->refresh()->status)->toBe(JournalEntryStatus::Draft)->and($draft->number)->toBeNull();
}

/** A document of $table with $id, standing in for PK-07 and PK-08's models. */
function source(string $table, int $id): Model
{
    $model = new class extends Model {};
    $model->setTable($table)->forceFill(['id' => $id]);
    $model->exists = true;

    return $model;
}

function nextNumber(): int
{
    return (int) DocumentSequence::query()->where('document_type', 'journal_entry')->where('series', '2026')->value('next_number');
}

it('refuses a credit of 600 from a box holding 500', function () {
    posted('1101', '500.00', true, '2026-03-10');

    refusedPost(move('1101', '600.00', false, '2026-03-12'));
    // postNew runs the same check: a document's entry paying 600.00 out of the box.
    Books::refused(fn () => Books::posting()->postNew(new EntryData(JournalEntryType::Payment, '2026-03-12', 'سند صرف',
        [Books::line('3101', '600.00'), Books::line('1101', '0', '600.00')], source: source('vouchers', 3))), 'cash_box_negative', status: 409);

    $entry = posted('1101', '400.00', false, '2026-03-12');
    expect($entry->status)->toBe(JournalEntryStatus::Posted);
    // Down to zero exactly is allowed; one agora more is not.
    posted('1101', '100.00', false, '2026-03-12');
    refusedPost(move('1101', '0.01', false, '2026-03-31'));
});

it('refuses a back-dated credit that makes a later day negative', function () {
    posted('1101', '500.00', true, '2026-03-10');
    posted('1101', '400.00', false, '2026-03-20');

    // 15/03 itself would end at 200.00, but 20/03 would end at −200.00.
    refusedPost(move('1101', '300.00', false, '2026-03-15'));
    // 100.00 leaves 20/03 at zero.
    expect(posted('1101', '100.00', false, '2026-03-15')->status)->toBe(JournalEntryStatus::Posted);
    // A credit dated before every line of the box: that day alone would end below zero.
    refusedPost(move('1101', '1.00', false, '2026-03-01'));
});

it('counts the balance before the entry\'s date', function () {
    posted('1101', '500.00', true, '2026-03-01');
    posted('1101', '200.00', true, '2026-03-05');

    // 700.00 is in before 10/03: all of it may go out, not a fils more.
    refusedPost(move('1101', '700.01', false, '2026-03-10'));
    posted('1101', '700.00', false, '2026-03-10');

    // A debit on the same day as the credit counts for that day: 300.00 in and 300.00 out on 15/03.
    posted('1101', '300.00', true, '2026-03-15');
    expect(posted('1101', '300.00', false, '2026-03-15')->status)->toBe(JournalEntryStatus::Posted);
    // A draft's lines never count: a draft of 1,000.00 in does not cover a credit.
    move('1101', '1000.00', true, '2026-03-16');
    refusedPost(move('1101', '0.01', false, '2026-03-16'));
    // A line on another box never counts for this one.
    posted('1108', '50.00', true, '2026-03-16');
    refusedPost(move('1101', '0.01', false, '2026-03-17'));
});

it('accepts the same credit on a bank', function () {
    posted('1101', '500.00', true, '2026-03-10');
    posted('1101', '400.00', false, '2026-03-20');

    // The bank holds nothing; 300.00 out of it on 15/03 posts, and it may stay below zero.
    $entry = Books::posting()->post(Books::draft([Books::line('3101', '1110.00'), Books::usd('1111', '0', '300.00', '3.7')],
        ['entry_date' => '2026-03-15']));
    expect($entry->status)->toBe(JournalEntryStatus::Posted);
    // An account that is no cash account at all is not checked either.
    expect(posted('1106', '50.00', false, '2026-03-15')->status)->toBe(JournalEntryStatus::Posted);
});

it('a reversal that credits the box is checked', function () {
    $receipt = posted('1101', '500.00', true, '2026-03-10');
    posted('1101', '400.00', false, '2026-03-20');

    Books::refused(fn () => Books::posting()->reverse($receipt, '2026-03-25', 'عكس'), 'cash_box_negative', status: 409);
    expect($receipt->refresh()->status)->toBe(JournalEntryStatus::Posted);
    // The reversal's own lines are counted once: with 400.00 more in, the box ends at zero and the reversal posts.
    posted('1101', '400.00', true, '2026-03-21');
    expect(Books::posting()->reverse($receipt, '2026-03-25', 'عكس')->status)->toBe(JournalEntryStatus::Posted);

    // reverseForDocument too: a document's receipt of 200.00, then 150.00 out, then the receipt undone.
    $doc = Books::posting()->postNew(new EntryData(JournalEntryType::Receipt, '2026-04-01', 'سند قبض',
        [Books::line('1108', '200.00'), Books::line('3101', '0', '200.00')], source: source('vouchers', 1)));
    posted('1108', '150.00', false, '2026-04-02');
    Books::refused(fn () => Books::posting()->reverseForDocument($doc, '2026-04-03', 'عكس', source('vouchers', 2)), 'cash_box_negative', status: 409);
    // A reversal that debits the box (undoing a payment) is never refused.
    $payment = JournalEntry::query()->where('entry_date', '2026-04-02')->firstOrFail();
    expect(Books::posting()->reverse($payment, '2026-04-03', 'عكس')->status)->toBe(JournalEntryStatus::Posted);
    // With the 150.00 back, the box holds 200.00 and the document's receipt is undone (its pair cancels in invariant 7).
    expect(Books::posting()->reverseForDocument($doc, '2026-04-04', 'عكس', source('vouchers', 2))->status)->toBe(JournalEntryStatus::Posted);
});

it('a refused post gives no number and leaves the guard closed', function () {
    posted('1101', '500.00', true, '2026-03-10');
    $before = nextNumber();

    refusedPost(move('1101', '600.00', false, '2026-03-12'));

    expect(nextNumber())->toBe($before)
        ->and(JournalEntry::query()->where('status', JournalEntryStatus::Posted)->count())->toBe(1);
    // The cash account's lock went with the rolled-back transaction: the next post takes it and numbers on.
    expect(posted('1101', '500.00', false, '2026-03-12')->number)->toBe('JV-2026-00002');
});

it('an entry that only debits the box takes no lock', function () {
    $tables = fn (array $locks) => array_map(fn (string $sql) => preg_match('/from `(\w+)`/', $sql, $m) === 1 ? $m[1] : '', $locks);

    $locks = Locks::during(fn () => posted('1101', '500.00', true, '2026-03-10'));
    expect($tables($locks))->not->toContain('cash_accounts');
    $locks = Locks::during(fn () => posted('1108', '500.00', true, '2026-03-10'));
    expect($tables($locks))->not->toContain('cash_accounts');

    // A credit of both boxes and the bank: their three ledgers FOR SHARE, then the two boxes' cash accounts FOR UPDATE,
    // by id ascending, after the period and before the sequence (decisions 94 and 144); the bank is no box.
    $draft = Books::draft([Books::line('3101', '1110.00'), Books::line('1108', '0', '10.00'), Books::line('1101', '0', '10.00'),
        Books::usd('1111', '0', '300.00', '3.7'), Books::line('3101', '20.00')]);
    $locks = Locks::during(fn () => Books::posting()->post($draft));
    $order = array_values(array_unique(array_filter($tables($locks),
        fn (string $t) => in_array($t, ['tenants', 'fiscal_years', 'periods', 'accounts', 'cash_accounts', 'document_sequences'], true))));
    $of = fn (string $table) => array_values(array_filter($locks, fn (string $sql) => str_contains($sql, "from `{$table}`")));
    expect($order)->toBe(['tenants', 'fiscal_years', 'periods', 'accounts', 'cash_accounts', 'document_sequences'])
        ->and($of('accounts'))->toHaveCount(1)
        ->and($of('accounts')[0])->toEndWith('order by `id` asc lock in share mode')
        ->and($of('cash_accounts'))->toHaveCount(1)
        ->and($of('cash_accounts')[0])->toEndWith('order by `id` asc for update');
});

it('another company\'s lines never count for the box', function () {
    $context = app(TenantContext::class);
    [$ours, $owner] = [$context->id(), User::query()->firstOrFail()];
    // Another company with its own box on its 1101 holding 1,000.00 in March.
    Books::company('owner@noor.test');
    $ils = Books::cur('ILS')->id;
    Books::acc('1101')->forceFill(['currency_id' => $ils])->save();
    CashAccount::create(['type' => 'cash', 'name' => 'الصندوق الرئيسي', 'account_id' => Books::acc('1101')->id, 'currency_id' => $ils]);
    posted('1101', '1000.00', true, '2026-03-10');

    $context->set($ours);
    Auth::setUser($owner);
    refusedPost(move('1101', '0.01', false, '2026-03-12'));
});
