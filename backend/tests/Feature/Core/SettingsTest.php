<?php

namespace Tests\Feature\Core\Settings;

use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

/*
| The company settings (S1-12 parts 2 and 5; docs/packages/PK-03.md PK-03-P3-04): GET and PUT
| /api/v1/settings for settings.manage, a rule per key (decision 69), the base currency moved with
| currencies.is_base, one audit row per changed key and one on tenants, the three default settings
| written at registration, and the settings part of GET /api/v1/me that every user reads
| (decision 45).
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/** A company registered as S1-02 does it; its owner. */
function nour(string $email = 'owner@nour.test'): User
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'legal_name' => 'شركة النور للتجارة م.خ.م',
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

function member(User $owner, string $role): User
{
    return inCompanyOf($owner, fn () => User::factory()->role($role)->create(['email' => "{$role}@nour.test"]));
}

/** @return array<string, mixed> the company's settings as stored, key => decoded value */
function stored(User $owner): array
{
    return DB::table('tenant_settings')->where('tenant_id', $owner->tenant_id)->orderBy('key')->pluck('value', 'key')
        ->map(fn (?string $value) => json_decode($value ?? 'null', true))->all();
}

/** @return array<int, array<string, mixed>> the audit rows written after row $after */
function logsAfter(int $after): array
{
    return DB::table('audit_logs')->where('id', '>', $after)->orderBy('id')->get()
        ->map(fn ($row) => ['event' => $row->event, 'auditable_type' => $row->auditable_type,
            'old_values' => json_decode($row->old_values ?? 'null', true), 'new_values' => json_decode($row->new_values ?? 'null', true)])->all();
}

/** $user with confirmed two-factor, written without an audit row of its own. */
function withTwoFactor(User $user): User
{
    User::forSignIn()->whereKey($user->id)->update(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()]);

    return User::forSignIn()->findOrFail($user->id);
}

function lastLogId(): int
{
    return (int) DB::table('audit_logs')->max('id');
}

