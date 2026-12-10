<?php

namespace Tests\Unit\Accounting\PostingServicePost;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Accounting\Services\ExchangeRateService;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Process\Pool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\Support\Books;
use Tests\Support\Locks;
use Tests\Support\StarterPlan;

/*
| PostingService::post, postNew and postClosing (docs/packages/PK-05.md section 1, PK-05-P3-03): the
| posting examples of section 2, the order of the contract (the draft read again, the year and period
| of its date, LineRules at posting, at least two lines, EntryCalculator and the rounding line, the
| JV number, the head posted, one audit row posted) and the lock order of decision 94. The race of two
| posts runs real PHP processes (accounting:probe) that must see committed rows, so this file truncates
| instead of using RefreshDatabase's transaction, and empties the tables again after each test.
*/

uses(DatabaseTruncation::class);

beforeEach(function () {
    Notification::fake();
    StarterPlan::restore(); // DatabaseTruncation emptied plans too (decision 96)
    Books::company();
});

afterEach(function () {
    app(TenantContext::class)->clear();
    Schema::withoutForeignKeyConstraints(function () {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table !== 'migrations') {
                DB::table($table)->truncate();
            }
        }
    });
    StarterPlan::restore(); // every database has the registration plan (decision 96)
});

function owner(): User
{
    /** @var User */
    return Auth::user();
}

function nextNumber(): int
{
    return (int) DocumentSequence::query()->where('document_type', 'journal_entry')->where('series', '2026')->value('next_number');
}

/**
 * @param  array<int, array<string, mixed>>  $lines
 */
function opening(array $lines, string $date = '2026-03-10', JournalEntryType $type = JournalEntryType::Opening): EntryData
{
    return new EntryData($type, $date, 'أرصدة افتتاحية', $lines);
}

/** @return array<int, array{string, string, string, string, string, string}> account code, currency, rate, debit, credit and base debit/credit of each line */
function booked(JournalEntry $entry): array
{
    return $entry->lines()->get()->map(fn (JournalLine $l) => [
        $l->account()->firstOrFail()->code, $l->currency()->firstOrFail()->code, $l->exchange_rate, $l->debit.'/'.$l->credit, $l->base_debit, $l->base_credit,
    ])->values()->all();
}

// The posting examples of section 2.

it('an unbalanced draft is refused with entry_unbalanced and stays a draft with no number', function () {
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '90.00')]);

    Books::refused(fn () => Books::posting()->post($draft), 'entry_unbalanced', 'lines');

    $draft->refresh();
    expect($draft->status)->toBe(JournalEntryStatus::Draft)->and($draft->number)->toBeNull()
        ->and($draft->lines()->pluck('base_debit')->all())->toBe(['0.0000', '0.0000']);
});

it('a one-line draft is refused with entry_too_few_lines', function () {
    $draft = Books::draft([Books::line('1101', '100.00')]);

    Books::refused(fn () => Books::posting()->post($draft), 'entry_too_few_lines', 'lines');
});

it('posts 1,000.00 against 1,000.00 as JV-2026-00001 in period 3 with one audit row posted', function () {
    $draft = Books::draft([Books::line('1101', '1000.00'), Books::line('3101', '0', '1000.00')]);

    $entry = Books::posting()->post($draft);

    $posted = AuditLog::query()->where('auditable_type', 'journal_entries')->where('event', 'posted')->get();
    $row = $posted->firstOrFail();
    expect($entry->number)->toBe('JV-2026-00001')
        ->and($entry->period?->number)->toBe(3)
        ->and($entry->total_debit)->toBe('1000.0000')
        ->and($entry->total_credit)->toBe('1000.0000')
        ->and($posted)->toHaveCount(1)
        ->and($row->auditable_id)->toBe($entry->id)
        ->and($row->new_values)->toMatchArray(['status' => 'posted', 'number' => 'JV-2026-00001'])
        // The post is audited as posted, not also as updated.
        ->and(AuditLog::query()->where('auditable_type', 'journal_entries')->where('event', 'updated')->count())->toBe(0);
});

