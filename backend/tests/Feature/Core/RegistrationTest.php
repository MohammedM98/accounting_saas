<?php

namespace Tests\Feature\Core\Registration;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Core\Notifications\VerifyEmail;
use App\Support\Rules\PasswordRule;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Tests\Support\Browser;

use function Pest\Laravel\postJson;
use function Pest\Laravel\travel;
use function Pest\Laravel\withServerVariables;

/*
| POST /api/v1/register (docs/packages/PK-01.md, PK-01-P3-02): the first seven acceptance examples of
| section 2, then the form's other edges. The company, its three currencies, its default branch and
| its owner are written in one transaction; the owner is signed in; the verification email is queued.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(function () {
    app()['env'] = 'testing';
    Branch::flushEventListeners();
    app(TenantContext::class)->clear();
});

/**
 * A valid form; $company and $user replace its fields.
 *
 * @param  array<string, mixed>  $company
 * @param  array<string, mixed>  $user
 * @return array<string, array<string, mixed>>
 */
function form(array $company = [], array $user = []): array
{
    return [
        'company' => [...['name' => 'شركة الأمل للتجارة', 'legal_name' => null, 'tax_number' => null, 'base_currency_code' => 'ILS'], ...$company],
        'user' => [...['name' => 'سامي', 'email' => 'owner@alamal.ps', 'phone' => '0599000000',
            'password' => 'amal2026pass', 'password_confirmation' => 'amal2026pass'], ...$user],
    ];
}

/** @return array<string, int> the rows of the four tables registration writes */
function rows(): array
{
    return collect(['tenants', 'currencies', 'branches', 'users'])->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
}

/** @return array<string, mixed> the company's currencies by code, read as that company */
function currenciesOf(int $tenantId): array
{
    return app(TenantContext::class)->run($tenantId, fn () => Currency::query()->orderBy('id')->get()
        ->mapWithKeys(fn (Currency $c) => [$c->code => [$c->name_ar, $c->symbol, $c->decimal_places, $c->is_base]])->all());
}

it('registers a new email with base currency ILS: 201, signed in, one default branch and the currencies ILS, USD and JOD', function () {
    $response = postJson('/api/v1/register', form(), ['Origin' => config('cors.allowed_origins')[0]]);

    $owner = User::forSignIn()->where('email', 'owner@alamal.ps')->sole();
    $tenant = Tenant::query()->findOrFail($owner->tenant_id);
    $response->assertCreated()->assertExactJson(['data' => [
        'tenant' => ['id' => $tenant->id, 'name' => 'شركة الأمل للتجارة'],
        'user' => ['id' => $owner->id, 'name' => 'سامي', 'email' => 'owner@alamal.ps'],
    ]]);

    // Signed in through the cookie session of the frontend's origin.
    expect(session()->get(Auth::guard('web')->getName()))->toBe($owner->id)
        ->and($tenant->base_currency_code)->toBe('ILS')
        ->and(currenciesOf($tenant->id))->toBe([
            'ILS' => ['شيكل', '₪', 2, true],
            'USD' => ['دولار أمريكي', '$', 2, false],
            'JOD' => ['دينار أردني', 'د.أ', 3, false],
        ]);

    $branch = app(TenantContext::class)->run($tenant->id, fn () => Branch::query()->sole());
    expect($branch->only('code', 'name', 'is_default', 'is_active'))->toBe(['code' => 'MAIN', 'name' => 'الفرع الرئيسي', 'is_default' => true, 'is_active' => true])
        ->and($owner->only('is_owner', 'is_platform_owner', 'is_active', 'branch_id', 'phone'))
        ->toBe(['is_owner' => true, 'is_platform_owner' => false, 'is_active' => true, 'branch_id' => $branch->id, 'phone' => '0599000000'])
        ->and($owner->password)->toStartWith('$2y$');
    Notification::assertSentTo($owner, VerifyEmail::class);
});