it('a new company has its five default settings, the two tax defaults naming its VAT16', function () {
    postJson('/api/v1/register', ['company' => ['name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'ILS'],
        'user' => ['name' => 'سامي', 'email' => 'owner@alamal.ps', 'password' => 'amal2026pass', 'password_confirmation' => 'amal2026pass']])
        ->assertCreated();
    $owner = User::forSignIn()->where('email', 'owner@alamal.ps')->sole();
    $default = inCompanyOf($owner, fn () => Branch::query()->where('is_default', true)->sole());
    $vat16 = inCompanyOf($owner, fn () => Tax::query()->where('code', 'VAT16')->sole()->id);

    expect(stored($owner))->toBe(['default_branch_id' => $default->id, 'default_purchase_tax_id' => $vat16, 'default_sales_tax_id' => $vat16,
        'fiscal_year_start_month' => 1, 'require_two_factor' => false])
        ->and($owner->branch_id)->toBe($default->id);
});

it('answers the company, every setting of S1-12 and base_currency_locked', function () {
    $owner = nour();
    $branchId = $owner->branch_id;
    $vat16 = inCompanyOf($owner, fn () => Tax::query()->where('code', 'VAT16')->sole()->id); // seeded by registration (PK-06)

    actingAs($owner, 'web')->getJson('/api/v1/settings')->assertOk()->assertExactJson(['data' => [
        'company' => ['name' => 'شركة النور للتجارة', 'legal_name' => 'شركة النور للتجارة م.خ.م', 'tax_number' => '562345678',
            'country_code' => 'PS', 'base_currency_code' => 'ILS', 'timezone' => 'Asia/Hebron', 'locale' => 'ar'],
        'settings' => ['company_address' => null, 'company_phone' => null, 'company_email' => null, 'logo_url' => null,
            'invoice_footer' => null, 'default_sales_tax_id' => $vat16, 'default_purchase_tax_id' => $vat16,
            'default_branch_id' => $branchId, 'fiscal_year_start_month' => 1, 'require_two_factor' => false],
        'base_currency_locked' => false,
    ]]);
});

it('saves the company data and the settings, and answers as GET', function () {
    $owner = nour();
    $owner = withTwoFactor($owner); // turning the requirement on below must not shut the owner out (SB-07)

    actingAs($owner, 'web')->putJson('/api/v1/settings', [
        'company' => ['name' => 'شركة النور', 'legal_name' => null, 'tax_number' => '999888777'],
        'settings' => ['company_address' => 'رام الله، شارع الإرسال', 'company_phone' => '022951234', 'company_email' => 'info@nour.test',
            'invoice_footer' => 'شكراً لتعاملكم', 'fiscal_year_start_month' => '4', 'require_two_factor' => true],
    ])->assertOk()
        ->assertJsonPath('data.company.name', 'شركة النور')
        ->assertJsonPath('data.company.legal_name', null)
        ->assertJsonPath('data.company.tax_number', '999888777')
        ->assertJsonPath('data.settings.company_address', 'رام الله، شارع الإرسال')
        ->assertJsonPath('data.settings.fiscal_year_start_month', 4)
        ->assertJsonPath('data.settings.require_two_factor', true);

    expect(stored($owner))->toMatchArray(['company_address' => 'رام الله، شارع الإرسال', 'company_phone' => '022951234',
        'company_email' => 'info@nour.test', 'invoice_footer' => 'شكراً لتعاملكم', 'fiscal_year_start_month' => 4, 'require_two_factor' => true])
        ->and(DB::table('tenants')->where('id', $owner->tenant_id)->first(['name', 'legal_name', 'tax_number']))
        ->toEqual((object) ['name' => 'شركة النور', 'legal_name' => null, 'tax_number' => '999888777']);

    // An empty value is stored as null (decision 69).
    actingAs($owner, 'web')->putJson('/api/v1/settings', ['settings' => ['company_address' => '']])->assertOk()
        ->assertJsonPath('data.settings.company_address', null);
    expect(stored($owner)['company_address'])->toBeNull();
});

it('Given the owner sets the base currency to USD before any entry, when the settings are saved, then tenants.base_currency_code is USD and only USD has is_base = 1', function () {
    $owner = nour();
    $before = lastLogId();

    actingAs($owner, 'web')->putJson('/api/v1/settings', ['company' => ['base_currency_code' => 'USD']])->assertOk()
        ->assertJsonPath('data.company.base_currency_code', 'USD');

    expect(DB::table('tenants')->where('id', $owner->tenant_id)->value('base_currency_code'))->toBe('USD')
        ->and(DB::table('currencies')->where('tenant_id', $owner->tenant_id)->where('is_base', true)->pluck('code')->all())->toBe(['USD'])
        ->and(logsAfter($before))->toBe([
            ['event' => 'updated', 'auditable_type' => 'currencies', 'old_values' => ['is_base' => true], 'new_values' => ['is_base' => false]],
            ['event' => 'updated', 'auditable_type' => 'currencies', 'old_values' => ['is_base' => false], 'new_values' => ['is_base' => true]],
            ['event' => 'updated', 'auditable_type' => 'tenants', 'old_values' => ['base_currency_code' => 'ILS'], 'new_values' => ['base_currency_code' => 'USD']],
        ]);
});

it('the base currency is locked after the first entry', function () {
    $owner = Books::company();
    $get = fn () => actingAs($owner, 'web')->getJson('/api/v1/settings')->assertOk()->json('data.base_currency_locked');
    $toUsd = fn () => actingAs($owner, 'web')->putJson('/api/v1/settings', ['company' => ['base_currency_code' => 'USD']]);
    expect($get())->toBeFalse();

    // A saved draft locks it too: its base-currency lines would post at rate 1 under a new base (decision of PK-05-P3-09).
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]);
    expect($get())->toBeTrue();
    $toUsd()->assertStatus(409)->assertJsonPath('code', 'base_currency_locked');
    Books::posting()->deleteDraft($draft);
    expect($get())->toBeFalse();

    // The first posted entry locks it for good, a reversal included.
    $entry = Books::posting()->post(Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]));
    Books::posting()->reverse($entry, '2026-03-11', 'عكس');
    $before = lastLogId();
    $toUsd()->assertStatus(409)->assertJsonPath('code', 'base_currency_locked')
        ->assertJsonPath('message', 'لا يمكن تغيير عملة الأساس بعد تسجيل أول قيد');
    expect($get())->toBeTrue()
        ->and(DB::table('tenants')->where('id', $owner->tenant_id)->value('base_currency_code'))->toBe('ILS')
        ->and(DB::table('currencies')->where('tenant_id', $owner->tenant_id)->where('is_base', true)->pluck('code')->all())->toBe(['ILS'])
        ->and(logsAfter($before))->toBe([]);

    // The same base and the other fields still save.
    actingAs($owner, 'web')->putJson('/api/v1/settings', ['company' => ['base_currency_code' => 'ILS', 'name' => 'شركة الأمل']])->assertOk()
        ->assertJsonPath('data.company.name', 'شركة الأمل')->assertJsonPath('data.base_currency_locked', true);
});