it('the preview of USD 100.00 at 3.70 against ILS 370.00 has no rounding line', function () {
    $totals = Books::posting()->preview([Books::usd('1111', '100.00', '0', '3.70'), Books::line('3101', '0', '370.00')]);

    expect($totals->lines[0]['base_debit'])->toBe('370.0000')
        ->and($totals->difference)->toBe('0.0000')
        ->and($totals->roundingLine)->toBeNull()
        ->and(JournalEntry::count())->toBe(0);
});

it('USD 100.00 against 33.33, 33.33 and 33.34 at 3.7055 posts a rounding credit of 0.01 on 5302', function () {
    $draft = Books::draft([Books::usd('1111', '100.00', '0', '3.7055'), Books::usd('1111', '0', '33.33', '3.7055'),
        Books::usd('1111', '0', '33.33', '3.7055'), Books::usd('1111', '0', '33.34', '3.7055')]);

    $entry = Books::posting()->post($draft);

    expect(booked($entry))->toBe([
        ['1111', 'USD', '3.70550000', '100.0000/0.0000', '370.5500', '0.0000'],
        ['1111', 'USD', '3.70550000', '0.0000/33.3300', '0.0000', '123.5000'],
        ['1111', 'USD', '3.70550000', '0.0000/33.3300', '0.0000', '123.5000'],
        ['1111', 'USD', '3.70550000', '0.0000/33.3400', '0.0000', '123.5400'],
        ['5302', 'ILS', '1.00000000', '0.0000/0.0100', '0.0000', '0.0100'],
    ])->and($entry->total_debit)->toBe('370.5500')->and($entry->total_credit)->toBe('370.5500');
});

it('USD 100.00 at 3.70 against ILS 369.94 is refused and against 369.99 posts with 0.01', function () {
    $off = Books::draft([Books::usd('1111', '100.00', '0', '3.70'), Books::line('3101', '0', '369.94')]);
    $e = Books::refused(fn () => Books::posting()->post($off), 'entry_unbalanced', 'lines');

    $close = Books::draft([Books::usd('1111', '100.00', '0', '3.70'), Books::line('3101', '0', '369.99')]);
    $entry = Books::posting()->post($close);

    expect($e->errors['lines'][0])->toBeString()
        ->and(booked($entry)[2])->toBe(['5302', 'ILS', '1.00000000', '0.0000/0.0100', '0.0000', '0.0100'])
        ->and($entry->total_debit)->toBe('370.0000');
});

it('an ILS line sent with rate 2 is posted at rate 1', function () {
    $entry = Books::posting()->postNew(opening([Books::line('1101', '50.00', '0', ['exchange_rate' => '2']), Books::line('3101', '0', '50.00')]));

    expect(booked($entry)[0])->toBe(['1101', 'ILS', '1.00000000', '50.0000/0.0000', '50.0000', '0.0000']);
});

it('a draft saved before March was locked is refused with period_locked', function () {
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')], ['entry_date' => '2026-03-15']);
    Books::lockThrough(3);

    Books::refused(fn () => Books::posting()->post($draft), 'period_locked', 'entry_date', 409);
});

// The named cases of PK-05-P3-03.

