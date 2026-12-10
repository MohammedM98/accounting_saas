<?php

namespace Tests\Unit\Accounting\FiscalYearModel;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\PeriodStatus;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Period;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Queries\AuditLogQuery;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The fiscal_years and periods tables of database section 4 (PK-04), without closing_entry_id
| (PK-05 adds it): company-owned (BelongsToTenant, Audited), a year ends after it starts, a period is
| numbered 1 to 12 and points at a year of its own company through the composite key, and the
| audit-log label of both is the name (decision 81).
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/** A year row written straight to the table, as only the database stands in its way. */
function insertYear(int $tenantId, string $name, string $start, string $end): int
{
    return DB::table('fiscal_years')->insertGetId(['tenant_id' => $tenantId, 'name' => $name, 'start_date' => $start, 'end_date' => $end]);
}

/** A period row written straight to the table. */
function insertPeriod(int $tenantId, int $yearId, int $number, string $start = '2026-01-01', string $end = '2026-01-31'): int
{
    return DB::table('periods')->insertGetId(['tenant_id' => $tenantId, 'fiscal_year_id' => $yearId, 'number' => $number,
        'name' => 'كانون الثاني 2026', 'start_date' => $start, 'end_date' => $end]);
}

/** @return array<int, array{string, string, string, string|null, string|null}> */
function foreignKeys(string $table): array
{
    return collect(Schema::getForeignKeys($table))->map(fn (array $f) => [implode(',', $f['columns']), $f['foreign_table'],
        implode(',', $f['foreign_columns']), $f['on_delete'], $f['on_update']])->sortBy(0)->values()->all();
}

/** @return array<int, string> */
function uniqueKeys(string $table): array
{
    return collect(Schema::getIndexes($table))->where('unique', true)->map(fn (array $i) => implode(',', $i['columns']))->sort()->values()->all();
}

it('R-08 years and periods are scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    [$year, $period] = asCompany($a, function () {
        $year = FiscalYear::factory()->create();

        return [$year, Period::factory()->for($year)->create()];
    });
    [$theirYear, $theirPeriod] = asCompany($b, function () {
        $year = FiscalYear::factory()->create();

        return [$year, Period::factory()->for($year)->create()];
    });

    asCompany($a, function () use ($a, $year, $period, $theirYear, $theirPeriod) {
        expect(FiscalYear::pluck('id')->all())->toBe([$year->id])
            ->and(Period::pluck('id')->all())->toBe([$period->id])
            ->and(FiscalYear::find($theirYear->id))->toBeNull()
            ->and(Period::find($theirPeriod->id))->toBeNull()
            ->and($year->periods()->pluck('id')->all())->toBe([$period->id])
            ->and($period->fiscalYear->is($year))->toBeTrue()
            // tenant_id comes from the company, never from input.
            ->and(FiscalYear::create(['name' => '2027', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'tenant_id' => 999])->tenant_id)->toBe($a->id)
            ->and(Period::create(['fiscal_year_id' => $year->id, 'number' => 2, 'name' => 'شباط 2026', 'start_date' => '2026-02-01',
                'end_date' => '2026-02-28', 'tenant_id' => 999])->tenant_id)->toBe($a->id);
    });

    expect(fn () => FiscalYear::count())->toThrow(MissingTenant::class)
        ->and(fn () => Period::count())->toThrow(MissingTenant::class);
});

it('the database refuses an end before the start', function () {
    $tenant = Tenant::factory()->create();

    expect(fn () => insertYear($tenant->id, '2026', '2026-12-31', '2026-01-01'))->toThrow(QueryException::class, 'fiscal_years_dates_check')
        ->and(fn () => insertYear($tenant->id, '2026', '2026-01-01', '2026-01-01'))->toThrow(QueryException::class, 'fiscal_years_dates_check');
    $year = insertYear($tenant->id, '2026', '2026-01-01', '2026-12-31');

    // A period may be one day long, never shorter.
    expect(fn () => insertPeriod($tenant->id, $year, 1, '2026-01-31', '2026-01-01'))->toThrow(QueryException::class, 'periods_dates_check')
        ->and(insertPeriod($tenant->id, $year, 1, '2026-01-01', '2026-01-01'))->toBeInt();

    // A year's start and name are each once per company; another company may share them.
    $other = Tenant::factory()->create();
    expect(fn () => insertYear($tenant->id, '2026b', '2026-01-01', '2026-06-30'))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => insertYear($tenant->id, '2026', '2027-01-01', '2027-12-31'))->toThrow(UniqueConstraintViolationException::class)
        ->and(insertYear($other->id, '2026', '2026-01-01', '2026-12-31'))->toBeInt()
        ->and(DB::table('fiscal_years')->count())->toBe(2)
        ->and(uniqueKeys('fiscal_years'))->toBe(['id', 'tenant_id,id', 'tenant_id,name', 'tenant_id,start_date'])
        // PK-05 adds closing_entry_id (database section 2).
        ->and(Schema::hasColumn('fiscal_years', 'closing_entry_id'))->toBeTrue();
});