it('V-09 a draft invoice keeps the base currency', function () {
    $owner = Books::company();
    $get = fn () => actingAs($owner, 'web')->getJson('/api/v1/settings')->assertOk()->json('data.base_currency_locked');
    $toUsd = fn () => actingAs($owner, 'web')->putJson('/api/v1/settings', ['company' => ['base_currency_code' => 'USD']]);

    // An ILS draft is stored at rate 1: under a USD base its approval would book it at rate 1 (decision 156 (3)).
    $draft = Books::invoice('sales', Partner::factory()->customer()->create(), [Books::item('4101', '100.00')]);
    expect($get())->toBeTrue();
    $toUsd()->assertStatus(409)->assertJsonPath('code', 'base_currency_locked');

    app(TenantContext::class)->set((int) $owner->tenant_id);
    Books::invoices()->deleteDraft($draft);
    expect($get())->toBeFalse();
    $toUsd()->assertOk()->assertJsonPath('data.company.base_currency_code', 'USD');
});

it('refuses a new base currency that has stored rates', function () {
    $owner = nour();
    $usd = DB::table('currencies')->where('tenant_id', $owner->tenant_id)->where('code', 'USD')->value('id');
    inCompanyOf($owner, fn () => ExchangeRate::factory()->create(['currency_id' => $usd, 'rate_date' => '2026-03-10', 'created_by' => $owner->id]));
    $before = lastLogId();

    actingAs($owner, 'web')->putJson('/api/v1/settings', ['company' => ['base_currency_code' => 'USD']])
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['company.base_currency_code']);
    expect(DB::table('currencies')->where('tenant_id', $owner->tenant_id)->where('is_base', true)->pluck('code')->all())->toBe(['ILS'])
        ->and(DB::table('tenants')->where('id', $owner->tenant_id)->value('base_currency_code'))->toBe('ILS')
        ->and(lastLogId())->toBe($before);

    // Once its rates are deleted, USD may become the base (V-08: no rate is kept for the base currency).
    DB::table('exchange_rates')->where('currency_id', $usd)->delete();
    actingAs($owner, 'web')->putJson('/api/v1/settings', ['company' => ['base_currency_code' => 'USD']])->assertOk()
        ->assertJsonPath('data.company.base_currency_code', 'USD');
});

it('refuses a base currency the company does not have, or has switched off, and moves nothing', function () {
    $owner = nour();
    DB::table('currencies')->where('tenant_id', $owner->tenant_id)->where('code', 'JOD')->update(['is_active' => false]);

    foreach (['EUR', 'JOD', null] as $code) {
        actingAs($owner, 'web')->putJson('/api/v1/settings', ['company' => ['base_currency_code' => $code]])
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['company.base_currency_code']);
    }
    expect(DB::table('currencies')->where('tenant_id', $owner->tenant_id)->where('is_base', true)->pluck('code')->all())->toBe(['ILS']);
});

it('Given default_sales_tax_id set to a tax id of another company, when the settings are saved, then it is refused with 422 validation_failed on that key', function () {
    $owner = nour();
    $other = nour('owner@other.test');
    $settings = stored($owner); // its own VAT16 in both defaults, seeded by registration (PK-06)
    $theirs = inCompanyOf($other, fn () => Tax::query()->where('code', 'VAT16')->sole()->id);
    $before = lastLogId();

    foreach (['default_sales_tax_id', 'default_purchase_tax_id'] as $key) {
        actingAs($owner, 'web')->putJson('/api/v1/settings', ['settings' => [$key => $theirs]])
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(["settings.{$key}"]);
    }
    expect(stored($owner))->toBe($settings)->and(lastLogId())->toBe($before);
});

it('an unknown key is refused', function () {
    $owner = nour();
    $settings = stored($owner);
    $before = lastLogId();

    $refused = ['company.country_code' => 'JO', 'company.timezone' => 'UTC', 'company.locale' => 'en', 'company.status' => 'suspended',
        'settings.logo_url' => '/x.png', 'settings.logo_path' => 'tenants/1/x.png', 'settings.default_branch_id' => 1, 'settings.colour' => 'red'];
    foreach ($refused as $field => $value) {
        $body = [];
        data_set($body, $field, $value);
        actingAs($owner, 'web')->putJson('/api/v1/settings', $body)
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors([$field]);
    }
    // A known key beside an unknown one is not saved either.
    actingAs($owner, 'web')->putJson('/api/v1/settings', ['settings' => ['company_phone' => '022951234', 'colour' => 'red']])
        ->assertStatus(422)->assertJsonValidationErrors(['settings.colour']);

    expect(stored($owner))->toBe($settings)->and(lastLogId())->toBe($before)
        ->and(DB::table('tenants')->where('id', $owner->tenant_id)->first(['country_code', 'timezone', 'locale', 'status']))
        ->toEqual((object) ['country_code' => 'PS', 'timezone' => 'Asia/Hebron', 'locale' => 'ar', 'status' => 'active']);
});

