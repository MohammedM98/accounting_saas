<?php

namespace Tests\Feature\Accounting\FiscalYears;

use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\Accounting\Services\PeriodLockService;
use App\Modules\Accounting\Services\PostingService;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Support\DocumentSequences;
use App\Support\Exceptions\ApiException;
use App\Support\Sequence;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;
use Tests\Support\StarterPlan;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
| The fiscal years of S2-04 (docs/packages/PK-04.md section 1, PK-04-P3-07): GET /api/v1/fiscal-years
| for every user of the company, with meta.next_year (decision 82); POST and DELETE on periods.manage.
| A new year makes its monthly periods, named by month and calendar year (decision 81), and its seven
| numbering rows in one transaction under the company's lock (V-05); a year whose series gave a number
| is never deleted (R-12). The numbering list answers the year that contains today (decision 71).
|
| The race test runs real PHP processes (accounting:probe, registered only in testing) that must see
| committed rows, so this file truncates instead of using RefreshDatabase's transaction, and empties
| the tables again after each test so later files start clean (as R07Test).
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

/** A company registered as S1-02 does it; its owner. */
function company(string $email = 'owner@nour.test'): User
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => $email, 'password' => 'nour2026pass']);
    Auth::forgetGuards(); // registration signs its owner in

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

/** @return TestResponse<Response> */
function createYear(User $user, string $name, string $start, string $end): TestResponse
{
    return send($user, 'POST', '/api/v1/fiscal-years', ['name' => $name, 'start_date' => $start, 'end_date' => $end]);
}

function year(User $owner, string $name): FiscalYear
{
    return inCo($owner, fn () => FiscalYear::query()->where('name', $name)->sole());
}

/** @return list<array{int, string, string, string, string}> number, name, start, end, status of the year's periods */
function periodsOf(User $owner, string $name): array
{
    return inCo($owner, fn () => Period::query()->where('fiscal_year_id', year($owner, $name)->id)->orderBy('number')->get()
        ->map(fn (Period $p) => [$p->number, $p->name, $p->start_date->toDateString(), $p->end_date->toDateString(), $p->status->value])->all());
}

/** @return array<string, int> document type => next_number of the series */
function sequencesOf(User $owner, string $series): array
{
    return inCo($owner, fn () => DocumentSequence::query()->where('series', $series)->pluck('next_number', 'document_type')->all());
}

function startMonth(User $owner, int $month): void
{
    inCo($owner, fn () => TenantSetting::query()->where('key', 'fiscal_year_start_month')->update(['value' => json_encode($month)]));
}

const MONTHS_2026 = ['كانون الثاني', 'شباط', 'آذار', 'نيسان', 'أيار', 'حزيران', 'تموز', 'آب', 'أيلول', 'تشرين الأول', 'تشرين الثاني', 'كانون الأول'];

// The step's tests by name.

it('V-05 refuses overlapping years and makes gap-free periods', function () {
    $owner = company();
    createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated();

    createYear($owner, '2026/2027', '2026-06-01', '2027-05-31')->assertStatus(422)
        ->assertJsonPath('code', 'fiscal_year_overlap')->assertJsonPath('errors.start_date.0', 'السنة المالية تتداخل مع سنة موجودة');
    createYear($owner, '2027', '2027-01-01', '2028-01-31')->assertStatus(422)
        ->assertJsonPath('code', 'fiscal_year_invalid_range')->assertJsonStructure(['errors' => ['end_date']]);
    createYear($owner, '2027', '2027-01-15', '2027-12-31')->assertStatus(422)
        ->assertJsonPath('code', 'fiscal_year_invalid_range')->assertJsonStructure(['errors' => ['end_date']]);
    // A year that ends before the previous one starts overlaps too, and one that only touches it does not.
    createYear($owner, '2025b', '2025-07-01', '2026-01-31')->assertStatus(422)->assertJsonPath('code', 'fiscal_year_overlap');
    createYear($owner, '2025', '2025-07-01', '2025-12-31')->assertCreated();

    $periods = periodsOf($owner, '2026');
    expect($periods)->toHaveCount(12)
        ->and($periods[0][2])->toBe('2026-01-01')
        ->and($periods[11][3])->toBe('2026-12-31');
    foreach (array_slice($periods, 1) as $i => $period) {
        expect($period[2])->toBe(CarbonImmutable::parse($periods[$i][3])->addDay()->toDateString());
    }
    expect(inCo($owner, fn () => FiscalYear::query()->count()))->toBe(2);
});

it('V-05 refuses a year before a closed year', function () {
    // Decision 136: posting into a year before a closed one would change what its closing entry carried, and a closed year never reopens.
    $owner = company();
    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');
    lockYear($owner, '2026');
    send($owner, 'POST', "/api/v1/fiscal-years/{$id}/close")->assertOk();
    $rows = fn () => inCo($owner, fn () => [FiscalYear::query()->count(), Period::query()->count(), DocumentSequence::query()->count()]);
    $before = $rows();

    createYear($owner, '2025', '2025-01-01', '2025-12-31')->assertStatus(422)
        ->assertJsonPath('code', 'fiscal_year_before_closed')->assertJsonPath('errors.start_date.0', 'لا تبدأ سنة مالية جديدة قبل نهاية سنة مُقفلة');
    expect($rows())->toBe($before);

    createYear($owner, '2027', '2027-01-01', '2027-12-31')->assertCreated();
    expect($rows())->toBe([$before[0] + 1, $before[1] + 12, $before[2] + 7]);
});