it('registration seeds VAT16 on vat_output and vat_input as both defaults', function () {
    postJson('/api/v1/register', form())->assertCreated();
    $owner = User::forSignIn()->where('email', 'owner@alamal.ps')->sole();

    app(TenantContext::class)->run((int) $owner->tenant_id, function () {
        $tax = Tax::query()->sole();
        expect($tax->only('code', 'name', 'rate', 'is_active'))->toBe(['code' => 'VAT16', 'name' => 'ضريبة القيمة المضافة 16%', 'rate' => '16.0000', 'is_active' => true])
            ->and([$tax->salesAccount?->code, $tax->salesAccount?->system_key, $tax->purchaseAccount?->code, $tax->purchaseAccount?->system_key])
            ->toBe(['2103', 'vat_output', '1105', 'vat_input'])
            ->and(TenantSetting::whereIn('key', ['default_sales_tax_id', 'default_purchase_tax_id'])->orderBy('key')->pluck('value', 'key')->all())
            ->toBe(['default_purchase_tax_id' => $tax->id, 'default_sales_tax_id' => $tax->id]);
    });
});

it('registers with base currency USD: tenants.base_currency_code is USD and only the USD row has is_base = 1', function () {
    postJson('/api/v1/register', form(['base_currency_code' => 'USD']))->assertCreated();

    $tenant = Tenant::query()->sole();
    expect($tenant->base_currency_code)->toBe('USD')
        ->and(array_keys(array_filter(currenciesOf($tenant->id), fn ($c) => $c[3])))->toBe(['USD']);
});

it('stores Owner@AlAmal.PS as owner@alamal.ps', function () {
    postJson('/api/v1/register', form(user: ['email' => 'Owner@AlAmal.PS']))->assertCreated()
        ->assertJsonPath('data.user.email', 'owner@alamal.ps');

    expect(DB::table('users')->value('email'))->toBe('owner@alamal.ps');
});

it('refuses an email of a user of another company with email_taken and adds no row', function () {
    postJson('/api/v1/register', form(user: ['email' => 'owner@alamal.ps']))->assertCreated();
    $before = rows();

    postJson('/api/v1/register', form(['name' => 'شركة أخرى'], ['email' => 'OWNER@alamal.ps']))
        ->assertStatus(422)->assertExactJson([
            'message' => __('errors.email_taken', [], 'ar'), 'code' => 'email_taken',
            'errors' => ['user.email' => [__('errors.email_taken', [], 'ar')]],
        ]);
    expect(rows())->toBe($before);
});

it('refuses the password abc123 with password_weak', function () {
    postJson('/api/v1/register', form(user: ['password' => 'abc123', 'password_confirmation' => 'abc123']))
        ->assertStatus(422)->assertJsonPath('code', 'password_weak')
        ->assertJsonPath('errors', ['user.password' => [__('errors.password_weak', [], 'ar')]]);

    // Ten characters are not enough without both letters and numbers.
    foreach (['abcdefghijk', '12345678901'] as $weak) {
        postJson('/api/v1/register', form(user: ['password' => $weak, 'password_confirmation' => $weak]))->assertJsonPath('code', 'password_weak');
    }
    expect(rows())->toBe(['tenants' => 0, 'currencies' => 0, 'branches' => 0, 'users' => 0]);
});

it('refuses a password longer than 72 bytes with password_weak', function () {
    // bcrypt reads 72 bytes and drops the rest (decision 48): 73 bytes, and 32 Arabic letters with 10 digits (74 bytes).
    foreach ([str_repeat('a', 63).'1234567890', str_repeat('ك', 32).'1234567890'] as $long) {
        postJson('/api/v1/register', form(user: ['password' => $long, 'password_confirmation' => $long]))
            ->assertStatus(422)->assertJsonPath('code', 'password_weak')
            ->assertJsonPath('errors', ['user.password' => [__('errors.password_too_long', [], 'ar')]]);
    }
    expect(rows())->toBe(['tenants' => 0, 'currencies' => 0, 'branches' => 0, 'users' => 0]);

    // 72 bytes exactly registers.
    $edge = str_repeat('a', 62).'1234567890';
    postJson('/api/v1/register', form(user: ['password' => $edge, 'password_confirmation' => $edge]))->assertCreated();
});

it('stores nothing when the default branch insert fails', function () {
    config(['app.debug' => false]);
    Branch::creating(fn () => throw new RuntimeException('the branch insert fails'));

    postJson('/api/v1/register', form())->assertStatus(500);

    expect(rows())->toBe(['tenants' => 0, 'currencies' => 0, 'branches' => 0, 'users' => 0]);
    Notification::assertNothingSent();
});

it('answers 201 and reports it when the verification email cannot be queued', function () {
    Exceptions::fake();
    Notification::shouldReceive('send')->andThrow(new RuntimeException('the queue is down'));

    postJson('/api/v1/register', form())->assertCreated();

    expect(rows())->toBe(['tenants' => 1, 'currencies' => 3, 'branches' => 1, 'users' => 1]);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'the queue is down');
});