it('sets fiscal_year_id, period_id, number, totals, posted_by and posted_at', function () {
    Carbon::setTestNow('2026-03-11 09:30:00');
    $draft = Books::draft([Books::line('1101', '250.00'), Books::line('5206', '50.00'), Books::line('3101', '0', '300.00')]);

    $locks = Locks::during(fn () => Books::posting()->post($draft));
    $entry = $draft->refresh();

    expect($entry->status)->toBe(JournalEntryStatus::Posted)
        ->and($entry->fiscal_year_id)->toBe(FiscalYear::query()->value('id'))
        ->and($entry->period_id)->toBe(Period::query()->where('number', 3)->value('id'))
        ->and($entry->number)->toBe('JV-2026-00001')
        ->and($entry->total_debit)->toBe('300.0000')
        ->and($entry->total_credit)->toBe('300.0000')
        ->and($entry->posted_by)->toBe(owner()->id)
        ->and($entry->posted_at?->toDateTimeString())->toBe('2026-03-11 09:30:00')
        ->and($entry->lines()->pluck('base_debit')->all())->toBe(['250.0000', '50.0000', '0.0000'])
        ->and($entry->lines()->pluck('base_credit')->all())->toBe(['0.0000', '0.0000', '300.0000'])
        ->and(nextNumber())->toBe(2)
        ->and(JournalWriteGuard::isOpen())->toBeFalse();

    // Decision 94: the company FOR SHARE, the draft FOR UPDATE, the year FOR SHARE, the period FOR UPDATE, then the sequence.
    Locks::assertCompanyFirst($locks, 'journal_entries');
    $tables = array_map(fn (string $sql) => preg_match('/from `(\w+)`/', $sql, $m) === 1 ? $m[1] : '', $locks);
    $order = array_values(array_unique(array_filter($tables, fn (string $t) => in_array($t, ['tenants', 'fiscal_years', 'periods', 'document_sequences'], true))));
    expect($order)->toBe(['tenants', 'fiscal_years', 'periods', 'document_sequences'])
        ->and(array_search('fiscal_years', $tables, true))->toBeGreaterThan(1) // after the draft, the second lock
        ->and(collect($locks)->first(fn (string $sql) => str_contains($sql, 'from `periods`')))->toEndWith('for update')
        ->and(collect($locks)->first(fn (string $sql) => str_contains($sql, 'from `fiscal_years`')))->toEndWith('lock in share mode');

    // postNew has no draft: the company, then the year, the period and the sequence.
    $locks = Locks::during(fn () => Books::posting()->postNew(opening([Books::line('1101', '5.00'), Books::line('3101', '0', '5.00')])));
    $tables = array_map(fn (string $sql) => preg_match('/from `(\w+)`/', $sql, $m) === 1 ? $m[1] : '', $locks);
    expect($locks[0] ?? '')->toStartWith('select `id` from `tenants`')->toEndWith('lock in share mode')
        ->and(array_values(array_unique(array_filter($tables, fn (string $t) => $t !== 'journal_entries'))))
        ->toBe(['tenants', 'fiscal_years', 'periods', 'document_sequences']);
});

it('R-01 refuses one line and any difference of base-currency lines', function () {
    Books::refused(fn () => Books::posting()->postNew(opening([Books::line('1101', '100.00')])), 'entry_too_few_lines', 'lines');
    $e = Books::refused(fn () => Books::posting()->postNew(opening([Books::line('1101', '100.00'), Books::line('3101', '0', '99.99')])),
        'entry_unbalanced', 'lines');

    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '99.99')]);
    Books::refused(fn () => Books::posting()->post($draft), 'entry_unbalanced', 'lines');

    // All in the base currency: no rounding line, even for 0.01.
    expect($e->status)->toBe(422)->and($draft->lines()->count())->toBe(2)
        ->and(JournalLine::query()->where('account_id', Books::acc('5302')->id)->count())->toBe(0);
});

it('R-01 adds one rounding line at rate 1 for 0.01', function () {
    $entry = Books::posting()->postNew(opening([Books::usd('1111', '0', '100.00', '3.70'), Books::line('3101', '370.01', '0')]));

    $rounding = $entry->lines()->where('account_id', Books::acc('5302')->id)->sole(); // one line only
    expect($rounding->line_no)->toBe(3)
        ->and($rounding->currency_id)->toBe(Books::cur('ILS')->id)
        ->and($rounding->exchange_rate)->toBe('1.00000000')
        ->and([$rounding->debit, $rounding->credit, $rounding->base_debit, $rounding->base_credit])
        ->toBe(['0.0000', '0.0100', '0.0000', '0.0100'])
        ->and($entry->total_debit)->toBe('370.0100')->and($entry->total_credit)->toBe('370.0100');
});