it('Given a new company, when the owner creates 2026 from 01/01/2026 to 31/12/2026, then it has 12 open periods joined day to day (February from 01/02/2026 to 28/02/2026) and seven sequences JV, SI, PI, SR, PR, RV, PV for series 2026, each at next_number 1', function () {
    $owner = company();

    $year = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()
        ->assertJsonPath('data.name', '2026')->assertJsonPath('data.start_date', '2026-01-01')->assertJsonPath('data.end_date', '2026-12-31')
        ->assertJsonPath('data.status', 'open')->assertJsonPath('data.closed_at', null)->assertJsonPath('data.closed_by', null)
        ->assertJsonPath('data.closing_entry', null)->assertJsonCount(12, 'data.periods')
        ->assertJsonPath('data.periods.1.name', 'شباط 2026')->assertJsonPath('data.periods.1.start_date', '2026-02-01')
        ->assertJsonPath('data.periods.1.end_date', '2026-02-28')->assertJsonPath('data.periods.1.status', 'open')
        ->json('data');

    $expected = [];
    foreach (range(1, 12) as $n) {
        $start = sprintf('2026-%02d-01', $n);
        $expected[] = [$n, MONTHS_2026[$n - 1].' 2026', $start, date('Y-m-t', (int) strtotime($start)), 'open'];
    }
    expect(periodsOf($owner, '2026'))->toBe($expected)
        ->and(array_column($year['periods'], 'number'))->toBe(range(1, 12))
        ->and(sequencesOf($owner, '2026'))->toEqualCanonicalizing(array_fill_keys(array_keys(DocumentSequences::PREFIXES), 1))
        ->and(inCo($owner, fn () => DocumentSequence::query()->where('series', '2026')->orderBy('id')->pluck('prefix')->all()))
        ->toBe(['JV', 'SI', 'PI', 'SR', 'PR', 'RV', 'PV'])
        ->and(inCo($owner, fn () => DocumentSequence::query()->where('series', '2026')->pluck('padding')->unique()->all()))->toBe([5])
        ->and(inCo($owner, fn () => AuditLog::query()->where('auditable_type', 'fiscal_years')->where('event', 'created')->count()))->toBe(1);
});

it('Given 2026 exists, when a year from 01/06/2026 is saved, then it is refused with fiscal_year_overlap; when 01/01/2027 to 31/01/2028 (13 months) is saved, then it is refused with fiscal_year_invalid_range; when a year starts on 15/01/2027, then it is refused with fiscal_year_invalid_range', function () {
    $owner = company();
    createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated();

    createYear($owner, '2026b', '2026-06-01', '2027-05-31')->assertStatus(422)->assertJsonPath('code', 'fiscal_year_overlap');
    createYear($owner, '2027', '2027-01-01', '2028-01-31')->assertStatus(422)->assertJsonPath('code', 'fiscal_year_invalid_range')
        ->assertJsonPath('errors.end_date.0', 'السنة المالية تبدأ أول الشهر وتنتهي آخره ولا تزيد على 12 شهراً');
    createYear($owner, '2027', '2027-01-15', '2027-12-31')->assertStatus(422)->assertJsonPath('code', 'fiscal_year_invalid_range');

    expect(inCo($owner, fn () => FiscalYear::query()->pluck('name')->all()))->toBe(['2026'])
        ->and(inCo($owner, fn () => Period::query()->count()))->toBe(12)
        ->and(inCo($owner, fn () => DocumentSequence::query()->count()))->toBe(7);
});

it('Given a year from 01/07/2026 to 30/06/2027 (no other year), when it is created, then period 8 runs from 01/02/2027 to 28/02/2027', function () {
    $owner = company();

    createYear($owner, '2026/2027', '2026-07-01', '2027-06-30')->assertCreated()->assertJsonCount(12, 'data.periods');

    $periods = periodsOf($owner, '2026/2027');
    expect($periods[7])->toBe([8, 'شباط 2027', '2027-02-01', '2027-02-28', 'open'])
        ->and($periods[0])->toBe([1, 'تموز 2026', '2026-07-01', '2026-07-31', 'open'])
        ->and($periods[6][1])->toBe('كانون الثاني 2027')
        ->and(array_keys(sequencesOf($owner, '2026/2027')))->toHaveCount(7);
});

it('Given 2026 has given no number, when it is deleted, then its 12 periods and seven sequences go with it; given Sequence::next(\'journal_entry\', \'2026\') has run once, when it is deleted, then it is refused with has_history', function () {
    $owner = company();
    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');

    send($owner, 'DELETE', "/api/v1/fiscal-years/{$id}")->assertOk()->assertExactJson(['data' => ['deleted' => true]]);
    expect(inCo($owner, fn () => [FiscalYear::query()->count(), Period::query()->count(), DocumentSequence::query()->count()]))->toBe([0, 0, 0])
        ->and(inCo($owner, fn () => AuditLog::query()->where('auditable_type', 'fiscal_years')->where('event', 'deleted')->count()))->toBe(1);

    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');
    inCo($owner, fn () => DB::transaction(fn () => app(Sequence::class)->next('journal_entry', '2026')));

    send($owner, 'DELETE', "/api/v1/fiscal-years/{$id}")->assertStatus(409)->assertJsonPath('code', 'has_history');
    expect(inCo($owner, fn () => [FiscalYear::query()->count(), Period::query()->count(), DocumentSequence::query()->count()]))->toBe([1, 12, 7]);
})->group('books-unchecked'); // takes numbers with no document (books:check query 9; docs/tests.md section 6)