it('refuses a sixth registration from one IP in an hour with 429 too_many_attempts', function () {
    for ($i = 1; $i <= 5; $i++) {
        postJson('/api/v1/register', form(user: ['email' => "owner{$i}@alamal.ps"]))->assertCreated();
    }

    postJson('/api/v1/register', form(user: ['email' => 'owner6@alamal.ps']))
        ->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertHeader('Retry-After');
    // Per IP: another address may still register.
    withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->postJson('/api/v1/register', form(user: ['email' => 'owner6@alamal.ps']))->assertCreated();
    // An hour later the first address may register again.
    travel(61)->minutes();
    postJson('/api/v1/register', form(user: ['email' => 'owner7@alamal.ps']))->assertCreated();
});

it('SB-04 ignores the fields the form does not list', function () {
    $other = Tenant::factory()->create();

    postJson('/api/v1/register', [
        'company' => [...form()['company'], 'status' => 'suspended', 'country_code' => 'JO', 'id' => 999],
        'user' => [...form()['user'], 'tenant_id' => $other->id, 'is_platform_owner' => true, 'is_owner' => false,
            'is_active' => false, 'email_verified_at' => '2026-01-01 00:00:00', 'branch_id' => 1],
    ])->assertCreated();

    $owner = User::forSignIn()->where('email', 'owner@alamal.ps')->sole();
    $tenant = Tenant::query()->findOrFail($owner->tenant_id);
    expect($tenant->id)->not->toBe($other->id)
        ->and($tenant->status->value)->toBe('active')
        ->and($tenant->country_code)->toBe('PS')
        ->and($owner->only('is_platform_owner', 'is_owner', 'is_active', 'email_verified_at'))
        ->toBe(['is_platform_owner' => false, 'is_owner' => true, 'is_active' => true, 'email_verified_at' => null]);
});

it('refuses a form with missing or wrong fields with validation_failed', function (array $company, array $user, string $field) {
    postJson('/api/v1/register', form($company, $user))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors($field);
    expect(rows()['tenants'])->toBe(0);
})->with([
    'no company name' => [['name' => ''], [], 'company.name'],
    'a company name over 150' => [['name' => str_repeat('ا', 151)], [], 'company.name'],
    'a currency not offered' => [['base_currency_code' => 'EUR'], [], 'company.base_currency_code'],
    'no owner name' => [[], ['name' => null], 'user.name'],
    'not an email' => [[], ['email' => 'owner.alamal.ps'], 'user.email'],
    'a phone over 30' => [[], ['phone' => str_repeat('9', 31)], 'user.phone'],
    'a confirmation that differs' => [[], ['password_confirmation' => 'other2026pass'], 'user.password'],
]);

it('registers a client that is not the frontend without a session', function () {
    postJson('/api/v1/register', form())->assertCreated();

    expect(rows())->toBe(['tenants' => 1, 'currencies' => 3, 'branches' => 1, 'users' => 1]);
});

it('SB-07 refuses a breached password in production only', function () {
    $breached = 'amal2026pass';
    $hash = strtoupper(sha1($breached));
    Http::fake(['api.pwnedpasswords.com/range/'.substr($hash, 0, 5) => Http::response(substr($hash, 5).':42')]);
    $check = fn () => Validator::make(['password' => $breached], ['password' => [new PasswordRule]])->errors()->all();

    expect($check())->toBe([]);
    app()['env'] = 'production';
    try {
        expect($check())->toBe([__('errors.password_weak', [], 'ar')]);
    } finally {
        app()['env'] = 'testing';
    }
});

it('registering a company in a browser ends the remember-me sign-in an earlier user left there', function () {
    $tenant = Tenant::factory()->create();
    $earlier = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create(['email' => 'sami@alamal.ps']));
    config(['session.driver' => 'database']);
    app()['env'] = 'local';
    $browser = new Browser(Browser::frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $browser->send('POST', '/api/v1/login', ['email' => $earlier->email, 'password' => 'password', 'remember' => true])->assertOk();

    $browser->send('POST', '/api/v1/register', form())->assertCreated();

    // The new owner's session ends; the cookie the earlier user left must not sign them back in.
    unset($browser->cookies[config('session.cookie')]);
    $browser->send('GET', '/api/v1/me')->assertUnauthorized();
});