it('checks each key by its own rule', function () {
    $owner = nour();
    $refused = ['company.name' => '', 'company.legal_name' => str_repeat('ا', 201), 'company.tax_number' => str_repeat('1', 31),
        'settings.company_address' => str_repeat('ا', 501), 'settings.company_phone' => str_repeat('1', 31),
        'settings.company_email' => 'not-an-email', 'settings.invoice_footer' => str_repeat('ا', 501),
        'settings.fiscal_year_start_month' => 13, 'settings.require_two_factor' => 'yes'];

    foreach ($refused as $field => $value) {
        $body = [];
        data_set($body, $field, $value);
        actingAs($owner, 'web')->putJson('/api/v1/settings', $body)
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors([$field]);
    }
    foreach (['settings.fiscal_year_start_month' => null, 'settings.require_two_factor' => null, 'settings' => 'x', 'company' => 'x'] as $field => $value) {
        $body = [];
        data_set($body, $field, $value);
        actingAs($owner, 'web')->putJson('/api/v1/settings', $body)->assertStatus(422)->assertJsonValidationErrors([$field]);
    }

    actingAs($owner, 'web')->putJson('/api/v1/settings', ['settings' => ['invoice_footer' => str_repeat('ا', 500), 'fiscal_year_start_month' => 12]])->assertOk();
});

it('one audit row per changed key', function () {
    $owner = withTwoFactor(nour());
    $before = lastLogId();

    actingAs($owner, 'web')->putJson('/api/v1/settings', [
        'company' => ['name' => 'شركة النور', 'tax_number' => '999888777', 'legal_name' => 'شركة النور للتجارة م.خ.م'],
        'settings' => ['company_address' => 'رام الله', 'require_two_factor' => true, 'fiscal_year_start_month' => 1, 'company_phone' => null],
    ])->assertOk();
    $address = (int) DB::table('tenant_settings')->where(['tenant_id' => $owner->tenant_id, 'key' => 'company_address'])->value('id');

    expect(logsAfter($before))->toBe([
        ['event' => 'updated', 'auditable_type' => 'tenants', 'old_values' => ['name' => 'شركة النور للتجارة', 'tax_number' => '562345678'],
            'new_values' => ['name' => 'شركة النور', 'tax_number' => '999888777']],
        ['event' => 'created', 'auditable_type' => 'tenant_settings', 'old_values' => null, 'new_values' => ['id' => $address, 'key' => 'company_address',
            'value' => 'رام الله', 'tenant_id' => $owner->tenant_id]],
        ['event' => 'updated', 'auditable_type' => 'tenant_settings', 'old_values' => ['value' => false], 'new_values' => ['value' => true]],
    ]);

    // The same values again write nothing.
    $before = lastLogId();
    actingAs($owner, 'web')->putJson('/api/v1/settings', ['company' => ['name' => 'شركة النور'],
        'settings' => ['company_address' => 'رام الله', 'require_two_factor' => true]])->assertOk();
    expect(lastLogId())->toBe($before);
});

it('a data-entry user reads the company header from /me and the logo', function () {
    $owner = nour();
    inCompanyOf($owner, function () {
        foreach (['company_address' => 'رام الله، شارع الإرسال', 'company_phone' => '022951234', 'company_email' => 'info@nour.test',
            'logo_path' => 'tenants/1/logo.png'] as $key => $value) {
            TenantSetting::create(['key' => $key, 'value' => $value]);
        }
    });
    $clerk = member($owner, 'data_entry');

    actingAs($clerk, 'web')->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.require_two_factor', false)
        ->assertJsonPath('data.company_header', ['name' => 'شركة النور للتجارة', 'legal_name' => 'شركة النور للتجارة م.خ.م',
            'tax_number' => '562345678', 'address' => 'رام الله، شارع الإرسال', 'phone' => '022951234', 'email' => 'info@nour.test',
            'has_logo' => true]);
    // The settings themselves are the owner's (decision 45).
    actingAs($clerk, 'web')->getJson('/api/v1/settings')->assertForbidden()->assertJsonPath('code', 'forbidden');
    actingAs($clerk, 'web')->putJson('/api/v1/settings', ['settings' => ['company_phone' => '1']])->assertForbidden();

    // GET /api/v1/settings answers the logo as the path of its own route, never the file's path.
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test
    actingAs($owner, 'web')->getJson('/api/v1/settings')->assertOk()->assertJsonPath('data.settings.logo_url', '/api/v1/settings/logo')
        ->assertJsonMissingPath('data.settings.logo_path');
});

