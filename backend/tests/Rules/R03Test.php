<?php

namespace Tests\Rules\R03;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Enums\PeriodStatus;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Accounting\Services\YearCloseService;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Process\Pool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;
use Tests\Support\StarterPlan;

use function Pest\Laravel\actingAs;

/*
| R-03: a locked period accepts nothing; the year's closing entry is the one exception (docs/rules.md).
| PK-05-P3-03 starts the file with the service's case (PostingService::post); PK-05-P6-03 adds
| postNew, the draft save, the reversal, postClosing and the race of a post and a lock. The race runs
| real PHP processes (accounting:probe) that must see committed rows, so this file truncates instead
| of using RefreshDatabase's transaction, and empties the tables again after each test.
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

/**
 * $method $uri as the owner, checked to write no journal row; the company context set again after the request.
 *
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function api(string $method, string $uri, array $body = []): TestResponse
{
    /** @var User $owner */
    $owner = Auth::user();
    [$entries, $lines] = [JournalEntry::count(), JournalLine::count()];
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test
    $response = actingAs($owner, 'web')->json($method, $uri, $body);
    app(TenantContext::class)->set((int) $owner->tenant_id);
    Auth::setUser($owner);
    expect([JournalEntry::count(), JournalLine::count()])->toBe([$entries, $lines])->and(JournalWriteGuard::isOpen())->toBeFalse();

    return $response;
}

/**
 * The API's refusal of a locked period: 409 period_locked on entry_date.
 *
 * @param  TestResponse<Response>  $response
 */
function lockedAnswer(TestResponse $response): void
{
    $response->assertStatus(409)->assertJsonPath('code', 'period_locked');
    expect($response->json('errors'))->toHaveKey('entry_date');
}

/**
 * Runs accounting:probe once per call, each started at its own offset (milliseconds from now plus five seconds, so
 * every process has booted, even on a loaded runner), and returns each call's outcome ("posted JV-2026-00001", "locked 3",
 * "refused period_locked") and the milliseconds its call took, in the order given.
 *
 * @param  list<array{int, list<string>}>  $calls  [offset, [action, ...args, options]]
 * @return list<array{string, int}>
 */
function race(array $calls): array
{
    $tenant = (string) Auth::user()?->tenant_id;
    $startAt = (int) (microtime(true) * 1000) + 5000;
    $database = DB::connection()->getDatabaseName();
    $results = Process::pool(function (Pool $pool) use ($calls, $tenant, $startAt, $database) {
        foreach ($calls as [$offset, $call]) {
            $pool->path(base_path())->timeout(60)->env(['DB_DATABASE' => $database])->command([
                PHP_BINARY, 'artisan', 'accounting:probe', $call[0], $tenant, ...array_slice($call, 1), '--start-at='.($startAt + $offset),
            ]);
        }
    })->start()->wait();

    $outcomes = [];
    foreach ($results->collect() as $result) {
        if (! $result->successful() || preg_match('/^(posted|locked|refused) (\S+) (\d+)$/m', $result->output(), $line) !== 1) {
            throw new RuntimeException('accounting:probe failed: '.$result->errorOutput().$result->output());
        }
        $outcomes[] = [$line[1].' '.$line[2], (int) $line[3]];
    }

    return $outcomes;
}

function period(int $number): Period
{
    return Period::query()->where('number', $number)->firstOrFail();
}

/** A time that must be set (posted_at of a posted entry, locked_at of a locked period). */
function at(?Carbon $time): Carbon
{
    return $time ?? throw new RuntimeException('The time is not set.');
}

it('R-03 refuses a manual post dated in a locked March', function () {
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')], ['entry_date' => '2026-03-15']);
    Books::lockThrough(3);

    Books::refused(fn () => Books::posting()->post($draft), 'period_locked', 'entry_date', 409);
    expect($draft->refresh()->status)->toBe(JournalEntryStatus::Draft)->and($draft->period_id)->toBeNull();
});

it('R-03 refuses a post, a document post, a draft and a reversal dated in a locked period', function () {
    $lines = [Books::line('1101', '100.00'), Books::line('4101', '0', '100.00')];
    $original = Books::posting()->post(Books::draft($lines, ['entry_date' => '2026-03-05']));
    $draft = Books::draft($lines, ['entry_date' => '2026-03-15']);
    $april = Books::draft($lines, ['entry_date' => '2026-04-02']);
    Books::lockThrough(3);
    $body = fn (string $date) => [...Books::head(['entry_date' => $date]), 'lines' => $lines];

    // A manual post, through the API and the service.
    lockedAnswer(api('POST', "/api/v1/journal-entries/{$draft->id}/post"));
    Books::refused(fn () => Books::posting()->post($draft), 'period_locked', 'entry_date', 409);
    expect($draft->refresh()->status)->toBe(JournalEntryStatus::Draft)->and($draft->period_id)->toBeNull();

    // A document's entry (postNew), a sales invoice and the opening entry.
    foreach ([JournalEntryType::SalesInvoice, JournalEntryType::Opening] as $type) {
        Books::refused(fn () => Books::posting()->postNew(new EntryData($type, '2026-03-20', 'فاتورة', $lines)), 'period_locked', 'entry_date', 409);
    }

    // A draft: a new one, and an April draft moved into March, through the API and the service.
    lockedAnswer(api('POST', '/api/v1/journal-entries', $body('2026-03-20')));
    lockedAnswer(api('PUT', "/api/v1/journal-entries/{$april->id}", $body('2026-03-20')));
    Books::refused(fn () => Books::draft($lines, ['entry_date' => '2026-03-20']), 'period_locked', 'entry_date', 409);
    Books::refused(fn () => Books::posting()->saveDraft(Books::head(['entry_date' => '2026-03-20']), $lines, $april), 'period_locked', 'entry_date', 409);
    expect($april->refresh()->entry_date->format('Y-m-d'))->toBe('2026-04-02');

    // A reversal dated in March, through the API and the service; dated in April it passes.
    lockedAnswer(api('POST', "/api/v1/journal-entries/{$original->id}/reverse", ['entry_date' => '2026-03-31', 'description' => 'عكس']));
    Books::refused(fn () => Books::posting()->reverse($original, '2026-03-31', 'عكس'), 'period_locked', 'entry_date', 409);
    expect($original->refresh()->status)->toBe(JournalEntryStatus::Posted)
        ->and(Books::posting()->reverse($original, '2026-04-01', 'عكس')->period_id)->toBe(period(4)->id);
});

