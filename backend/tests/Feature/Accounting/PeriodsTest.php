<?php

namespace Tests\Feature\Accounting\Periods;

use App\Modules\Accounting\Enums\PeriodStatus;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Period;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Support\TenantContext;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
| The periods of S2-04 (docs/packages/PK-04.md section 1, PK-04-P3-08): GET /api/v1/periods on
| periods.manage with drafts_count; POST /api/v1/periods/{id}/lock and /unlock on periods.lock. A
| period locks only when every earlier one of its year is locked, and only the last locked period of
| an open year unlocks (V-06, 409 period_lock_order), under the row locks of the year and its periods.
|
| The race test runs real PHP processes (accounting:probe, registered only in testing) that must see
| committed rows, so this file truncates instead of using RefreshDatabase's transaction, and empties
| the tables again after each test so later files start clean (as FiscalYearsTest).
*/

uses(DatabaseTruncation::class);

beforeEach(function () {
    Notification::fake();
    StarterPlan::restore(); // DatabaseTruncation emptied plans too (decision 96)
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

/** A company registered as S1-02 does it, with the year 2026 and its twelve periods; its owner. */
function company(string $email = 'owner@nour.test'): User
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => $email, 'password' => 'nour2026pass']);
    Auth::forgetGuards(); // registration signs its owner in
    send($owner, 'POST', '/api/v1/fiscal-years', ['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'])->assertCreated();

    return $owner;
}

/** @param  callable(): mixed  $fn */
function inCo(User $user, callable $fn): mixed
{
    return app(TenantContext::class)->run((int) $user->tenant_id, $fn);
}

function staff(User $owner, string $role): User
{
    return inCo($owner, fn () => User::factory()->role($role)->create(['email' => "{$role}.{$owner->tenant_id}@nour.test"]));
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function send(User $user, string $method, string $uri, array $body = []): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs($user, 'web')->json($method, $uri, $body);
}

/** The id of period $number of the year named $year. */
function period(User $owner, int $number, string $year = '2026'): int
{
    return inCo($owner, fn () => Period::query()->where('number', $number)
        ->whereHas('fiscalYear', fn ($years) => $years->where('name', $year))->sole()->id);
}

/** @return TestResponse<Response> */
function lock(User $user, int $number, string $year = '2026'): TestResponse
{
    return send($user, 'POST', '/api/v1/periods/'.period($user, $number, $year).'/lock');
}

/** @return TestResponse<Response> */
function unlock(User $user, int $number, string $year = '2026'): TestResponse
{
    return send($user, 'POST', '/api/v1/periods/'.period($user, $number, $year).'/unlock');
}

/** @return list<string> the status of each period of 2026, in order */
function statuses(User $owner): array
{
    return inCo($owner, fn () => Period::query()->orderBy('number')->pluck('status')->map->value->all());
}

/** @param  list<int>  $locked  the numbers of 2026's periods expected locked */
function expectLocked(User $owner, array $locked): void
{
    expect(statuses($owner))->toBe(array_map(fn (int $n) => in_array($n, $locked, true) ? 'locked' : 'open', range(1, 12)));
}

// The step's tests by name.

