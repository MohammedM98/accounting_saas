<?php

namespace Tests\Feature\Accounting\Currencies;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Services\CurrencyService;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;

/*
| The currencies of S2-03 (docs/packages/PK-04.md section 1, PK-04-P3-05): GET /api/v1/currencies for
| every user of the company, with each currency's latest rate read for the whole page in one query;
| POST, PUT, deactivate and activate on currencies.manage. The code and decimal places never change
| after creation (screens S2, point 5); the base currency is never switched off (V-09's part that
| needs no entry). V-09 after the first posting is PK-05's.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/** A company registered as S1-02 does it (ILS the base, USD and JOD beside it); its owner. */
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

function cur(User $owner, string $code): Currency
{
    return inCo($owner, fn () => Currency::query()->where('code', $code)->sole());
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

/**
 * The body of the new-currency form of S2-03.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function form(array $with = []): array
{
    return $with + ['code' => 'EUR', 'name_ar' => 'يورو', 'name_en' => 'Euro', 'symbol' => '€', 'decimal_places' => 2];
}

/** A rate of $code on $date, as PK-04-P3-06's form will store it. */
function rate(User $owner, string $code, string $date, string $rate): void
{
    inCo($owner, fn () => ExchangeRate::factory()->create(['currency_id' => cur($owner, $code)->id, 'rate_date' => $date,
        'rate' => $rate, 'created_by' => $owner->id]));
}

// The step's tests by name.

it('adds EUR with two places', function () {
    $owner = company();
    $audit = inCo($owner, fn () => AuditLog::query()->count());

    send($owner, 'POST', '/api/v1/currencies', form())->assertCreated()
        ->assertJsonPath('data.code', 'EUR')->assertJsonPath('data.name_ar', 'يورو')->assertJsonPath('data.name_en', 'Euro')
        ->assertJsonPath('data.symbol', '€')->assertJsonPath('data.decimal_places', 2)
        ->assertJsonPath('data.is_base', false)->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.latest_rate', null)->assertJsonPath('data.latest_rate_date', null);

    expect(cur($owner, 'EUR')->decimal_places)->toBe(2)
        ->and(inCo($owner, fn () => AuditLog::query()->count()))->toBe($audit + 1)
        ->and(inCo($owner, fn () => AuditLog::query()->latest('id')->value('event')))->toBe('created');
});

it('refuses a code taken', function () {
    $owner = company();
    $other = company('owner@other.test');

    send($owner, 'POST', '/api/v1/currencies', form(['code' => 'USD']))->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['code']);
    send($owner, 'POST', '/api/v1/currencies', form())->assertCreated();
    send($owner, 'POST', '/api/v1/currencies', form(['name_ar' => 'يورو آخر']))->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['code']);
    // Another company's EUR does not matter.
    send($other, 'POST', '/api/v1/currencies', form())->assertCreated();

    expect(inCo($owner, fn () => Currency::query()->where('code', 'EUR')->count()))->toBe(1);
});

it('a code that meets the unique key in the service answers validation_failed, as two saves at once would', function () {
    $owner = company();

    // The Form Request has passed for both; the service meets the unique key.
    $thrown = inCo($owner, function () {
        try {
            app(CurrencyService::class)->create(form(['code' => 'USD']));
        } catch (ApiException $e) {
            return [$e->status, $e->errorCode, array_keys($e->errors)];
        }

        return null;
    });

    expect($thrown)->toBe([422, 'validation_failed', ['code']]);
});

it('refuses a code that is not three capital letters, and places outside 0 to 4', function () {
    $owner = company();

    foreach (['eur', 'EU', 'EURO', 'E1R', 'ÉUR', ''] as $code) {
        send($owner, 'POST', '/api/v1/currencies', form(['code' => $code]))->assertStatus(422)->assertJsonValidationErrors(['code']);
    }
    foreach ([-1, 5, 2.5, 'two', null, true] as $places) {
        send($owner, 'POST', '/api/v1/currencies', form(['decimal_places' => $places]))->assertStatus(422)->assertJsonValidationErrors(['decimal_places']);
    }
    send($owner, 'POST', '/api/v1/currencies', ['code' => 'EUR'])->assertStatus(422)
        ->assertJsonValidationErrors(['name_ar', 'name_en', 'symbol', 'decimal_places']);
    send($owner, 'POST', '/api/v1/currencies', form(['name_ar' => str_repeat('ي', 51), 'symbol' => str_repeat('€', 11)]))->assertStatus(422)
        ->assertJsonValidationErrors(['name_ar', 'symbol']);
    foreach ([0, 4] as $places) {
        send($owner, 'POST', '/api/v1/currencies', form(['code' => 'XA'.chr(65 + $places), 'decimal_places' => $places]))
            ->assertCreated()->assertJsonPath('data.decimal_places', $places);
    }

    expect(inCo($owner, fn () => Currency::query()->count()))->toBe(5);
});

