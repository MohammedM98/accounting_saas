<?php

namespace Tests\Unit\Accounting\ExchangeRateModel;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\ExchangeRate;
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
| The exchange_rates table of database section 4 (PK-04): company-owned (BelongsToTenant, Audited), a
| rate above zero, one rate per currency and date, composite keys to currencies and users, the rate a
| string with eight decimals, and the audit-log label of a rate its date (decision 81).
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/** A rate row written straight to the table, as only the database stands in its way. */
function insertRate(int $tenantId, int $currencyId, int $userId, string $rate, string $date = '2026-03-01'): int
{
    return DB::table('exchange_rates')->insertGetId(['tenant_id' => $tenantId, 'currency_id' => $currencyId,
        'rate_date' => $date, 'rate' => $rate, 'created_by' => $userId]);
}

it('R-08 is scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    [$usd, $user, $ours] = asCompany($a, function () {
        $usd = Currency::factory()->create(['code' => 'USD']);
        $user = User::factory()->create();

        return [$usd, $user, ExchangeRate::factory()->create(['currency_id' => $usd->id, 'created_by' => $user->id])];
    });
    [$theirUsd, $theirUser, $theirs] = asCompany($b, function () {
        $usd = Currency::factory()->create(['code' => 'USD']);
        $user = User::factory()->create();

        return [$usd, $user, ExchangeRate::factory()->create(['currency_id' => $usd->id, 'created_by' => $user->id])];
    });

    asCompany($a, function () use ($a, $usd, $user, $ours, $theirs) {
        expect(ExchangeRate::pluck('id')->all())->toBe([$ours->id])
            ->and(ExchangeRate::find($theirs->id))->toBeNull()
            ->and($usd->rates()->pluck('id')->all())->toBe([$ours->id])
            ->and($ours->currency->is($usd))->toBeTrue()
            // tenant_id comes from the company, never from input.
            ->and(ExchangeRate::create(['currency_id' => $usd->id, 'rate_date' => '2026-03-15', 'rate' => '3.75',
                'created_by' => $user->id, 'tenant_id' => 999])->tenant_id)->toBe($a->id);
    });

    // The composite keys refuse a rate of company A on company B's currency or by company B's user.
    expect(fn () => insertRate($a->id, $theirUsd->id, $user->id, '3.7'))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(fn () => insertRate($a->id, $usd->id, $theirUser->id, '3.7', '2026-04-01'))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(fn () => ExchangeRate::count())->toThrow(MissingTenant::class);
});

it('the audit label of a rate is its date 2026-03-01', function () {
    $tenant = Tenant::factory()->create();

    asCompany($tenant, function () {
        $rate = ExchangeRate::factory()->create(['rate_date' => '2026-03-01', 'rate' => '3.7']);
        $rows = app(AuditLogQuery::class)->list(['from' => CarbonImmutable::now()->subDay(), 'to' => CarbonImmutable::now()->addDay(),
            'auditable_type' => 'exchange_rates', 'auditable_id' => $rate->id]);

        expect(AuditLogQuery::LABELS['exchange_rates'])->toBe([ExchangeRate::class, ['rate_date']])
            ->and(collect($rows->items())->map->only('event', 'label')->all())->toBe([['event' => 'created', 'label' => '2026-03-01']])
            // The logged values carry the date as a day, not as a moment.
            ->and($rows->items()[0]->new_values)->toMatchArray(['rate_date' => '2026-03-01', 'rate' => '3.70000000']);

        $rate->update(['rate_date' => '2026-03-02']);
        expect(AuditLog::where('event', 'updated')->sole()->only('old_values', 'new_values'))
            ->toBe(['old_values' => ['rate_date' => '2026-03-01'], 'new_values' => ['rate_date' => '2026-03-02']]);
    });
});

it('the database refuses a rate of zero', function () {
    $tenant = Tenant::factory()->create();
    [$usd, $user] = asCompany($tenant, fn () => [Currency::factory()->create(), User::factory()->create()]);

    expect(fn () => insertRate($tenant->id, $usd->id, $user->id, '0'))->toThrow(QueryException::class, 'Check constraint')
        ->and(fn () => insertRate($tenant->id, $usd->id, $user->id, '-1'))->toThrow(QueryException::class, 'Check constraint')
        ->and(insertRate($tenant->id, $usd->id, $user->id, '0.00000001'))->toBeInt()
        ->and(DB::table('exchange_rates')->count())->toBe(1);
});

it('one rate per currency and date', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $usd = asCompany($a, fn () => Currency::factory()->create(['code' => 'USD']));
    $jod = asCompany($a, fn () => Currency::factory()->create(['code' => 'JOD']));
    asCompany($a, fn () => ExchangeRate::factory()->create(['currency_id' => $usd->id, 'rate_date' => '2026-03-10']));
    // Another currency, another date, or another company may share it.
    asCompany($a, fn () => ExchangeRate::factory()->create(['currency_id' => $jod->id, 'rate_date' => '2026-03-10']));
    asCompany($a, fn () => ExchangeRate::factory()->create(['currency_id' => $usd->id, 'rate_date' => '2026-03-11']));
    asCompany($b, fn () => ExchangeRate::factory()->create(['rate_date' => '2026-03-10']));

    expect(fn () => asCompany($a, fn () => ExchangeRate::factory()->create(['currency_id' => $usd->id, 'rate_date' => '2026-03-10'])))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(DB::table('exchange_rates')->count())->toBe(4)
        ->and(collect(Schema::getIndexes('exchange_rates'))->where('unique', true)->map(fn (array $i) => implode(',', $i['columns']))->sort()->values()->all())
        ->toBe(['id', 'tenant_id,currency_id,rate_date', 'tenant_id,id'])
        ->and(collect(Schema::getForeignKeys('exchange_rates'))->map(fn (array $f) => [implode(',', $f['columns']), $f['foreign_table'],
            implode(',', $f['foreign_columns']), $f['on_delete'], $f['on_update']])->sortBy(0)->values()->all())->toBe([
                ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
                ['tenant_id,created_by', 'users', 'tenant_id,id', 'restrict', 'restrict'],
                ['tenant_id,currency_id', 'currencies', 'tenant_id,id', 'restrict', 'restrict'],
            ]);
});

it('the rate is a string with eight decimals', function () {
    $tenant = Tenant::factory()->create();

    asCompany($tenant, function () {
        $rate = ExchangeRate::factory()->create(['rate_date' => '2026-03-01', 'rate' => '3.7']);
        $big = ExchangeRate::factory()->create(['rate_date' => '2026-03-02', 'rate' => '1234567890.12345678']);

        expect($rate->rate)->toBe('3.70000000')
            ->and($rate->refresh()->rate)->toBe('3.70000000')
            ->and($big->refresh()->rate)->toBe('1234567890.12345678')
            ->and($rate->rate_date->format('Y-m-d'))->toBe('2026-03-01')
            ->and($rate->toArray())->toMatchArray(['rate' => '3.70000000', 'rate_date' => '2026-03-01'])
            ->and(DB::table('exchange_rates')->where('id', $rate->id)->value('rate'))->toBe('3.70000000')
            // The column is decimal(18,8): ten digits before the point.
            ->and(fn () => ExchangeRate::factory()->create(['rate_date' => '2026-03-03', 'rate' => '12345678901']))->toThrow(QueryException::class);
    });
});