it('the numbering list answers the year that contains today', function () {
    $owner = company();
    travelTo('2026-03-15 09:00:00');

    // No year yet: an empty list (the numbering tab's empty state), never the calendar year.
    send($owner, 'GET', '/api/v1/document-sequences')->assertOk()->assertExactJson(['data' => []]);

    createYear($owner, '2025/2026', '2025-07-01', '2026-06-30')->assertCreated();
    createYear($owner, '2026/2027', '2026-07-01', '2027-06-30')->assertCreated();
    inCo($owner, fn () => DB::transaction(fn () => app(Sequence::class)->next('journal_entry', '2025/2026')));

    expect(send($owner, 'GET', '/api/v1/document-sequences')->assertOk()->json('data.0.example'))->toBe('JV-2025/2026-00002');
    // The last day of a year in the company's time zone (Asia/Hebron, UTC+3 in summer): 30/06 21:30 UTC is already 1 July there.
    travelTo('2026-06-30 20:30:00');
    expect(send($owner, 'GET', '/api/v1/document-sequences')->json('data.0.example'))->toBe('JV-2025/2026-00002');
    travelTo('2026-06-30 21:30:00');
    expect(send($owner, 'GET', '/api/v1/document-sequences')->json('data.0.example'))->toBe('JV-2026/2027-00001');
    // After the last year: empty again; a series asked by name still answers.
    travelTo('2027-08-01 09:00:00');
    send($owner, 'GET', '/api/v1/document-sequences')->assertOk()->assertExactJson(['data' => []]);
    expect(send($owner, 'GET', '/api/v1/document-sequences?filter[series]=2026/2027')->json('data'))->toHaveCount(7);
})->group('books-unchecked'); // takes numbers with no document (books:check query 9; docs/tests.md section 6)