it('keeps code and places on update', function () {
    $owner = company();
    $usd = cur($owner, 'USD');

    send($owner, 'PUT', "/api/v1/currencies/{$usd->id}", ['code' => 'USX', 'decimal_places' => 4, 'is_base' => true, 'is_active' => false,
        'name_ar' => 'دولار أمريكي', 'name_en' => 'US dollar', 'symbol' => 'US$'])->assertOk()
        ->assertJsonPath('data.code', 'USD')->assertJsonPath('data.decimal_places', 2)
        ->assertJsonPath('data.is_base', false)->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.name_ar', 'دولار أمريكي')->assertJsonPath('data.symbol', 'US$');

    $usd->refresh();
    expect([$usd->code, $usd->decimal_places, $usd->is_base, $usd->is_active, $usd->name_en])->toBe(['USD', 2, false, true, 'US dollar'])
        ->and(cur($owner, 'ILS')->is_base)->toBeTrue();
    // The three names are the form's required fields.
    send($owner, 'PUT', "/api/v1/currencies/{$usd->id}", ['name_ar' => ''])->assertStatus(422)
        ->assertJsonValidationErrors(['name_ar', 'name_en', 'symbol']);
});

it('V-09 refuses to switch off the base currency', function () {
    $owner = company();
    $ils = cur($owner, 'ILS');
    $audit = inCo($owner, fn () => AuditLog::query()->count());

    send($owner, 'POST', "/api/v1/currencies/{$ils->id}/deactivate")->assertStatus(409)->assertJsonPath('code', 'base_currency_locked');

    expect($ils->refresh()->is_active)->toBeTrue()
        ->and(inCo($owner, fn () => AuditLog::query()->count()))->toBe($audit);
});

it('V-09 keeps the base currency after the first posting', function () {
    // Changes the base to USD before any entry (accepted), posts an entry, changes it back (refused), switches the base off (refused).
    $owner = Books::company();
    send($owner, 'PUT', '/api/v1/settings', ['company' => ['base_currency_code' => 'USD']])->assertOk()
        ->assertJsonPath('data.company.base_currency_code', 'USD')->assertJsonPath('data.base_currency_locked', false);

    $usd = ['currency_id' => Books::cur('USD')->id];
    Books::posting()->post(Books::draft([Books::line('1101', '100.00', '0', $usd), Books::line('3101', '0', '100.00', $usd)]));
    $audit = inCo($owner, fn () => AuditLog::query()->count());

    send($owner, 'PUT', '/api/v1/settings', ['company' => ['base_currency_code' => 'ILS']])->assertStatus(409)
        ->assertJsonPath('code', 'base_currency_locked');
    send($owner, 'POST', '/api/v1/currencies/'.Books::cur('USD')->id.'/deactivate')->assertStatus(409)
        ->assertJsonPath('code', 'base_currency_locked');

    expect(DB::table('tenants')->where('id', $owner->tenant_id)->value('base_currency_code'))->toBe('USD')
        ->and(Currency::query()->where('is_base', true)->pluck('code')->all())->toBe(['USD'])
        ->and(Books::cur('USD')->is_active)->toBeTrue()
        ->and(inCo($owner, fn () => AuditLog::query()->count()))->toBe($audit);
    send($owner, 'GET', '/api/v1/settings')->assertOk()->assertJsonPath('data.base_currency_locked', true);
});

it('lists the latest rate of each currency', function () {
    $owner = company();
    rate($owner, 'USD', '2026-03-01', '3.70000000');
    rate($owner, 'USD', '2026-03-15', '3.75000000');
    rate($owner, 'JOD', '2026-02-01', '5.20000000');
    // 20 more currencies, each with three rates: a page of 23 still reads its rates in one query.
    inCo($owner, function () use ($owner) {
        foreach (range(1, 20) as $i) {
            $currency = Currency::factory()->create(['code' => 'QA'.chr(65 + $i)]);
            foreach (['2026-01-01', '2026-01-02', '2026-01-03'] as $day => $date) {
                ExchangeRate::factory()->create(['currency_id' => $currency->id, 'rate_date' => $date, 'rate' => "1.{$day}000000", 'created_by' => $owner->id]);
            }
        }
    });

    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = send($owner, 'GET', '/api/v1/currencies')->assertOk();
    $currencyQueries = array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'currencies')
        || str_contains($query['query'], 'exchange_rates'));
    DB::disableQueryLog();

    $rows = collect((array) $response->json('data'))->keyBy('code');
    expect($rows)->toHaveCount(23)
        ->and($response->json('meta'))->toMatchArray(['page' => 1, 'per_page' => 100, 'total' => 23])
        ->and(array_keys($rows['USD']))->toBe(['id', 'code', 'name_ar', 'name_en', 'symbol', 'decimal_places', 'is_base', 'is_active',
            'latest_rate', 'latest_rate_date'])
        ->and([$rows['USD']['latest_rate'], $rows['USD']['latest_rate_date']])->toBe(['3.75000000', '2026-03-15'])
        ->and([$rows['JOD']['latest_rate'], $rows['JOD']['latest_rate_date']])->toBe(['5.20000000', '2026-02-01'])
        // The base currency counts at rate 1, with no date (decision 85).
        ->and([$rows['ILS']['latest_rate'], $rows['ILS']['latest_rate_date'], $rows['ILS']['is_base']])->toBe(['1.00000000', null, true])
        ->and([$rows['QAB']['latest_rate'], $rows['QAB']['latest_rate_date']])->toBe(['1.20000000', '2026-01-03'])
        ->and($rows->keys()->all())->toBe($rows->keys()->sort()->values()->all())
        // The count of the page and the page with its rates: no query per row.
        ->and($currencyQueries)->toHaveCount(2);
});