it('R-03 only the closing entry passes a locked period', function () {
    $sale = Books::posting()->post(Books::draft([Books::line('1101', '1000.00'), Books::line('4101', '0', '1000.00')], ['entry_date' => '2026-12-01']));
    $lines = [Books::line('1101', '100.00'), Books::line('4101', '0', '100.00')];
    $draft = Books::draft($lines, ['entry_date' => '2026-12-31']);
    Books::lockThrough(12);

    // The last day of the year, where the closing entry goes: every other door is refused.
    Books::refused(fn () => Books::posting()->post($draft), 'period_locked', 'entry_date', 409);
    Books::refused(fn () => Books::posting()->reverse($sale, '2026-12-31', 'عكس'), 'period_locked', 'entry_date', 409);
    Books::refused(fn () => Books::draft($lines, ['entry_date' => '2026-12-31']), 'period_locked', 'entry_date', 409);
    foreach ([JournalEntryType::SalesInvoice, JournalEntryType::Opening] as $type) {
        Books::refused(fn () => Books::posting()->postNew(new EntryData($type, '2026-12-31', 'قيد', $lines)), 'period_locked', 'entry_date', 409);
    }

    $year = app(YearCloseService::class)->close(FiscalYear::query()->where('name', '2026')->sole());
    $closing = $year->closingEntry()->sole();
    expect($year->status)->toBe(FiscalYearStatus::Closed)
        ->and([$closing->type, $closing->status, $closing->entry_date->format('Y-m-d')])->toBe([JournalEntryType::Closing, JournalEntryStatus::Posted, '2026-12-31'])
        ->and($closing->period_id)->toBe(period(12)->id)
        ->and(period(12)->status)->toBe(PeriodStatus::Locked)
        ->and(at($closing->posted_at))->toBeGreaterThanOrEqual(at(period(12)->locked_at))
        ->and(JournalEntry::query()->where('entry_date', '2026-12-31')->where('status', '!=', 'draft')->pluck('type')->all())->toBe([JournalEntryType::Closing]);
    assertBooksClean(); // invariant 10 lets the closing entry through, and only it
});

it('R-03 a post and a lock at the same time never cross', function () {
    Books::lockThrough(2);
    $lines = [Books::line('1101', '100.00'), Books::line('4101', '0', '100.00')];

    // The lock first: it keeps its transaction 1,500 ms; the post starts 1,100 ms in, waits for it, then reads March locked.
    $march = Books::draft($lines, ['entry_date' => '2026-03-15']);
    [$lock, $post] = race([[0, ['lock', '2026', '3', '--hold=1500']], [1100, ['post', (string) $march->id]]]);
    expect([$lock[0], $post[0]])->toBe(['locked 3', 'refused period_locked'])
        ->and($post[1])->toBeGreaterThanOrEqual(200) // it waited for the lock, so the two overlapped
        ->and($march->refresh()->status)->toBe(JournalEntryStatus::Draft);

    // The post first: it keeps its transaction 1,500 ms; the lock starts 1,100 ms in and waits, so the post lands before it.
    $april = Books::draft($lines, ['entry_date' => '2026-04-15']);
    [$post, $lock] = race([[0, ['post', (string) $april->id, '--hold=1500']], [1100, ['lock', '2026', '4']]]);
    expect([$post[0], $lock[0]])->toBe(['posted JV-2026-00001', 'locked 4'])
        ->and($lock[1])->toBeGreaterThanOrEqual(200)
        ->and(at($april->refresh()->posted_at))->toBeLessThanOrEqual(at(period(4)->locked_at));

    // Both at once: either outcome, never a line after the lock.
    $may = Books::draft($lines, ['entry_date' => '2026-05-15']);
    [$post, $lock] = race([[0, ['post', (string) $may->id, '--hold=400']], [0, ['lock', '2026', '5', '--hold=400']]]);
    expect($lock[0])->toBe('locked 5')
        ->and($post[0])->toBeIn(['posted JV-2026-00002', 'refused period_locked']);

    assertBooksClean(); // invariant 10: no line in a locked period after its lock time
    expect(JournalEntry::query()->where('status', 'posted')->pluck('entry_date')->map->format('Y-m-d')->sort()->values()->all())
        ->toBe($post[0] === 'refused period_locked' ? ['2026-04-15'] : ['2026-04-15', '2026-05-15']);
});