it('proposes the next year from the start month', function () {
    $owner = company();
    startMonth($owner, 7);
    travelTo('2026-03-15 09:00:00');

    // No year: the latest 1 July on or before today, so today falls in it.
    send($owner, 'GET', '/api/v1/fiscal-years')->assertOk()->assertJsonPath('data', [])
        ->assertJsonPath('meta.next_year', ['name' => '2025', 'start_date' => '2025-07-01', 'end_date' => '2026-06-30']);

    // After 2026 from January with start month 7: a bridging year to the next 1 July.
    startMonth($owner, 1);
    createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated();
    startMonth($owner, 7);
    send($owner, 'GET', '/api/v1/fiscal-years')
        ->assertJsonPath('meta.next_year', ['name' => '2027', 'start_date' => '2027-01-01', 'end_date' => '2027-06-30']);

    // Then twelve months from 1 July; a name taken gives "start year/end year".
    createYear($owner, '2027', '2027-01-01', '2027-06-30')->assertCreated();
    send($owner, 'GET', '/api/v1/fiscal-years')
        ->assertJsonPath('meta.next_year', ['name' => '2027/2028', 'start_date' => '2027-07-01', 'end_date' => '2028-06-30']);

    // Back to start month 1 after that bridging year: 2027 is taken and the year ends in 2027, so no name is proposed (decision 87).
    startMonth($owner, 1);
    send($owner, 'GET', '/api/v1/fiscal-years')
        ->assertJsonPath('meta.next_year', ['name' => '', 'start_date' => '2027-07-01', 'end_date' => '2027-12-31']);
    startMonth($owner, 7);

    // Read over all the company's years, whatever the list's filter.
    send($owner, 'GET', '/api/v1/fiscal-years?filter[status]=closed')->assertJsonPath('data', [])
        ->assertJsonPath('meta.next_year', ['name' => '2027/2028', 'start_date' => '2027-07-01', 'end_date' => '2028-06-30']);
    // Start month 1 (the default) and no year: the calendar year of today.
    $other = company('owner@other.test');
    send($other, 'GET', '/api/v1/fiscal-years')
        ->assertJsonPath('meta.next_year', ['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
});

it('two creations of the same year at once make one year', function () {
    $owner = company();

    // Each probe holds its transaction 400 ms after the year is made, so the second waits on the
    // company's lock: the wait shows the two really overlapped, and it then sees the first year.
    $startAt = (string) ((int) (microtime(true) * 1000) + 3000); // milliseconds
    $database = DB::connection()->getDatabaseName();
    $results = Process::pool(function (Pool $pool) use ($owner, $startAt, $database) {
        foreach ([1, 2] as $_) {
            $pool->path(base_path())->timeout(60)->env(['DB_DATABASE' => $database])->command([
                PHP_BINARY, 'artisan', 'accounting:probe', 'create-year', (string) $owner->tenant_id, '2026', '2026-01-01', '2026-12-31',
                '--hold=400', "--start-at={$startAt}",
            ]);
        }
    })->start()->wait();

    $lines = [];
    foreach ($results->collect() as $result) {
        if (! $result->successful()) {
            throw new RuntimeException('accounting:probe failed: '.$result->errorOutput().$result->output());
        }
        if (preg_match('/^(created|refused) (\S+) (\d+)$/m', $result->output(), $line) !== 1) {
            throw new RuntimeException('accounting:probe printed no outcome: '.$result->output());
        }
        // "created id" or "refused <code>", and the milliseconds the call took.
        $lines[] = [$line[1].' '.($line[1] === 'refused' ? $line[2] : 'id'), (int) $line[3]];
    }
    $outcomes = array_column($lines, 0);
    sort($outcomes);

    expect($outcomes)->toBe(['created id', 'refused fiscal_year_overlap'])
        ->and(max(0, ...array_column($lines, 1)))->toBeGreaterThanOrEqual(200)
        ->and(inCo($owner, fn () => [FiscalYear::query()->count(), Period::query()->count(), DocumentSequence::query()->count()]))->toBe([1, 12, 7]);
});

// The review's cases.

it('refuses to delete a year with a locked period (decision 86)', function () {
    $owner = company();
    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');
    inCo($owner, fn () => Period::query()->where('fiscal_year_id', $id)->where('number', 1)->sole()
        ->forceFill(['status' => 'locked', 'locked_at' => now(), 'locked_by' => $owner->id])->save());

    send($owner, 'DELETE', "/api/v1/fiscal-years/{$id}")->assertStatus(409)->assertJsonPath('code', 'has_history');
    expect(inCo($owner, fn () => [FiscalYear::query()->count(), Period::query()->count(), DocumentSequence::query()->count()]))->toBe([1, 12, 7]);
});

it('a number taken while the year is deleted refuses the delete', function () {
    $owner = company();
    createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated();

    // The number starts first and holds its row lock 400 ms; the delete starts 150 ms later and must
    // wait for it, then see the number given. Without the delete's locks it would remove the series.
    $at = (int) (microtime(true) * 1000) + 3000;
    $database = DB::connection()->getDatabaseName();
    $results = Process::pool(function (Pool $pool) use ($owner, $at, $database) {
        foreach ([['next-number', 'journal_entry', '2026', $at], ['delete-year', '2026', $at + 150]] as $call) {
            $start = array_pop($call);
            $pool->path(base_path())->timeout(60)->env(['DB_DATABASE' => $database])->command([
                PHP_BINARY, 'artisan', 'accounting:probe', $call[0], (string) $owner->tenant_id, ...array_slice($call, 1),
                '--hold=400', "--start-at={$start}",
            ]);
        }
    })->start()->wait();
    $outputs = array_map(fn ($result) => $result->successful() ? trim($result->output()) : throw new RuntimeException(
        'accounting:probe failed: '.$result->errorOutput().$result->output()), array_values($results->collect()->all()));

    expect($outputs[0])->toStartWith('numbered JV-2026-00001 ')
        ->and($outputs[1])->toStartWith('refused has_history ')
        ->and((int) explode(' ', $outputs[1])[2])->toBeGreaterThanOrEqual(150)
        ->and(inCo($owner, fn () => [FiscalYear::query()->count(), Period::query()->count(), DocumentSequence::query()->count()]))->toBe([1, 12, 7]);
})->group('books-unchecked'); // takes numbers with no document (books:check query 9; docs/tests.md section 6)

it('deleting a fiscal year takes the company lock first, as creating one does', function () {
    $owner = company();
    createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated();

    // Another connection holds the company's row, as a create does: the delete must wait on it before
    // it locks the year, its periods and its sequences, so the two never lock in crossed orders
    // (finding 9 of the audit). With a one-second wait the delete gives up instead of passing it.
    config(['database.connections.holder' => config('database.connections.mysql')]);
    $holder = DB::connection('holder');
    $holder->beginTransaction();
    $holder->table('tenants')->where('id', $owner->tenant_id)->lockForUpdate()->first();
    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    try {
        expect(fn () => inCo($owner, fn () => app(FiscalYearService::class)->delete(year($owner, '2026'))))
            ->toThrow(QueryException::class, 'Lock wait timeout');
    } finally {
        DB::statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        $holder->rollBack();
        DB::purge('holder');
    }

    expect(inCo($owner, fn () => [FiscalYear::query()->count(), Period::query()->count(), DocumentSequence::query()->count()]))->toBe([1, 12, 7]);
});

it('a year saved while a later year closes waits for the close and is refused', function () {
    $owner = company();
    createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated();
    lockYear($owner, '2026');

    // A probe closes 2026 and keeps its transaction 1,500 ms; 2025 is saved 500 ms into that hold. The save waits on the
    // company's row the close holds (decision 136), then sees 2026 closed and refuses: no year slips in before a year
    // that is closing meanwhile.
    $startAt = (int) (microtime(true) * 1000) + 3000; // milliseconds
    $database = DB::connection()->getDatabaseName();
    $close = Process::path(base_path())->timeout(60)->env(['DB_DATABASE' => $database])->start([
        PHP_BINARY, 'artisan', 'accounting:probe', 'close', (string) $owner->tenant_id, '2026', '--hold=1500', "--start-at={$startAt}",
    ]);
    usleep(max(0, $startAt + 500 - (int) (microtime(true) * 1000)) * 1000);
    $asked = hrtime(true);
    $save = createYear($owner, '2025', '2025-01-01', '2025-12-31');
    $waited = intdiv(hrtime(true) - $asked, 1_000_000);
    $result = $close->wait();

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->toStartWith('closed 2026')
        ->and($save->status())->toBe(422)
        ->and($save->json('code'))->toBe('fiscal_year_before_closed')
        ->and($waited)->toBeGreaterThanOrEqual(500)
        ->and(inCo($owner, fn () => FiscalYear::query()->pluck('status', 'name')->map->value->all()))->toBe(['2026' => 'closed']);
});

// The rest of the contract.

it('lists the years newest first with the list fields, filtered by status and paged', function () {
    $owner = company();
    createYear($owner, '2025', '2025-01-01', '2025-12-31')->assertCreated();
    createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated();
    createYear($owner, '2027', '2027-01-01', '2027-06-30')->assertCreated();
    inCo($owner, fn () => year($owner, '2025')->forceFill(['status' => 'closed', 'closed_at' => '2026-01-20 10:00:00', 'closed_by' => $owner->id])->save());

    $rows = send($owner, 'GET', '/api/v1/fiscal-years')->assertOk()
        ->assertJsonPath('meta.page', 1)->assertJsonPath('meta.total', 3)->json('data');
    expect(array_column($rows, 'name'))->toBe(['2027', '2026', '2025'])
        ->and(array_keys($rows[0]))->toBe(['id', 'name', 'start_date', 'end_date', 'status', 'closed_at', 'closed_by', 'closing_entry'])
        ->and($rows[2]['closed_by'])->toBe(['id' => $owner->id, 'name' => 'سامي خليل'])
        ->and($rows[2]['status'])->toBe('closed');

    expect(array_column(send($owner, 'GET', '/api/v1/fiscal-years?sort=start_date')->json('data'), 'name'))->toBe(['2025', '2026', '2027'])
        ->and(array_column(send($owner, 'GET', '/api/v1/fiscal-years?filter[status]=open')->json('data'), 'name'))->toBe(['2027', '2026'])
        ->and(array_column(send($owner, 'GET', '/api/v1/fiscal-years?per_page=1&page=2')->json('data'), 'name'))->toBe(['2026']);
    send($owner, 'GET', '/api/v1/fiscal-years?sort=name')->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    send($owner, 'GET', '/api/v1/fiscal-years?filter[status]=locked')->assertStatus(422);
});

it('validates the form: a name up to 20 and free in the company, dates, an end after the start', function () {
    $owner = company();
    $other = company('owner@other.test');
    createYear($other, '2026', '2026-01-01', '2026-12-31')->assertCreated(); // another company's name does not matter
    createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated();

    createYear($owner, '2026', '2027-01-01', '2027-12-31')->assertStatus(422)->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['name']]);
    createYear($owner, str_repeat('٢', 21), '2027-01-01', '2027-12-31')->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    createYear($owner, '2027', '2027-01-01', '2026-12-31')->assertStatus(422)->assertJsonPath('code', 'fiscal_year_invalid_range');
    createYear($owner, '2027', '2027-01-01', '2027-01-30')->assertStatus(422)->assertJsonPath('code', 'fiscal_year_invalid_range');
    createYear($owner, '2027', '2027-01-01', '2027-01-01')->assertStatus(422)->assertJsonPath('code', 'fiscal_year_invalid_range');
    createYear($owner, '2027', '01/01/2027', '2027-12-31')->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    send($owner, 'POST', '/api/v1/fiscal-years', [])->assertStatus(422)->assertJsonStructure(['errors' => ['name', 'start_date', 'end_date']]);
    // One month is the shortest year; a status, tenant or period sent is ignored (SB-04).
    send($owner, 'POST', '/api/v1/fiscal-years', ['name' => '2027', 'start_date' => '2027-02-01', 'end_date' => '2027-02-28',
        'status' => 'closed', 'tenant_id' => $other->tenant_id, 'closed_by' => $owner->id])->assertCreated()
        ->assertJsonPath('data.status', 'open')->assertJsonPath('data.closed_by', null)->assertJsonCount(1, 'data.periods');

    expect(year($owner, '2027')->tenant_id)->toBe($owner->tenant_id);
});