it('the database refuses period number 13', function () {
    $tenant = Tenant::factory()->create();
    $year = insertYear($tenant->id, '2026', '2026-01-01', '2026-12-31');

    expect(fn () => insertPeriod($tenant->id, $year, 13))->toThrow(QueryException::class, 'periods_number_check')
        ->and(fn () => insertPeriod($tenant->id, $year, 0))->toThrow(QueryException::class, 'periods_number_check')
        ->and(insertPeriod($tenant->id, $year, 12))->toBeInt()
        ->and(insertPeriod($tenant->id, $year, 1))->toBeInt()
        // One period of each number in a year.
        ->and(fn () => insertPeriod($tenant->id, $year, 12))->toThrow(UniqueConstraintViolationException::class)
        ->and(DB::table('periods')->count())->toBe(2)
        ->and(uniqueKeys('periods'))->toBe(['id', 'tenant_id,fiscal_year_id,number', 'tenant_id,id'])
        ->and(collect(Schema::getIndexes('periods'))->firstWhere('columns', ['tenant_id', 'start_date', 'end_date']))->not->toBeNull();
});

it('a period cannot point at another company\'s year', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $theirYear = insertYear($b->id, '2026', '2026-01-01', '2026-12-31');
    $ourYear = insertYear($a->id, '2026', '2026-01-01', '2026-12-31');
    $theirUser = asCompany($b, fn () => User::factory()->create());

    expect(fn () => insertPeriod($a->id, $theirYear, 1))->toThrow(QueryException::class, 'foreign key constraint')
        // Nor be locked, nor a year closed, by another company's user.
        ->and(fn () => DB::table('periods')->insert(['tenant_id' => $a->id, 'fiscal_year_id' => $ourYear, 'number' => 1, 'name' => 'x',
            'start_date' => '2026-01-01', 'end_date' => '2026-01-31', 'status' => 'locked', 'locked_by' => $theirUser->id]))
        ->toThrow(QueryException::class, 'foreign key constraint')
        ->and(fn () => DB::table('fiscal_years')->where('id', $ourYear)->update(['status' => 'closed', 'closed_by' => $theirUser->id]))
        ->toThrow(QueryException::class, 'foreign key constraint')
        ->and(DB::table('periods')->count())->toBe(0)
        ->and(foreignKeys('fiscal_years'))->toBe([
            ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
            ['tenant_id,closed_by', 'users', 'tenant_id,id', 'restrict', 'restrict'],
            ['tenant_id,closing_entry_id', 'journal_entries', 'tenant_id,id', 'restrict', 'restrict'],
        ])
        ->and(foreignKeys('periods'))->toBe([
            ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
            ['tenant_id,fiscal_year_id', 'fiscal_years', 'tenant_id,id', 'restrict', 'restrict'],
            ['tenant_id,locked_by', 'users', 'tenant_id,id', 'restrict', 'restrict'],
        ]);

    // A year with periods cannot be deleted under them.
    insertPeriod($a->id, $ourYear, 1);
    expect(fn () => DB::table('fiscal_years')->where('id', $ourYear)->delete())->toThrow(QueryException::class, 'foreign key constraint');
});

it('the audit label of a year and of a period is its name', function () {
    $tenant = Tenant::factory()->create();

    asCompany($tenant, function () {
        $year = FiscalYear::factory()->create(['name' => '2027', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
        $period = Period::factory()->for($year)->create(['number' => 1, 'name' => 'كانون الثاني 2027', 'start_date' => '2027-01-01', 'end_date' => '2027-01-31']);
        $rows = app(AuditLogQuery::class)->list(['from' => CarbonImmutable::now()->subDay(), 'to' => CarbonImmutable::now()->addDay()]);
        $labels = collect($rows->items())->map->only('auditable_type', 'event', 'label')->all();

        expect(AuditLogQuery::LABELS['fiscal_years'])->toBe([FiscalYear::class, ['name']])
            ->and(AuditLogQuery::LABELS['periods'])->toBe([Period::class, ['name']])
            ->and($labels)->toContain(['auditable_type' => 'fiscal_years', 'event' => 'created', 'label' => '2027'])
            ->and($labels)->toContain(['auditable_type' => 'periods', 'event' => 'created', 'label' => 'كانون الثاني 2027'])
            // The logged dates are days, not moments.
            ->and(AuditLog::where('auditable_type', 'periods')->sole()->new_values)
            ->toMatchArray(['start_date' => '2027-01-01', 'end_date' => '2027-01-31', 'number' => 1]);

        expect($year->refresh()->status)->toBe(FiscalYearStatus::Open)
            ->and($period->refresh()->status)->toBe(PeriodStatus::Open)
            ->and($year->toArray())->toMatchArray(['start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'status' => 'open'])
            ->and($period->locked_at)->toBeNull()
            ->and(FiscalYearStatus::cases())->toBe([FiscalYearStatus::Open, FiscalYearStatus::Closed])
            ->and(PeriodStatus::cases())->toBe([PeriodStatus::Open, PeriodStatus::Locked]);
    });
});