it('V-06 locks in order and unlocks only the last', function () {
    $owner = company();
    $accountant = staff($owner, 'accountant');

    // March before February: refused, nothing moves.
    lock($accountant, 3)->assertStatus(409)->assertJsonPath('code', 'period_lock_order')
        ->assertJsonPath('message', 'تُقفل الفترات بالترتيب، ولا يُفتح إلا آخر فترة مقفلة');
    expectLocked($owner, []);

    foreach ([1, 2, 3] as $number) {
        lock($accountant, $number)->assertOk()->assertJsonPath('data.number', $number)->assertJsonPath('data.status', 'locked')
            ->assertJsonPath('data.locked_by', ['id' => $accountant->id, 'name' => $accountant->name])
            ->assertJsonPath('data.drafts_count', 0);
    }
    expectLocked($owner, [1, 2, 3]);
    // A locked period is not locked again.
    lock($accountant, 2)->assertStatus(409)->assertJsonPath('code', 'period_lock_order');

    unlock($accountant, 2)->assertStatus(409)->assertJsonPath('code', 'period_lock_order');
    unlock($accountant, 4)->assertStatus(409)->assertJsonPath('code', 'period_lock_order');
    expectLocked($owner, [1, 2, 3]);

    unlock($accountant, 3)->assertOk()->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.locked_at', null)->assertJsonPath('data.locked_by', null);
    expectLocked($owner, [1, 2]);
    expect(inCo($owner, fn () => Period::query()->where('number', 3)->sole()->only(['locked_at', 'locked_by'])))
        ->toBe(['locked_at' => null, 'locked_by' => null]);

    // A closed year (V-07 locked every period first): its last locked period does not open, nor does an open one lock.
    $closed = inCo($owner, function () use ($owner) {
        $year = FiscalYear::factory()->create(['name' => '2025', 'start_date' => '2025-01-01', 'end_date' => '2025-02-28',
            'status' => 'closed', 'closed_at' => now(), 'closed_by' => $owner->id]);
        Period::factory()->for($year)->create(['number' => 1, 'name' => 'كانون الثاني 2025', 'start_date' => '2025-01-01', 'end_date' => '2025-01-31',
            'status' => 'locked', 'locked_at' => now(), 'locked_by' => $owner->id]);
        Period::factory()->for($year)->create(['number' => 2, 'name' => 'شباط 2025', 'start_date' => '2025-02-01', 'end_date' => '2025-02-28']);

        return $year;
    });
    unlock($accountant, 1, '2025')->assertStatus(409)->assertJsonPath('code', 'period_lock_order');
    lock($accountant, 2, '2025')->assertStatus(409)->assertJsonPath('code', 'period_lock_order');
    expect(inCo($owner, fn () => Period::query()->where('fiscal_year_id', $closed->id)->orderBy('number')->pluck('status')->map->value->all()))
        ->toBe(['locked', 'open']);
});

it('writes a locked and an unlocked audit row', function () {
    $owner = company();
    $january = period($owner, 1);
    $before = inCo($owner, fn () => AuditLog::query()->max('id'));

    lock($owner, 1)->assertOk();
    unlock($owner, 1)->assertOk();

    $rows = inCo($owner, fn () => AuditLog::query()->where('id', '>', $before)->orderBy('id')->get());
    expect($rows->map(fn (AuditLog $row) => [$row->event, $row->auditable_type, $row->auditable_id, $row->user_id])->all())
        ->toBe([['locked', 'periods', $january, $owner->id], ['unlocked', 'periods', $january, $owner->id]])
        ->and($rows[0]->old_values)->toBe(['status' => 'open', 'locked_at' => null, 'locked_by' => null])
        ->and($rows[0]->new_values['status'])->toBe('locked')
        ->and($rows[0]->new_values['locked_by'])->toBe($owner->id)
        ->and($rows[0]->new_values['locked_at'])->toBeString()
        ->and($rows[1]->old_values)->toBe($rows[0]->new_values)
        ->and($rows[1]->new_values)->toBe(['status' => 'open', 'locked_at' => null, 'locked_by' => null]);

    // A refusal writes nothing.
    lock($owner, 3)->assertStatus(409);
    expect(inCo($owner, fn () => AuditLog::query()->where('id', '>', $before)->count()))->toBe(2);
});

