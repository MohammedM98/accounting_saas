<?php

namespace Tests\Feature\Core\AuditLogs;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Core\Queries\AuditLogQuery;
use App\Modules\Core\Services\RegistrationService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
| Reading the audit log, S1-13 (docs/packages/PK-03.md PK-03-P3-07): GET /api/v1/audit-logs for
| audit.view (the owner and the accountant), newest first, inside a required range of at most 92 days
| counting both ends, each day a whole day in the company's time zone (decision 73), filtered by user,
| event and record; the label of each record read with one query per table on the page, never one per
| row. There is no write route (R-11, R11Test).
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/** A company registered as S1-02 does it (139 audit rows with no user); its owner. */
function nour(string $email = 'owner@nour.test'): User
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'legal_name' => null,
        'tax_number' => '562345678', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => $email, 'phone' => '0599123456', 'password' => 'Nour-Trade-2026!']);
    Auth::forgetGuards(); // registration signs its owner in

    return $owner;
}

/** @param  callable(): mixed  $fn */
function inCompanyOf(User $user, callable $fn): mixed
{
    return app(TenantContext::class)->run((int) $user->tenant_id, $fn);
}

function member(User $owner, string $role, string $name): User
{
    return inCompanyOf($owner, fn () => User::factory()->role($role)->create(['name' => $name, 'email' => "{$role}.{$owner->tenant_id}@nour.test"]));
}

/**
 * @param  array<string, mixed>  $query
 * @return TestResponse<Response>
 */
function logs(User $user, array $query): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs($user, 'web')->getJson('/api/v1/audit-logs?'.http_build_query($query));
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function send(User $user, string $method, string $uri, array $body = []): TestResponse
{
    Auth::forgetGuards();

    return actingAs($user, 'web')->json($method, $uri, $body);
}

/** @return array{date_from: string, date_to: string} */
function period(string $from, string $to): array
{
    return ['date_from' => $from, 'date_to' => $to];
}

it('filters by user, event and record', function () {
    travelTo('2026-03-01 08:00:00');
    $owner = nour();
    $accountant = member($owner, 'accountant', 'ليلى حداد');
    nour('owner@other.test'); // another company's rows never show

    travelTo('2026-03-10 09:00:00');
    $ram = send($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'رام الله'])->assertCreated()->json('data.id');
    travelTo('2026-03-10 09:05:00');
    send($owner, 'PUT', "/api/v1/branches/{$ram}", ['code' => 'RAM', 'name' => 'رام الله التحتا'])->assertOk();
    travelTo('2026-03-10 09:10:00');
    send($owner, 'PUT', '/api/v1/settings', ['settings' => ['company_phone' => '022987654']])->assertOk();
    travelTo('2026-03-11 12:00:00');

    // The owner's actions of one day, newest first, with exactly the fields of the contract.
    $rows = logs($accountant, ['filter' => period('2026-03-10', '2026-03-10') + ['user_id' => $owner->id]])->assertOk()->json();
    expect($rows['meta'])->toBe(['page' => 1, 'per_page' => 25, 'total' => 3])
        ->and(array_column($rows['data'], 'event'))->toBe(['created', 'updated', 'created'])
        ->and(array_column($rows['data'], 'auditable_type'))->toBe(['tenant_settings', 'branches', 'branches'])
        ->and(array_keys($rows['data'][1]))->toBe(['id', 'created_at', 'event', 'auditable_type', 'auditable_id', 'label', 'user',
            'ip_address', 'user_agent', 'old_values', 'new_values'])
        ->and($rows['data'][1])->toMatchArray(['created_at' => '2026-03-10T09:05:00Z', 'auditable_id' => $ram,
            'label' => 'رام الله التحتا', 'user' => ['id' => $owner->id, 'name' => 'سامي خليل'], 'ip_address' => '127.0.0.1',
            'old_values' => ['name' => 'رام الله'], 'new_values' => ['name' => 'رام الله التحتا']])
        // The label is the record's name now, not the name it had then; a setting's label is its key.
        ->and($rows['data'][2]['label'])->toBe('رام الله التحتا')
        ->and($rows['data'][0]['label'])->toBe('company_phone');

    // By event.
    $updated = logs($accountant, ['filter' => period('2026-03-01', '2026-03-11') + ['event' => 'updated']])->assertOk()->json('data');
    expect(array_column($updated, 'auditable_id'))->toBe([$ram]);

    // By record (the history link of a document view), oldest first when asked.
    $record = logs($owner, ['sort' => 'created_at', 'filter' => period('2026-03-01', '2026-03-11') + ['auditable_type' => 'branches', 'auditable_id' => $ram]])
        ->assertOk()->json('data');
    expect(array_column($record, 'event'))->toBe(['created', 'updated'])
        ->and(array_column($record, 'created_at'))->toBe(['2026-03-10T09:00:00Z', '2026-03-10T09:05:00Z']);

    // By record type: the registration's three currencies, written by nobody.
    $currencies = logs($owner, ['filter' => period('2026-03-01', '2026-03-11') + ['auditable_type' => 'currencies']])->assertOk()->json('data');
    expect(array_column($currencies, 'label'))->toEqualCanonicalizing(['ILS', 'USD', 'JOD'])
        ->and(array_unique(array_column($currencies, 'user'), SORT_REGULAR))->toBe([null]);

    // Every row of the range is the company's own: 143 of registration (PK-03's 87, the chart's 52, the tax and its two settings of PK-06 and the trial of PK-10), the accountant, the three actions.
    expect(logs($owner, ['per_page' => 100, 'filter' => period('2026-03-01', '2026-03-11')])->assertOk()->json('meta.total'))->toBe(147);
});