it('R-03 refuses a locked period and a closed year', function () {
    $lines = [Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')];
    $march = Books::draft($lines, ['entry_date' => '2026-03-15']);
    Books::lockThrough(3);

    Books::refused(fn () => Books::posting()->post($march), 'period_locked', 'entry_date', 409);
    Books::refused(fn () => Books::posting()->postNew(opening($lines, '2026-02-01')), 'period_locked', 'entry_date', 409);
    Books::refused(fn () => Books::posting()->postNew(opening($lines, '2025-12-15')), 'date_outside_fiscal_year', 'entry_date');

    $april = Books::draft($lines, ['entry_date' => '2026-04-15']);
    FiscalYear::query()->firstOrFail()->forceFill(['status' => FiscalYearStatus::Closed, 'closed_at' => now(), 'closed_by' => owner()->id])->save();

    Books::refused(fn () => Books::posting()->post($april), 'year_closed', 'entry_date', 409);
    expect(nextNumber())->toBe(1);
});

it('R-03 postClosing passes the locked last period and postNew refuses type closing', function () {
    $lines = [Books::line('4101', '100.00'), Books::line('3103', '0', '100.00')];
    $year = FiscalYear::query()->firstOrFail();
    Books::lockThrough(12);

    $entry = Books::posting()->postClosing($year, $lines);

    expect($entry->type)->toBe(JournalEntryType::Closing)
        ->and($entry->status)->toBe(JournalEntryStatus::Posted)
        ->and($entry->entry_date->toDateString())->toBe('2026-12-31')
        ->and($entry->period?->number)->toBe(12)
        ->and($entry->branch_id)->toBeNull()
        ->and([$entry->source_type, $entry->source_id])->toBe(['fiscal_years', $year->id])
        ->and($entry->number)->toBe('JV-2026-00001');

    // The locked period passes, a closed year does not.
    $year->forceFill(['status' => FiscalYearStatus::Closed, 'closed_at' => now(), 'closed_by' => owner()->id])->save();
    Books::refused(fn () => Books::posting()->postClosing($year, $lines), 'year_closed', 'entry_date', 409);

    foreach ([JournalEntryType::Closing, JournalEntryType::Manual, JournalEntryType::Reversal] as $type) {
        expect(fn () => Books::posting()->postNew(opening($lines, '2026-12-31', $type)))->toThrow(LogicException::class);
    }
    expect(JournalEntry::count())->toBe(1)->and(JournalWriteGuard::isOpen())->toBeFalse();
});

it('R-05 refuses a line whose account became a group after the draft was saved', function () {
    $draft = Books::draft([Books::line('5206', '100.00'), Books::line('3101', '0', '100.00')]);
    Books::acc('5206')->forceFill(['is_group' => true])->save();

    Books::refused(fn () => Books::posting()->post($draft), 'account_not_postable', 'lines.0.account_id');
    expect($draft->refresh()->status)->toBe(JournalEntryStatus::Draft);
});

it('V-04 refuses a line whose account was switched off after the draft was saved with account_inactive', function () {
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('5206', '0', '100.00')]);
    Books::acc('5206')->forceFill(['is_active' => false])->save();

    Books::refused(fn () => Books::posting()->post($draft), 'account_inactive', 'lines.1.account_id');
});