it('two locks of January at once leave one locked row and one refusal', function () {
    $owner = company();

    // Each probe holds its transaction 400 ms after its lock, so the second waits on the periods'
    // row locks: the wait shows the two really overlapped, and it then sees January locked.
    $startAt = (string) ((int) (microtime(true) * 1000) + 3000); // milliseconds
    $database = DB::connection()->getDatabaseName();
    $results = Process::pool(function (Pool $pool) use ($owner, $startAt, $database) {
        foreach ([1, 2] as $_) {
            $pool->path(base_path())->timeout(60)->env(['DB_DATABASE' => $database])->command([
                PHP_BINARY, 'artisan', 'accounting:probe', 'lock', (string) $owner->tenant_id, '2026', '1',
                '--hold=400', "--start-at={$startAt}",
            ]);
        }
    })->start()->wait();

    $lines = [];
    foreach ($results->collect() as $result) {
        if (! $result->successful()) {
            throw new RuntimeException('accounting:probe failed: '.$result->errorOutput().$result->output());
        }
        if (preg_match('/^(locked|refused) (\S+) (\d+)$/m', $result->output(), $line) !== 1) {
            throw new RuntimeException('accounting:probe printed no outcome: '.$result->output());
        }
        // "locked <number>" or "refused <code>", and the milliseconds the call took.
        $lines[] = [$line[1].' '.$line[2], (int) $line[3]];
    }
    $outcomes = array_column($lines, 0);
    sort($outcomes);

    expect($outcomes)->toBe(['locked 1', 'refused period_lock_order'])
        ->and(max(0, ...array_column($lines, 1)))->toBeGreaterThanOrEqual(200)
        ->and(statuses($owner))->toBe(['locked', ...array_fill(0, 11, 'open')])
        ->and(inCo($owner, fn () => Period::query()->where('number', 1)->value('locked_by')))->toBe($owner->id)
        ->and(inCo($owner, fn () => AuditLog::query()->where('event', 'locked')->count()))->toBe(1);
});

/**
 * Locks January of 2026 over the API while accounting:probe runs each of $commands: the lock holds the year from 500 ms before
 * the first starts, and writes its audit row, which needs the company row, 700 ms after. Each runs once (--attempts=1), so a
 * deadlock fails it. Returns each outcome, all of which waited for the lock.
 *
 * @param  list<list<string>>  $commands  the action, then its arguments, each started 300 ms after the one before
 * @return list<string>
 */
function besideLock(User $owner, array $commands): array
{
    $startAt = (int) (microtime(true) * 1000) + 4000; // milliseconds
    $until = fn (int $at) => usleep(max(0, $at - (int) (microtime(true) * 1000)) * 1000);
    $probes = array_map(fn (array $command, int $n) => Process::path(base_path())->timeout(60)->env(['DB_DATABASE' => DB::connection()->getDatabaseName()])
        ->start([PHP_BINARY, 'artisan', 'accounting:probe', $command[0], (string) $owner->tenant_id, ...array_slice($command, 1),
            '--attempts=1', '--start-at='.($startAt + 300 * $n)]), $commands, array_keys($commands));
    try {
        Event::listen('eloquent.creating: '.AuditLog::class, fn () => $until($startAt + 700));
        $until($startAt - 500);
        lock($owner, 1)->assertOk();
    } finally {
        $results = array_map(fn ($probe) => $probe->wait(), $probes); // never leave a probe running into the next test
    }

    return array_map(function (ProcessResult $result): string {
        if (! $result->successful() || preg_match('/^(\S+ \S+) (\d+)$/m', $result->output(), $line) !== 1) {
            throw new RuntimeException('accounting:probe failed: '.$result->errorOutput().$result->output());
        }
        expect((int) $line[2])->toBeGreaterThan(200);

        return $line[1];
    }, $results);
}

it('a year closed, deleted or created while a period of it is locked waits for the lock (decision 163)', function (string $outcome, string ...$command) {
    $owner = company();

    expect(besideLock($owner, [array_values($command)]))->toBe([$outcome])
        ->and(inCo($owner, fn () => Period::query()->where('status', PeriodStatus::Locked)->count()))->toBe(1);
})->with([
    'close' => ['refused year_close_blocked', 'close', '2026'], // eleven periods are still open
    'delete' => ['refused has_history', 'delete-year', '2026'], // decision 86
    'create' => ['created 2', 'create-year', '2027', '2027-01-01', '2027-12-31'],
]);

