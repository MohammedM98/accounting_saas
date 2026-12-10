<?php

namespace Tests\Feature\Accounting\ExchangeRates;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Rules\RateValue;
use App\Modules\Accounting\Services\ExchangeRateService;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;

/*
| The exchange rates of S2-03 (docs/packages/PK-04.md section 1, PK-04-P3-06): the list, add, edit and
| delete on currencies.manage, and GET /api/v1/exchange-rates/latest for the document forms. V-08: a
| rate is above zero with up to eight decimals, one per currency and date, never for the base
| currency (which counts at rate 1); PostingService's part of V-08 is PK-05's.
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
    return inCo($owner, fn () => User::factory()->role($role)->create(['name' => "موظف {$role}", 'email' => "{$role}.{$owner->tenant_id}@nour.test"]));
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

/** A rate of $code on $date stored directly; its id. */
function stored(User $owner, string $code, string $date, string $rate): int
{
    return inCo($owner, fn () => ExchangeRate::factory()->create(['currency_id' => cur($owner, $code)->id, 'rate_date' => $date,
        'rate' => $rate, 'created_by' => $owner->id])->id);
}

/**
 * The body of the new-rate form of S2-03 for $code.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function form(User $owner, string $code = 'USD', array $with = []): array
{
    return $with + ['currency_id' => cur($owner, $code)->id, 'rate_date' => '2026-03-10', 'rate' => '3.70'];
}

function rates(User $owner): int
{
    return inCo($owner, fn () => ExchangeRate::query()->count());
}

// The step's tests by name.

it('V-08 refuses zero, duplicate and base-currency rates', function () {
    $owner = company();

    foreach (['0', '-1', '0.00000000'] as $rate) {
        send($owner, 'POST', '/api/v1/exchange-rates', form($owner, with: ['rate' => $rate]))->assertStatus(422)
            ->assertJsonPath('code', 'rate_invalid')->assertJsonValidationErrors(['rate']);
    }
    send($owner, 'POST', '/api/v1/exchange-rates', form($owner))->assertCreated();
    send($owner, 'POST', '/api/v1/exchange-rates', form($owner, with: ['rate' => '3.75']))->assertStatus(422)
        ->assertJsonPath('code', 'rate_date_taken')->assertJsonValidationErrors(['rate_date']);
    send($owner, 'POST', '/api/v1/exchange-rates', form($owner, 'ILS'))->assertStatus(422)
        ->assertJsonPath('code', 'rate_invalid')->assertJsonValidationErrors(['currency_id']);

    expect(rates($owner))->toBe(1);
});

it('V-08 stores an ILS line sent at rate 2 at rate 1', function () {
    // Posts an entry with an ILS line sent at rate 2 and checks the line was stored at rate 1 (PostingService).
    $owner = Books::company();
    $id = send($owner, 'POST', '/api/v1/journal-entries', [...Books::head(), 'lines' => [
        Books::line('1101', '100.00', '0', ['exchange_rate' => '2']), Books::line('3101', '0', '100.00', ['exchange_rate' => '2.00000000']),
    ]])->assertCreated()->json('data.id');
    send($owner, 'POST', "/api/v1/journal-entries/{$id}/post")->assertOk()->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.total_debit', '100.0000');

    expect(JournalLine::query()->where('journal_entry_id', $id)->orderBy('line_no')->get()
        ->map->only(['exchange_rate', 'debit', 'credit', 'base_debit', 'base_credit'])->all())->toBe([
            ['exchange_rate' => '1.00000000', 'debit' => '100.0000', 'credit' => '0.0000', 'base_debit' => '100.0000', 'base_credit' => '0.0000'],
            ['exchange_rate' => '1.00000000', 'debit' => '0.0000', 'credit' => '100.0000', 'base_debit' => '0.0000', 'base_credit' => '100.0000'],
        ]);
});

it('Given USD rates 3.70 on 01/03/2026 and 3.75 on 15/03/2026, when the latest rate for 10/03/2026 is asked, then it is 3.70000000 dated 2026-03-01; for 20/03/2026 it is 3.75000000; for ILS it is 1.00000000 with no date; for JOD with no rate data is null', function () {
    $owner = company();
    stored($owner, 'USD', '2026-03-01', '3.70');
    stored($owner, 'USD', '2026-03-15', '3.75');
    [$usd, $ils, $jod] = [cur($owner, 'USD')->id, cur($owner, 'ILS')->id, cur($owner, 'JOD')->id];

    send($owner, 'GET', "/api/v1/exchange-rates/latest?currency_id={$usd}&date=2026-03-10")->assertOk()
        ->assertExactJson(['data' => ['currency_id' => $usd, 'rate' => '3.70000000', 'rate_date' => '2026-03-01']]);
    send($owner, 'GET', "/api/v1/exchange-rates/latest?currency_id={$usd}&date=2026-03-20")->assertOk()
        ->assertExactJson(['data' => ['currency_id' => $usd, 'rate' => '3.75000000', 'rate_date' => '2026-03-15']]);
    // The day of a rate is its own latest; a day before the first rate has none.
    send($owner, 'GET', "/api/v1/exchange-rates/latest?currency_id={$usd}&date=2026-03-15")->assertJsonPath('data.rate', '3.75000000');
    send($owner, 'GET', "/api/v1/exchange-rates/latest?currency_id={$usd}&date=2026-02-28")->assertOk()->assertExactJson(['data' => null]);
    send($owner, 'GET', "/api/v1/exchange-rates/latest?currency_id={$ils}&date=2026-03-10")->assertOk()
        ->assertExactJson(['data' => ['currency_id' => $ils, 'rate' => '1.00000000', 'rate_date' => null]]);
    send($owner, 'GET', "/api/v1/exchange-rates/latest?currency_id={$jod}&date=2026-03-10")->assertOk()->assertExactJson(['data' => null]);
});

it('the latest rate answers data entry and refuses a viewer', function () {
    $owner = company();
    stored($owner, 'USD', '2026-03-01', '3.70');
    $uri = '/api/v1/exchange-rates/latest?currency_id='.cur($owner, 'USD')->id.'&date=2026-03-10';

    $entry = staff($owner, 'data_entry');
    foreach ([$entry, staff($owner, 'accountant')] as $user) {
        send($user, 'GET', $uri)->assertOk()->assertJsonPath('data.rate', '3.70000000');
    }
    send(staff($owner, 'viewer'), 'GET', $uri)->assertForbidden()->assertJsonPath('code', 'forbidden');
    // The rest of the resource is currencies.manage only.
    send($entry, 'GET', '/api/v1/exchange-rates?filter[currency_id]='.cur($owner, 'USD')->id)->assertForbidden();
    send($entry, 'POST', '/api/v1/exchange-rates', form($owner, with: ['rate_date' => '2026-03-11']))->assertForbidden();
});

// The rest of the contract.

it('adds a rate as eight decimals, by the signed-in user, with one audit row', function () {
    $owner = company();
    $accountant = staff($owner, 'accountant');
    $audit = inCo($owner, fn () => AuditLog::query()->count());

    $response = send($accountant, 'POST', '/api/v1/exchange-rates', form($owner, with: ['rate' => '3.7', 'created_by' => $owner->id, 'tenant_id' => 99]))
        ->assertCreated();

    $rate = inCo($owner, fn () => ExchangeRate::query()->sole());
    expect($response->json('data'))->toBe(['id' => $rate->id, 'currency_id' => cur($owner, 'USD')->id, 'rate_date' => '2026-03-10',
        'rate' => '3.70000000', 'created_by' => ['id' => $accountant->id, 'name' => 'موظف accountant'],
        'updated_at' => $rate->updated_at?->toJSON()])
        ->and($rate->created_by)->toBe($accountant->id)
        ->and($rate->tenant_id)->toBe($owner->tenant_id)
        ->and(inCo($owner, fn () => AuditLog::query()->count()))->toBe($audit + 1)
        ->and(inCo($owner, fn () => AuditLog::query()->latest('id')->value('event')))->toBe('created');
});

it('refuses a rate that is not a positive string of up to ten digits and eight decimals, and a missing field', function () {
    $owner = company();

    foreach (['3.123456789', '12345678901', 'abc', '3,70', '3.70x', '1e2', '', '.5', '3.', 3.7, 4] as $rate) {
        send($owner, 'POST', '/api/v1/exchange-rates', form($owner, with: ['rate' => $rate]))->assertStatus(422)
            ->assertJsonValidationErrors(['rate']);
    }
    // The regex ends in \z: a newline after the digits, which TrimStrings hides over HTTP, is refused too.
    expect(validator(['rate' => "3.70\n"], ['rate' => [new RateValue]])->fails())->toBeTrue();
    send($owner, 'POST', '/api/v1/exchange-rates', form($owner, with: ['rate' => '0.00000001']))->assertCreated();
    send($owner, 'POST', '/api/v1/exchange-rates', form($owner, with: ['rate' => '9999999999.99999999', 'rate_date' => '2026-03-11']))
        ->assertCreated()->assertJsonPath('data.rate', '9999999999.99999999');
    send($owner, 'POST', '/api/v1/exchange-rates', [])->assertStatus(422)->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors(['currency_id', 'rate_date', 'rate']);
    send($owner, 'POST', '/api/v1/exchange-rates', form($owner, with: ['rate_date' => '10/03/2026']))->assertStatus(422)
        ->assertJsonValidationErrors(['rate_date']);

    expect(rates($owner))->toBe(2);
});

it('edits the rate and the date of a rate, never its currency, and a date taken is refused', function () {
    $owner = company();
    $id = stored($owner, 'USD', '2026-03-01', '3.70');
    stored($owner, 'USD', '2026-03-15', '3.75');
    $audit = inCo($owner, fn () => AuditLog::query()->count());

    send($owner, 'PUT', "/api/v1/exchange-rates/{$id}", ['rate_date' => '2026-03-01', 'rate' => '3.80', 'currency_id' => cur($owner, 'JOD')->id])
        ->assertOk()->assertJsonPath('data.rate', '3.80000000')->assertJsonPath('data.currency_id', cur($owner, 'USD')->id)
        ->assertJsonPath('data.created_by.id', $owner->id);
    send($owner, 'PUT', "/api/v1/exchange-rates/{$id}", ['rate_date' => '2026-03-15', 'rate' => '3.80'])->assertStatus(422)
        ->assertJsonPath('code', 'rate_date_taken')->assertJsonValidationErrors(['rate_date']);
    send($owner, 'PUT', "/api/v1/exchange-rates/{$id}", ['rate_date' => '2026-03-02', 'rate' => '0'])->assertStatus(422)
        ->assertJsonPath('code', 'rate_invalid');
    send($owner, 'PUT', "/api/v1/exchange-rates/{$id}", ['rate_date' => '2026-03-02', 'rate' => '3.80'])->assertOk()
        ->assertJsonPath('data.rate_date', '2026-03-02');

    expect(inCo($owner, fn () => AuditLog::query()->count()))->toBe($audit + 2)
        ->and(inCo($owner, fn () => ExchangeRate::query()->find($id)?->currency_id))->toBe(cur($owner, 'USD')->id);
});

it('deletes a rate with its audit row', function () {
    $owner = company();
    $id = stored($owner, 'USD', '2026-03-01', '3.70');

    send($owner, 'DELETE', "/api/v1/exchange-rates/{$id}")->assertOk()->assertExactJson(['data' => ['deleted' => true]]);

    expect(rates($owner))->toBe(0)
        ->and(inCo($owner, fn () => AuditLog::query()->latest('id')->first(['event', 'auditable_type'])?->only(['event', 'auditable_type'])))
        ->toBe(['event' => 'deleted', 'auditable_type' => 'exchange_rates']);
});

it('lists the rates of one currency newest first, by date range, 25 a page', function () {
    $owner = company();
    foreach (range(1, 30) as $day) {
        stored($owner, 'USD', sprintf('2026-03-%02d', $day), '3.'.str_pad((string) $day, 2, '0', STR_PAD_LEFT));
    }
    stored($owner, 'JOD', '2026-03-05', '5.20');
    $usd = cur($owner, 'USD')->id;

    $page = send($owner, 'GET', "/api/v1/exchange-rates?filter[currency_id]={$usd}")->assertOk();
    expect($page->json('meta'))->toBe(['page' => 1, 'per_page' => 25, 'total' => 30])
        ->and($page->json('data.0'))->toMatchArray(['currency_id' => $usd, 'rate_date' => '2026-03-30', 'rate' => '3.30000000',
            'created_by' => ['id' => $owner->id, 'name' => 'سامي خليل']])
        ->and(array_keys((array) $page->json('data.0')))->toBe(['id', 'currency_id', 'rate_date', 'rate', 'created_by', 'updated_at']);

    $range = send($owner, 'GET', "/api/v1/exchange-rates?filter[currency_id]={$usd}&filter[date_from]=2026-03-05&filter[date_to]=2026-03-07&sort=rate_date");
    expect(array_column((array) $range->json('data'), 'rate_date'))->toBe(['2026-03-05', '2026-03-06', '2026-03-07']);

    send($owner, 'GET', '/api/v1/exchange-rates')->assertStatus(422)->assertJsonValidationErrors(['filter.currency_id']);
    send($owner, 'GET', "/api/v1/exchange-rates?filter[currency_id]={$usd}&sort=rate")->assertStatus(422)->assertJsonValidationErrors(['sort']);
    send($owner, 'GET', "/api/v1/exchange-rates?filter[currency_id]={$usd}&filter[date_from]=2026-03-07&filter[date_to]=2026-03-05")
        ->assertStatus(422)->assertJsonValidationErrors(['filter.date_to']);
    send($owner, 'GET', "/api/v1/exchange-rates?filter[currency_id]={$usd}&filter[date_from]=bad&filter[date_to]=2026-03-05")
        ->assertStatus(422)->assertJsonValidationErrors(['filter.date_from'])->assertJsonMissingValidationErrors(['filter.date_to']);
});

it('the latest rate needs a currency of the company and a date', function () {
    $owner = company();
    $other = company('owner@other.test');
    stored($other, 'USD', '2026-03-01', '3.70');

    send($owner, 'GET', '/api/v1/exchange-rates/latest')->assertStatus(422)->assertJsonValidationErrors(['currency_id', 'date']);
    send($owner, 'GET', '/api/v1/exchange-rates/latest?currency_id='.cur($other, 'USD')->id.'&date=2026-03-10')->assertStatus(422)
        ->assertJsonValidationErrors(['currency_id']);
});

it('another company\'s rate answers 404 and its currency is no currency here', function () {
    $owner = company();
    $other = company('owner@other.test');
    $theirs = stored($other, 'USD', '2026-03-01', '3.70');

    send($owner, 'PUT', "/api/v1/exchange-rates/{$theirs}", ['rate_date' => '2026-03-01', 'rate' => '3.80'])->assertNotFound()
        ->assertJsonPath('code', 'not_found');
    send($owner, 'DELETE', "/api/v1/exchange-rates/{$theirs}")->assertNotFound();
    send($owner, 'POST', '/api/v1/exchange-rates', form($other))->assertStatus(422)->assertJsonValidationErrors(['currency_id']);
    send($owner, 'GET', '/api/v1/exchange-rates?filter[currency_id]='.cur($other, 'USD')->id)->assertOk()->assertJsonCount(0, 'data');

    expect(inCo($other, fn () => ExchangeRate::query()->find($theirs)?->rate))->toBe('3.70000000');
});

it('the service refuses the base currency and a date taken, as two saves at once would', function () {
    $owner = company();
    stored($owner, 'USD', '2026-03-10', '3.70');

    // The Form Request has passed; the service meets the base currency under its lock, and the unique key.
    $thrown = fn (array $data) => inCo($owner, function () use ($data, $owner) {
        try {
            app(ExchangeRateService::class)->create($data, $owner);
        } catch (ApiException $e) {
            return [$e->status, $e->errorCode, array_keys($e->errors)];
        }

        return null;
    });

    expect($thrown(form($owner, 'ILS')))->toBe([422, 'rate_invalid', ['currency_id']])
        ->and($thrown(form($owner)))->toBe([422, 'rate_date_taken', ['rate_date']]);
});

it('assertNoneFor refuses while the currency has rates, on the base currency field', function () {
    $owner = company();
    $usd = cur($owner, 'USD');
    $call = fn () => inCo($owner, function () use ($usd) {
        try {
            app(ExchangeRateService::class)->assertNoneFor($usd);
        } catch (ApiException $e) {
            return [$e->status, $e->errorCode, array_keys($e->errors)];
        }

        return 'none';
    });

    expect($call())->toBe('none');
    stored($owner, 'USD', '2026-03-10', '3.70');
    expect($call())->toBe([422, 'validation_failed', ['company.base_currency_code']]);
});