it('refuses a range of 120 days', function () {
    $owner = nour();

    logs($owner, ['filter' => period('2026-01-01', '2026-04-30')])->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['filter.date_to']);

    // Both ends count: 92 days are accepted, 93 refused (decision 73).
    logs($owner, ['filter' => period('2026-01-01', '2026-04-02')])->assertOk();
    logs($owner, ['filter' => period('2026-01-01', '2026-04-03')])->assertStatus(422)->assertJsonValidationErrors(['filter.date_to']);
    // A range that ends before it starts, or with no date.
    logs($owner, ['filter' => period('2026-03-10', '2026-03-09')])->assertStatus(422)->assertJsonValidationErrors(['filter.date_to']);
    logs($owner, [])->assertStatus(422)->assertJsonValidationErrors(['filter.date_from', 'filter.date_to']);
    logs($owner, ['filter' => period('10/03/2026', '2026-03-11')])->assertStatus(422)->assertJsonValidationErrors(['filter.date_from']);
});

it('refuses a filter it cannot read', function (array $filter, string $field) {
    $owner = nour();
    $other = nour('owner@other.test');
    $filter = array_map(fn ($value) => $value === 'OTHER_USER' ? $other->id : $value, $filter);

    logs($owner, ['filter' => period('2026-03-01', '2026-03-31') + $filter])->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors([$field]);
})->with([
    'a record id without its table' => [['auditable_id' => 5], 'filter.auditable_id'],
    'a table name that is no name' => [['auditable_type' => 'branches; drop'], 'filter.auditable_type'],
    'an event that does not exist' => [['event' => 'viewed'], 'filter.event'],
    'a user of another company' => [['user_id' => 'OTHER_USER'], 'filter.user_id'],
    'an unknown filter' => [['ip_address' => '127.0.0.1'], 'filter'],
]);

it('tells which field a record id without its table needs', function () {
    logs(nour(), ['filter' => period('2026-03-01', '2026-03-31') + ['auditable_id' => 5]])->assertStatus(422)
        ->assertJsonPath('errors', ['filter.auditable_id' => ['اختر نوع السجل أولاً']]);
});