it('a draft posted twice at once is posted once and the second answers entry_not_draft', function () {
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]);

    // Each probe holds its transaction 400 ms after the post, so the second waits on the draft's row
    // lock: the wait shows the two really overlapped, and it then reads the entry as posted.
    $startAt = (string) ((int) (microtime(true) * 1000) + 3000);
    $database = DB::connection()->getDatabaseName();
    $results = Process::pool(function (Pool $pool) use ($draft, $startAt, $database) {
        foreach ([1, 2] as $_) {
            $pool->path(base_path())->timeout(60)->env(['DB_DATABASE' => $database])->command([
                PHP_BINARY, 'artisan', 'accounting:probe', 'post', (string) $draft->tenant_id, (string) $draft->id,
                '--hold=400', "--start-at={$startAt}",
            ]);
        }
    })->start()->wait();

    $lines = [];
    foreach ($results->collect() as $result) {
        if (! $result->successful() || preg_match('/^(posted|refused) (\S+) (\d+)$/m', $result->output(), $line) !== 1) {
            throw new RuntimeException('accounting:probe failed: '.$result->errorOutput().$result->output());
        }
        $lines[] = [$line[1].' '.$line[2], (int) $line[3]];
    }
    $outcomes = array_column($lines, 0);
    sort($outcomes);

    expect($outcomes)->toBe(['posted JV-2026-00001', 'refused entry_not_draft'])
        ->and(max(0, ...array_column($lines, 1)))->toBeGreaterThanOrEqual(200)
        ->and(nextNumber())->toBe(2)
        ->and($draft->refresh()->lines()->count())->toBe(2)
        ->and(AuditLog::query()->where('event', 'posted')->count())->toBe(1);
});

it('R-06 base amounts are written once', function () {
    app(ExchangeRateService::class)->create(['currency_id' => Books::cur('USD')->id, 'rate_date' => '2026-03-10', 'rate' => '3.70'], owner());
    $draft = Books::draft([Books::usd('1111', '100.00', '0', '3.70'), Books::line('3101', '0', '370.00')]);
    $entry = Books::posting()->post($draft);

    app(ExchangeRateService::class)->update(ExchangeRate::query()->firstOrFail(), ['rate' => '3.80']);
    app(ExchangeRateService::class)->create(['currency_id' => Books::cur('USD')->id, 'rate_date' => '2026-03-11', 'rate' => '3.90'], owner());
    Books::refused(fn () => Books::posting()->post($draft), 'entry_not_draft', null, 409);

    expect(booked($entry->refresh())[0])->toBe(['1111', 'USD', '3.70000000', '100.0000/0.0000', '370.0000', '0.0000'])
        ->and($entry->total_debit)->toBe('370.0000')
        ->and(nextNumber())->toBe(2);
});

it('R-07 a refused post gives no number and does not move next_number', function () {
    $unbalanced = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '90.00')]);
    Books::refused(fn () => Books::posting()->post($unbalanced), 'entry_unbalanced');

    // A fault after the lines, the number and the posted head are written: nothing stays, the guard is closed.
    Event::listen('eloquent.updated: '.JournalEntry::class, fn () => throw new RuntimeException('the disk is full'));
    expect(fn () => Books::posting()->postNew(opening([Books::line('1101', '10.00'), Books::line('3101', '0', '10.00')])))
        ->toThrow(RuntimeException::class, 'the disk is full');

    expect(nextNumber())->toBe(1)
        ->and(JournalEntry::query()->whereNotNull('number')->count())->toBe(0)
        ->and(JournalEntry::count())->toBe(1)
        ->and(AuditLog::query()->where('event', 'posted')->count())->toBe(0)
        ->and(JournalWriteGuard::isOpen())->toBeFalse()
        ->and($unbalanced->refresh()->number)->toBeNull();
});

it('post runs config/posting_checks.php with the draft\'s head and refuses on its answer', function () {
    $seen = [];
    app()->instance('test.posting_check', function (array $head, array $lines, JournalEntryType $type) use (&$seen): array {
        $seen = $head;

        return [$type->value, count($lines)] === ['manual', 2] ? ['lines.0.account_id' => 'validation_failed'] : [];
    });
    config(['posting_checks' => ['test.posting_check']]);
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')], ['reference' => 'R-9']);

    Books::refused(fn () => Books::posting()->post($draft), 'validation_failed', 'lines.0.account_id');
    expect($seen)->toMatchArray(['entry_date' => '2026-03-10', 'description' => 'قيد يدوي', 'reference' => 'R-9'])
        ->and($seen['branch_id'] ?? null)->not->toBeNull();
});