it('a period locked beside a post and a cash box\'s save: neither is rolled back (decision 163)', function () {
    $owner = company();
    Auth::setUser($owner);
    $draft = inCo($owner, function () {
        Books::acc('1107')->forceFill(['currency_id' => Books::cur('ILS')->id])->save();

        return Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]);
    });

    expect(besideLock($owner, [['post', (string) $draft->id], ['create-cash-box', '1107']]))->toBe(['posted JV-2026-00001', 'created 1'])
        ->and(statuses($owner))->toBe(['locked', ...array_fill(0, 11, 'open')]);
});

// The list, the rules around it, and who may call.

it('lists a year\'s periods in order with who locked them and drafts_count', function () {
    $owner = company();
    lock($owner, 1)->assertOk();
    $year = inCo($owner, fn () => FiscalYear::query()->where('name', '2026')->sole()->id);

    $response = send($owner, 'GET', '/api/v1/periods?filter[fiscal_year_id]='.$year)->assertOk();
    expect($response->json('data'))->toHaveCount(12)
        ->and(array_column($response->json('data'), 'number'))->toBe(range(1, 12))
        ->and(array_keys($response->json('data.0')))->toBe(['id', 'fiscal_year_id', 'number', 'name', 'start_date', 'end_date',
            'status', 'locked_at', 'locked_by', 'drafts_count'])
        ->and($response->json('data.0'))->toMatchArray(['fiscal_year_id' => $year, 'name' => 'كانون الثاني 2026', 'start_date' => '2026-01-01',
            'end_date' => '2026-01-31', 'status' => 'locked', 'locked_by' => ['id' => $owner->id, 'name' => 'سامي خليل'], 'drafts_count' => 0])
        ->and($response->json('data.1'))->toMatchArray(['name' => 'شباط 2026', 'status' => 'open', 'locked_at' => null, 'locked_by' => null])
        ->and($response->json('meta'))->toBeNull();

    send($owner, 'GET', '/api/v1/periods')->assertStatus(422)->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['filter.fiscal_year_id']]);
    send($owner, 'GET', '/api/v1/periods?filter[fiscal_year_id]=x')->assertStatus(422);
    send($owner, 'GET', '/api/v1/periods?filter[fiscal_year_id]=999999')->assertOk()->assertJsonPath('data', []);
});

it('lets the owner and the accountant lock, and refuses data entry and the viewer', function () {
    $owner = company();
    $year = inCo($owner, fn () => FiscalYear::query()->where('name', '2026')->sole()->id);

    foreach (['data_entry', 'viewer'] as $role) {
        $user = staff($owner, $role);
        // The viewer reads the periods for the reports' «هذه الفترة» (reports.view, PK-05-P3-10), never locks them.
        $list = send($user, 'GET', '/api/v1/periods?filter[fiscal_year_id]='.$year);
        $role === 'viewer' ? $list->assertOk()->assertJsonCount(12, 'data') : $list->assertForbidden()->assertJsonPath('code', 'forbidden');
        lock($user, 1)->assertForbidden()->assertJsonPath('code', 'forbidden');
        unlock($user, 1)->assertForbidden()->assertJsonPath('code', 'forbidden');
    }
    expectLocked($owner, []);
    lock(staff($owner, 'accountant'), 1)->assertOk();
    unlock($owner, 1)->assertOk();
});

it('answers 404 for another company\'s period and never moves its periods', function () {
    $owner = company();
    $other = company('owner@other.test');

    send($other, 'POST', '/api/v1/periods/'.period($owner, 1).'/lock')->assertNotFound();
    send($other, 'POST', '/api/v1/periods/'.period($owner, 1).'/unlock')->assertNotFound();
    lock($other, 1)->assertOk();
    expectLocked($owner, []);
    expectLocked($other, [1]);
});