it('filters by status and sorts by code either way', function () {
    $owner = company();
    inCo($owner, fn () => Currency::query()->where('code', 'JOD')->update(['is_active' => false]));

    expect(array_column((array) send($owner, 'GET', '/api/v1/currencies?filter[is_active]=1')->assertOk()->json('data'), 'code'))->toBe(['ILS', 'USD'])
        ->and(array_column((array) send($owner, 'GET', '/api/v1/currencies?filter[is_active]=0')->json('data'), 'code'))->toBe(['JOD'])
        ->and(array_column((array) send($owner, 'GET', '/api/v1/currencies?sort=-code')->json('data'), 'code'))->toBe(['USD', 'JOD', 'ILS'])
        ->and(array_column((array) send($owner, 'GET', '/api/v1/currencies?per_page=2&page=2')->json('data'), 'code'))->toBe(['USD']);
    send($owner, 'GET', '/api/v1/currencies?sort=name_ar')->assertStatus(422)->assertJsonValidationErrors(['sort']);
    send($owner, 'GET', '/api/v1/currencies?per_page=101')->assertStatus(422)->assertJsonValidationErrors(['per_page']);
    send($owner, 'GET', '/api/v1/currencies?filter[is_active]=yes')->assertStatus(422)->assertJsonValidationErrors(['filter.is_active']);
});

it('switches a foreign currency off and on, each once in the audit log', function () {
    $owner = company();
    $usd = cur($owner, 'USD');
    $audit = inCo($owner, fn () => AuditLog::query()->count());

    send($owner, 'POST', "/api/v1/currencies/{$usd->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    send($owner, 'POST', "/api/v1/currencies/{$usd->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    send($owner, 'POST', "/api/v1/currencies/{$usd->id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
    send($owner, 'POST', "/api/v1/currencies/{$usd->id}/activate")->assertOk()->assertJsonPath('data.is_active', true);

    expect(inCo($owner, fn () => AuditLog::query()->count()))->toBe($audit + 2);
});

it('a viewer lists the currencies and may not write them', function () {
    $owner = company();
    $usd = cur($owner, 'USD');

    foreach (['viewer', 'data_entry'] as $role) {
        $user = staff($owner, $role);
        send($user, 'GET', '/api/v1/currencies')->assertOk()->assertJsonCount(3, 'data');
        send($user, 'POST', '/api/v1/currencies', form())->assertForbidden()->assertJsonPath('code', 'forbidden');
        send($user, 'PUT', "/api/v1/currencies/{$usd->id}", form())->assertForbidden();
        send($user, 'POST', "/api/v1/currencies/{$usd->id}/deactivate")->assertForbidden();
        send($user, 'POST', "/api/v1/currencies/{$usd->id}/activate")->assertForbidden();
    }
    send(staff($owner, 'accountant'), 'POST', '/api/v1/currencies', form())->assertCreated();

    expect($usd->refresh()->is_active)->toBeTrue();
});

it('another company\'s currency answers 404 and its rates never show', function () {
    $owner = company();
    $other = company('owner@other.test');
    rate($other, 'USD', '2026-03-20', '3.80000000');
    $theirs = cur($other, 'USD');

    foreach (['PUT' => '', 'POST' => '/deactivate'] as $method => $suffix) {
        send($owner, $method, "/api/v1/currencies/{$theirs->id}{$suffix}", form())->assertNotFound()->assertJsonPath('code', 'not_found');
    }
    send($owner, 'POST', "/api/v1/currencies/{$theirs->id}/activate")->assertNotFound();
    $rows = collect((array) send($owner, 'GET', '/api/v1/currencies')->json('data'))->keyBy('code');

    expect($rows->pluck('id')->all())->not->toContain($theirs->id)
        ->and($rows['USD']['latest_rate'])->toBeNull()
        ->and($theirs->refresh()->is_active)->toBeTrue();
});