it('Given the owner has no two-factor, when they turn require_two_factor on, then it is refused on that key and nothing is written; turning it off is never refused (decision 70)', function () {
    $owner = nour();
    $before = lastLogId();

    actingAs($owner, 'web')->putJson('/api/v1/settings', ['settings' => ['require_two_factor' => true, 'invoice_footer' => 'شكراً']])
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors', ['settings.require_two_factor' => ['فعّل التحقق الثنائي لحسابك أولاً']]);
    expect(lastLogId())->toBe($before)->and(stored($owner)['require_two_factor'])->toBeFalse();

    actingAs($owner, 'web')->putJson('/api/v1/settings', ['settings' => ['require_two_factor' => false]])->assertOk();
});

it('GET /api/v1/me answers require_two_factor from the settings', function () {
    $owner = withTwoFactor(nour());
    actingAs($owner, 'web')->putJson('/api/v1/settings', ['settings' => ['require_two_factor' => true]])->assertOk();

    actingAs($owner, 'web')->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.require_two_factor', true);
});

it('Given a data-entry user, when they call GET /api/v1/settings, then the answer is 403 forbidden; an accountant and a viewer too', function () {
    $owner = nour();

    foreach (['data_entry', 'accountant', 'viewer'] as $role) {
        actingAs(member($owner, $role), 'web')->getJson('/api/v1/settings')->assertForbidden()->assertJsonPath('code', 'forbidden');
    }
});

it('the default taxes take an active tax of the company or null', function () {
    $owner = nour();
    $vat16 = inCompanyOf($owner, fn () => Tax::query()->where('code', 'VAT16')->sole());
    [$vat0, $off] = inCompanyOf($owner, function () use ($vat16): array {
        $vat0 = Tax::create(['code' => 'VAT0', 'name' => 'معفاة', 'rate' => '0', 'sales_account_id' => $vat16->sales_account_id,
            'purchase_account_id' => $vat16->purchase_account_id]);
        $off = Tax::create(['code' => 'OLD', 'name' => 'قديمة', 'rate' => '15', 'sales_account_id' => $vat16->sales_account_id,
            'purchase_account_id' => $vat16->purchase_account_id]);
        $off->forceFill(['is_active' => false])->save();

        return [$vat0->id, $off->id];
    });

    // Another tax of the company, and null (no tax proposed), are saved and audited.
    $before = lastLogId();
    actingAs($owner, 'web')->putJson('/api/v1/settings', ['settings' => ['default_sales_tax_id' => $vat0, 'default_purchase_tax_id' => null]])
        ->assertOk()->assertJsonPath('data.settings.default_sales_tax_id', $vat0)->assertJsonPath('data.settings.default_purchase_tax_id', null);
    expect(array_intersect_key(stored($owner), array_flip(['default_purchase_tax_id', 'default_sales_tax_id'])))
        ->toBe(['default_purchase_tax_id' => null, 'default_sales_tax_id' => $vat0])
        ->and(array_column(logsAfter($before), 'new_values'))->toBe([['value' => $vat0], ['value' => null]]);

    // A switched-off tax, an id that is no tax, and a value that is no id are refused on their key, and nothing is saved.
    $settings = stored($owner);
    $before = lastLogId();
    foreach (['default_sales_tax_id', 'default_purchase_tax_id'] as $key) {
        foreach ([$off, 999999, 'VAT16', '1.5', true, false] as $value) {
            Auth::forgetGuards();
            actingAs($owner, 'web')->putJson('/api/v1/settings', ['settings' => [$key => $value]])
                ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(["settings.{$key}"]);
        }
    }
    expect(stored($owner))->toBe($settings)->and(lastLogId())->toBe($before);

    // An id sent as digits is stored as the number GET answers.
    actingAs($owner, 'web')->putJson('/api/v1/settings', ['settings' => ['default_purchase_tax_id' => (string) $vat16->id]])
        ->assertOk()->assertJsonPath('data.settings.default_purchase_tax_id', $vat16->id);
    expect(stored($owner)['default_purchase_tax_id'])->toBe($vat16->id);
});