it('the service refuses a name taken under the lock, as two saves of one name at once would', function () {
    $owner = company();
    createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated();

    $error = inCo($owner, function () {
        try {
            app(FiscalYearService::class)->create(['name' => '2026', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
        } catch (ApiException $e) {
            return $e->render()->getData(true);
        }

        return null;
    });

    expect($error['code'])->toBe('validation_failed')->and(array_keys($error['errors']))->toBe(['name'])
        ->and(inCo($owner, fn () => [FiscalYear::query()->count(), Period::query()->count(), DocumentSequence::query()->count()]))->toBe([1, 12, 7]);
});

it('a viewer lists the years; only the owner and the accountant create and delete one', function () {
    $owner = company();
    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');

    foreach (['viewer', 'data_entry'] as $role) {
        $user = staff($owner, $role);
        send($user, 'GET', '/api/v1/fiscal-years')->assertOk()->assertJsonCount(1, 'data');
        createYear($user, '2027', '2027-01-01', '2027-12-31')->assertForbidden()->assertJsonPath('code', 'forbidden');
        send($user, 'DELETE', "/api/v1/fiscal-years/{$id}")->assertForbidden();
    }
    $accountant = staff($owner, 'accountant');
    createYear($accountant, '2027', '2027-01-01', '2027-12-31')->assertCreated();
    send($accountant, 'DELETE', '/api/v1/fiscal-years/'.year($owner, '2027')->id)->assertOk();

    $platform = User::forSignIn()->findOrFail(DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true,
        'name' => 'Owner', 'email' => 'owner@platform.test', 'password' => Hash::make('password')]));
    send($platform, 'GET', '/api/v1/fiscal-years')->assertForbidden();
    send($platform, 'DELETE', "/api/v1/fiscal-years/{$id}")->assertForbidden();
});