it('labels a numbering row with an empty series by its prefix alone', function () {
    $owner = nour();
    travelTo('2026-03-10 09:00:00');
    inCompanyOf($owner, fn () => DocumentSequence::create(['document_type' => 'journal_entry', 'series' => '', 'prefix' => 'JV']));

    expect(logs($owner, ['filter' => period('2026-03-10', '2026-03-10') + ['auditable_type' => 'document_sequences']])
        ->assertOk()->json('data.*.label'))->toBe(['JV']);
});

it('a journal entry is labelled by its number, a draft by its id', function () {
    $owner = nour();
    travelTo('2026-03-10 09:00:00');
    [$draft, $posted] = inCompanyOf($owner, function () use ($owner) {
        $year = FiscalYear::factory()->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $period = Period::factory()->for($year)->create(['start_date' => '2026-03-01', 'end_date' => '2026-03-31']);

        // The posted one gets its two lines while a draft, then its posted head, as PostingService does.
        $posted = JournalEntry::factory()->posted($year, $period)->make(['number' => 'JV-2026-00001']);
        $draft = JournalEntry::factory()->create(['created_by' => $owner->id]);
        $entry = JournalEntry::factory()->create(['created_by' => $owner->id]);
        JournalLine::factory()->for($entry)->create(['line_no' => 1, 'debit' => '100.0000', 'base_debit' => '100.0000']);
        JournalLine::factory()->for($entry)->create(['line_no' => 2, 'debit' => '0.0000', 'credit' => '100.0000', 'base_credit' => '100.0000']);
        JournalWriteGuard::run(fn () => $entry->forceFill(collect($posted->getAttributes())->except(['entry_date', 'description', 'created_by'])->all())->save());

        return [$draft, $entry];
    });

    $rows = logs($owner, ['filter' => period('2026-03-10', '2026-03-10') + ['auditable_type' => 'journal_entries']])->assertOk()->json('data');

    expect(array_column($rows, 'label', 'auditable_id'))->toBe([$posted->id => 'JV-2026-00001', $draft->id => (string) $draft->id]);
});

it('reads a day as a whole day in the company time zone', function () {
    $owner = nour();
    // 22:30 UTC on 9 March is 00:30 on 10 March in Asia/Hebron (UTC+2).
    inCompanyOf($owner, fn () => AuditLog::factory()->create(['created_at' => '2026-03-09 22:30:00']));

    expect(logs($owner, ['filter' => period('2026-03-10', '2026-03-10')])->assertOk()->json('data.*.created_at'))->toBe(['2026-03-09T22:30:00Z'])
        ->and(logs($owner, ['filter' => period('2026-03-09', '2026-03-09')])->assertOk()->json('data'))->toBe([]);
});

it('labels a record that no longer exists by its id, and a row with no record or user with null', function () {
    $owner = nour();
    $ram = inCompanyOf($owner, fn () => Branch::factory()->create(['code' => 'RAM', 'name' => 'رام الله']));
    travelTo('2026-03-10 09:00:00');
    send($owner, 'DELETE', "/api/v1/branches/{$ram->id}")->assertOk();
    inCompanyOf($owner, fn () => AuditLog::factory()->create(['event' => 'login_failed', 'auditable_type' => null,
        'auditable_id' => null, 'new_values' => ['email' => 'nobody@nour.test']]));
    inCompanyOf($owner, fn () => AuditLog::factory()->create(['event' => 'closed', 'auditable_type' => 'fiscal_years', 'auditable_id' => 9]));

    $rows = logs($owner, ['filter' => period('2026-03-10', '2026-03-10')])->assertOk()->json('data');

    expect(array_column($rows, 'label'))->toBe(['9', null, (string) $ram->id])
        ->and(array_column($rows, 'user'))->toBe([null, null, ['id' => $owner->id, 'name' => 'سامي خليل']]);
});

it('reads a page of 25 rows of 5 types with at most 7 queries', function () {
    $owner = nour();
    travelTo('2026-03-10 09:00:00');
    $accountant = member($owner, 'accountant', 'ليلى حداد');
    [$branch, $currency, $role, $setting] = inCompanyOf($owner, fn () => [
        Branch::query()->where('code', 'MAIN')->sole(), Currency::query()->where('code', 'USD')->sole(),
        Role::query()->where('key', 'viewer')->sole(), TenantSetting::query()->where('key', 'fiscal_year_start_month')->sole()]);
    $records = [['branches', $branch->id], ['currencies', $currency->id], ['roles', $role->id],
        ['tenant_settings', $setting->id], ['users', $accountant->id]];
    // 30 rows of the same moment, five of each table, by two users: one page of 25 with every type.
    inCompanyOf($owner, function () use ($records, $owner, $accountant) {
        foreach (range(1, 6) as $i) {
            foreach ($records as [$table, $id]) {
                AuditLog::factory()->create(['event' => 'updated', 'auditable_type' => $table, 'auditable_id' => $id,
                    'user_id' => $i % 2 === 0 ? $owner->id : $accountant->id]);
            }
        }
    });

    DB::flushQueryLog();
    DB::enableQueryLog();
    $page = inCompanyOf($owner, fn () => app(AuditLogQuery::class)->list([
        'from' => CarbonImmutable::parse('2026-03-09 22:00:00'), 'to' => CarbonImmutable::parse('2026-03-10 22:00:00'),
        'sort' => '-created_at', 'page' => 1, 'per_page' => 25]));
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    /** @var list<AuditLog> $rows */
    $rows = $page->items();
    expect($queries)->toBeLessThanOrEqual(7)
        ->and($page->total())->toBe(31) // the 30 rows and the accountant's created row
        ->and(count($rows))->toBe(25)
        ->and(collect($rows)->pluck('auditable_type')->unique()->sort()->values()->all())
        ->toBe(['branches', 'currencies', 'roles', 'tenant_settings', 'users'])
        // Newest first, and rows of one moment by id, so a page never repeats or skips a row.
        ->and(collect($rows)->pluck('id')->all())->toBe(collect($rows)->pluck('id')->sortDesc()->values()->all())
        ->and(collect($rows)->mapWithKeys(fn (AuditLog $row) => [$row->auditable_type => $row->getAttribute('label')])->sortKeys()->all())
        ->toBe(['branches' => 'الفرع الرئيسي', 'currencies' => 'USD', 'roles' => $role->name_ar,
            'tenant_settings' => 'fiscal_year_start_month', 'users' => 'ليلى حداد'])
        ->and(collect($rows)->pluck('user_name')->unique()->values()->all())->toEqualCanonicalizing(['ليلى حداد', 'سامي خليل']);

    // The second page holds the other six, none repeated.
    $next = inCompanyOf($owner, fn () => app(AuditLogQuery::class)->list([
        'from' => CarbonImmutable::parse('2026-03-09 22:00:00'), 'to' => CarbonImmutable::parse('2026-03-10 22:00:00'),
        'sort' => '-created_at', 'page' => 2, 'per_page' => 25]));
    /** @var list<AuditLog> $nextRows */
    $nextRows = $next->items();
    expect(array_intersect(collect($nextRows)->pluck('id')->all(), collect($rows)->pluck('id')->all()))->toBe([])
        ->and(count($nextRows))->toBe(6);
});

it('data entry gets 403', function () {
    $owner = nour();
    $range = ['filter' => period('2026-03-01', '2026-03-31')];

    foreach (['data_entry' => 'هبة', 'viewer' => 'رامي'] as $role => $name) {
        logs(member($owner, $role, $name), $range)->assertForbidden()->assertJsonPath('code', 'forbidden');
    }
    logs(member($owner, 'accountant', 'ليلى حداد'), $range)->assertOk();
    logs($owner, $range)->assertOk();
});