it('another company\'s year answers 404 and never shows', function () {
    $owner = company();
    $other = company('owner@other.test');
    $theirs = createYear($other, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');

    send($owner, 'DELETE', "/api/v1/fiscal-years/{$theirs}")->assertNotFound()->assertJsonPath('code', 'not_found');
    send($owner, 'GET', '/api/v1/fiscal-years')->assertOk()->assertJsonPath('data', []);
    createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated(); // their year is no overlap here

    expect(inCo($other, fn () => FiscalYear::query()->count()))->toBe(1);
});

// PK-05-P3-11: closing a fiscal year (V-07), GET …/close-preview and POST …/close on periods.lock.

/**
 * Posts a manual entry of $owner's company dated $date through PostingService, signed in as its owner.
 *
 * @param  list<array{0: string, 1: string, 2?: string}>  $lines  account code, debit, credit (ILS)
 */
function booked(User $owner, string $date, array $lines): JournalEntry
{
    return inCo($owner, function () use ($owner, $date, $lines): JournalEntry {
        Auth::setUser($owner);
        $posting = app(PostingService::class);

        return $posting->post($posting->saveDraft(['entry_date' => $date, 'branch_id' => Branch::query()->value('id'),
            'description' => 'قيد يدوي', 'reference' => null], array_map(fn (array $l) => Books::line(...$l), $lines)));
    });
}

/** Locks the open periods up to $through of the year $name, in order, as $owner. */
function lockYear(User $owner, string $name, int $through = 12): void
{
    inCo($owner, function () use ($owner, $name, $through): void {
        foreach (Period::query()->where('fiscal_year_id', year($owner, $name)->id)->where('number', '<=', $through)->where('status', 'open')->orderBy('number')->get() as $period) {
            app(PeriodLockService::class)->lock($period, $owner);
        }
    });
}

/** @return list<array{string, string, string, int|null}> account code, base debit, base credit, cost center of the entry's lines */
function closingLines(User $owner, int $entryId): array
{
    return inCo($owner, fn () => JournalLine::query()->where('journal_entry_id', $entryId)->orderBy('line_no')->with('account:id,code')->get()
        ->map(fn (JournalLine $l) => [$l->account->code, $l->base_debit, $l->base_credit, $l->cost_center_id])->all());
}

/** @return array{int, int, int} journal entries, audit rows, the JV series' next number of 2026 */
function written(User $owner): array
{
    return inCo($owner, fn () => [JournalEntry::query()->count(), AuditLog::query()->count(),
        (int) DocumentSequence::query()->where('document_type', 'journal_entry')->where('series', '2026')->value('next_number')]);
}

it('V-07 closes only a fully locked, balanced year', function () {
    // Given all twelve periods of 2026 are locked and the year's booked lines leave 4101 with 10,000.00 credit, 5201 with
    // 2,500.00 debit and 5202 with 3,000.00 debit, when the year is closed, then the closing entry dated 31/12/2026 debits
    // 4101 10,000.00 and credits 5201 2,500.00, 5202 3,000.00 and 3103 4,500.00, the year is closed with closing_entry_id,
    // and a second close is refused with year_close_blocked; given one open period, then the close is refused with year_close_blocked.
    $owner = company();
    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');
    booked($owner, '2026-03-10', [['1101', '10000.00'], ['4101', '0', '10000.00']]);
    booked($owner, '2026-04-10', [['5201', '2500.00'], ['1101', '0', '2500.00']]);
    booked($owner, '2026-05-10', [['5202', '3000.00'], ['1101', '0', '3000.00']]);

    lockYear($owner, '2026', 11);
    $before = written($owner);
    send($owner, 'POST', "/api/v1/fiscal-years/{$id}/close")->assertStatus(409)->assertJsonPath('code', 'year_close_blocked');
    expect(written($owner))->toBe($before)->and(year($owner, '2026')->status->value)->toBe('open');

    lockYear($owner, '2026');
    $response = send($owner, 'POST', "/api/v1/fiscal-years/{$id}/close")->assertOk()
        ->assertJsonPath('data.status', 'closed')->assertJsonPath('data.closed_by.id', $owner->id)
        ->assertJsonPath('data.closing_entry.number', 'JV-2026-00004');
    $entryId = $response->json('data.closing_entry.id');

    $entry = inCo($owner, fn () => JournalEntry::query()->whereKey($entryId)->sole());
    expect([$entry->entry_date->toDateString(), $entry->type->value, $entry->status->value, $entry->branch_id, $entry->source_type, $entry->source_id,
        $entry->period_id, $entry->total_debit, $entry->total_credit])
        ->toBe(['2026-12-31', 'closing', 'posted', null, 'fiscal_years', $id,
            inCo($owner, fn () => Period::query()->where('fiscal_year_id', $id)->where('number', 12)->value('id')), '10000.0000', '10000.0000'])
        ->and(closingLines($owner, $entryId))->toBe([['4101', '10000.0000', '0.0000', null], ['5201', '0.0000', '2500.0000', null],
            ['5202', '0.0000', '3000.0000', null], ['3103', '0.0000', '4500.0000', null]]);

    $closed = year($owner, '2026');
    expect([$closed->status->value, $closed->closed_by, $closed->closing_entry_id])->toBe(['closed', $owner->id, $entryId])
        ->and($closed->closed_at)->not->toBeNull();
    // Revenue and expense are zero for the year; retained earnings took the profit.
    $balances = inCo($owner, fn () => JournalLine::query()->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
        ->where('journal_entries.fiscal_year_id', $id)->whereIn('accounts.type', ['revenue', 'expense'])
        ->selectRaw('SUM(journal_lines.base_debit) - SUM(journal_lines.base_credit) AS net')->value('net'));
    expect($balances)->toBe('0.0000')
        ->and(inCo($owner, fn () => AuditLog::query()->where('event', 'closed')->where('auditable_type', 'fiscal_years')->where('auditable_id', $id)->count()))->toBe(1)
        ->and(inCo($owner, fn () => AuditLog::query()->where('event', 'posted')->where('auditable_id', $entryId)->count()))->toBe(1);
    send($owner, 'GET', '/api/v1/fiscal-years')->assertJsonPath('data.0.closing_entry', ['id' => $entryId, 'number' => 'JV-2026-00004']);
    // A closed year's preview still shows the year's result, without its own closing entry, and cannot close again.
    send($owner, 'GET', "/api/v1/fiscal-years/{$id}/close-preview")->assertOk()->assertJsonPath('data.net_result', '4500.0000')
        ->assertJsonPath('data.lines_count', 4)->assertJsonPath('data.can_close', false);

    $before = written($owner);
    send($owner, 'POST', "/api/v1/fiscal-years/{$id}/close")->assertStatus(409)->assertJsonPath('code', 'year_close_blocked');
    expect(written($owner))->toBe($before);
});

it('the preview names the open periods and writes nothing', function () {
    $owner = company();
    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');
    booked($owner, '2026-03-10', [['1101', '10000.00'], ['4101', '0', '10000.00']]);
    booked($owner, '2026-04-10', [['5201', '2500.00'], ['1101', '0', '2500.00']]);
    lockYear($owner, '2026', 10);

    $before = written($owner);
    send($owner, 'GET', "/api/v1/fiscal-years/{$id}/close-preview")->assertOk()->assertExactJson(['data' => [
        'all_periods_locked' => false, 'open_periods' => ['تشرين الثاني 2026', 'كانون الأول 2026'], 'earlier_open_year' => null,
        'trial_balance_difference' => '0.0000', 'net_result' => '7500.0000', 'lines_count' => 3, 'can_close' => false]]);
    expect(written($owner))->toBe($before);

    lockYear($owner, '2026');
    $before = written($owner);
    send($owner, 'GET', "/api/v1/fiscal-years/{$id}/close-preview")->assertOk()
        ->assertJsonPath('data.all_periods_locked', true)->assertJsonPath('data.open_periods', [])->assertJsonPath('data.can_close', true);
    expect(written($owner))->toBe($before)->and(year($owner, '2026')->status->value)->toBe('open');
});

it('a year whose revenue and expense net to zero closes with no entry', function () {
    $owner = company();
    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');
    booked($owner, '2026-02-10', [['1101', '800.00'], ['3101', '0', '800.00']]);
    $sale = booked($owner, '2026-03-10', [['1101', '500.00'], ['4101', '0', '500.00']]);
    inCo($owner, function () use ($owner, $sale) {
        Auth::setUser($owner);
        app(PostingService::class)->reverse($sale, '2026-03-20', 'عكس');
    });
    lockYear($owner, '2026');

    send($owner, 'GET', "/api/v1/fiscal-years/{$id}/close-preview")->assertOk()
        ->assertJsonPath('data.net_result', '0.0000')->assertJsonPath('data.lines_count', 0)->assertJsonPath('data.can_close', true);
    $before = written($owner);
    send($owner, 'POST', "/api/v1/fiscal-years/{$id}/close")->assertOk()
        ->assertJsonPath('data.status', 'closed')->assertJsonPath('data.closing_entry', null);

    expect(year($owner, '2026')->closing_entry_id)->toBeNull()
        ->and([written($owner)[0], written($owner)[2]])->toBe([$before[0], $before[2]]); // no entry, no number
});

it('the closing entry has no branch', function () {
    $owner = company();
    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');
    $sale = booked($owner, '2026-03-10', [['1101', '1000.00'], ['4101', '0', '1000.00']]);
    expect($sale->branch_id)->not->toBeNull();
    lockYear($owner, '2026');

    $entryId = send($owner, 'POST', "/api/v1/fiscal-years/{$id}/close")->assertOk()->json('data.closing_entry.id');

    expect(inCo($owner, fn () => JournalEntry::query()->whereKey($entryId)->sole()->branch_id))->toBeNull()
        ->and(closingLines($owner, $entryId))->toBe([['4101', '1000.0000', '0.0000', null], ['3103', '0.0000', '1000.0000', null]]);
});

it('a closed year\'s periods cannot be unlocked', function () {
    $owner = company();
    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');
    lockYear($owner, '2026');
    send($owner, 'POST', "/api/v1/fiscal-years/{$id}/close")->assertOk();

    $december = inCo($owner, fn () => Period::query()->where('fiscal_year_id', $id)->where('number', 12)->value('id'));
    send($owner, 'POST', "/api/v1/periods/{$december}/unlock")->assertStatus(409)->assertJsonPath('code', 'period_lock_order');
    expect(periodsOf($owner, '2026')[11][4])->toBe('locked');
});

it('an earlier open year blocks the close', function () {
    $owner = company();
    $earlier = createYear($owner, '2025', '2025-01-01', '2025-12-31')->assertCreated()->json('data.id');
    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');
    lockYear($owner, '2026');

    send($owner, 'GET', "/api/v1/fiscal-years/{$id}/close-preview")->assertOk()->assertJsonPath('data.all_periods_locked', true)
        ->assertJsonPath('data.earlier_open_year', ['id' => $earlier, 'name' => '2025'])->assertJsonPath('data.can_close', false);
    send($owner, 'POST', "/api/v1/fiscal-years/{$id}/close")->assertStatus(409)->assertJsonPath('code', 'year_close_blocked');
    expect(year($owner, '2026')->status->value)->toBe('open');

    lockYear($owner, '2025');
    send($owner, 'POST', "/api/v1/fiscal-years/{$earlier}/close")->assertOk();
    send($owner, 'POST', "/api/v1/fiscal-years/{$id}/close")->assertOk()->assertJsonPath('data.status', 'closed');
});

// The review's cases.

it('a loss year debits retained earnings, and a revenue and an expense that cancel out need no retained line', function () {
    $owner = company();
    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');
    booked($owner, '2026-03-10', [['1101', '500.00'], ['4101', '0', '500.00']]);
    booked($owner, '2026-04-10', [['5201', '500.00'], ['1101', '0', '500.00']]);
    lockYear($owner, '2026');
    send($owner, 'GET', "/api/v1/fiscal-years/{$id}/close-preview")->assertJsonPath('data.net_result', '0.0000')->assertJsonPath('data.lines_count', 2);
    $entryId = send($owner, 'POST', "/api/v1/fiscal-years/{$id}/close")->assertOk()->json('data.closing_entry.id');
    expect(closingLines($owner, $entryId))->toBe([['4101', '500.0000', '0.0000', null], ['5201', '0.0000', '500.0000', null]]);

    $other = company('owner@loss.test');
    $lossId = createYear($other, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');
    booked($other, '2026-03-10', [['1101', '300.00'], ['4101', '0', '300.00']]);
    booked($other, '2026-04-10', [['5202', '1000.00'], ['1101', '0', '1000.00']]);
    lockYear($other, '2026');
    send($other, 'GET', "/api/v1/fiscal-years/{$lossId}/close-preview")->assertJsonPath('data.net_result', '-700.0000');
    $lossEntry = send($other, 'POST', "/api/v1/fiscal-years/{$lossId}/close")->assertOk()->json('data.closing_entry.id');
    expect(closingLines($other, $lossEntry))->toBe([['4101', '300.0000', '0.0000', null], ['5202', '0.0000', '1000.0000', null],
        ['3103', '700.0000', '0.0000', null]]);
});

it('a switched-off revenue account with a balance refuses the close and writes nothing', function () {
    $owner = company();
    $id = createYear($owner, '2026', '2026-01-01', '2026-12-31')->assertCreated()->json('data.id');
    booked($owner, '2026-03-10', [['1101', '500.00'], ['4101', '0', '500.00']]);
    lockYear($owner, '2026');
    inCo($owner, fn () => Books::acc('4101')->forceFill(['is_active' => false])->save());

    $before = written($owner);
    // The preview runs the closing lines' checks too, so it never offers a close that posting would refuse.
    send($owner, 'GET', "/api/v1/fiscal-years/{$id}/close-preview")->assertOk()->assertJsonPath('data.all_periods_locked', true)
        ->assertJsonPath('data.can_close', false);
    send($owner, 'POST', "/api/v1/fiscal-years/{$id}/close")->assertStatus(422)->assertJsonPath('code', 'account_inactive');
    expect(written($owner))->toBe($before)->and(year($owner, '2026')->status->value)->toBe('open');
});
