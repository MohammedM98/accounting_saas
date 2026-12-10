<?php

namespace Tests\Feature\Core\Me;

use App\Modules\Core\Abilities;
use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\CompanyRoles;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
| GET /api/v1/me (docs/packages/PK-01.md, PK-01-P3-04): the fields of S1-06 part 5 with the PK-01
| values of the contract, and the role and abilities of PK-02 (PK-02-P3-01). PK-03 fills
| require_two_factor and the settings part of company_header, PK-10 subscription and read_only
| (PK-10-P3-02; tests/Feature/Platform/SubscriptionTest.php has their cases).
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** A company with its four roles, as registration seeds them. */
function alamal(): Tenant
{
    $tenant = Tenant::factory()->create(['name' => 'شركة الأمل للتجارة', 'legal_name' => 'شركة الأمل للتجارة م.خ.م',
        'tax_number' => '562345678', 'base_currency_code' => 'USD']);
    app(CompanyRoles::class)->seed($tenant);

    return $tenant;
}

/** @param  array<string, mixed>  $attributes */
function userOfCompany(Tenant $tenant, array $attributes = []): User
{
    return app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create($attributes));
}

/** @return array<string, mixed> */
function headerOf(Tenant $tenant): array
{
    return ['name' => $tenant->name, 'legal_name' => $tenant->legal_name, 'tax_number' => $tenant->tax_number,
        'address' => null, 'phone' => null, 'email' => null, 'has_logo' => false];
}

it('answers the signed-in user and company', function () {
    Carbon::setTestNow('2026-12-03 10:00:00');
    $tenant = alamal();
    [$branch, $sami] = app(TenantContext::class)->run($tenant->id, function () {
        $branch = Branch::query()->create(['code' => 'MAIN', 'name' => 'الفرع الرئيسي', 'is_default' => true]);
        $sami = User::factory()->create(['name' => 'سامي الخطيب', 'email' => 'Sami@AlAmal.ps', 'phone' => '0599000000', 'branch_id' => $branch->id]);
        $sami->forceFill(['is_owner' => true, 'email_verified_at' => now(), 'two_factor_confirmed_at' => now()])->save();

        return [$branch, $sami];
    });

    actingAs($sami, 'web')->getJson('/api/v1/me')->assertOk()->assertExactJson(['data' => [
        'user' => ['id' => $sami->id, 'name' => 'سامي الخطيب', 'email' => 'sami@alamal.ps', 'phone' => '0599000000',
            'branch_id' => $branch->id, 'branch' => ['id' => $branch->id, 'name' => 'الفرع الرئيسي'], 'is_owner' => true, 'is_platform_owner' => false,
            'email_verified_at' => '2026-12-03T10:00:00Z', 'two_factor_enabled' => true, 'two_factor_enabled_at' => '2026-12-03T10:00:00Z',
            'role' => ['key' => 'viewer', 'name_ar' => 'مشاهد']],
        'abilities' => Abilities::forRole('viewer'),
        'company' => ['id' => $tenant->id, 'name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'USD',
            'timezone' => 'Asia/Hebron', 'status' => 'active'],
        // The factory's trial (decision 96): 14 days from 03/12 12:00 in Hebron (UTC+2), last covered day 17/12.
        'subscription' => ['status' => 'trial', 'trial_ends_at' => '2026-12-17T22:00:00Z', 'current_period_ends_at' => null,
            'ends_on' => '2026-12-17', 'suspended_on' => null, 'trial_days_left' => 14],
        'read_only' => false,
        'require_two_factor' => false,
        'company_header' => headerOf($tenant),
    ]]);
});

it('Given a new company, when it registers, then the owner\'s abilities are the 32 of the owner column of C5', function () {
    Notification::fake();
    $origin = ['Origin' => config('cors.allowed_origins')[0]];
    postJson('/api/v1/register', ['company' => ['name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'ILS'],
        'user' => ['name' => 'سامي', 'email' => 'owner@alamal.ps', 'password' => 'amal2026pass', 'password_confirmation' => 'amal2026pass']], $origin)->assertCreated();
    Auth::forgetGuards();

    getJson('/api/v1/me', $origin)->assertOk()
        ->assertJsonPath('data.user.role', ['key' => 'owner', 'name_ar' => 'مالك'])
        ->assertJsonPath('data.abilities', Abilities::forRole('owner'))
        ->assertJsonCount(32, 'data.abilities');
});

it('reads the company row once per call', function () {
    $tenant = alamal();
    $user = userOfCompany($tenant);

    DB::enableQueryLog();
    actingAs($user, 'web')->getJson('/api/v1/me')->assertOk();
    $reads = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'from `tenants`'));
    expect($reads)->toHaveCount(1);
});

it('answers the company header to every signed-in user', function () {
    $tenant = alamal();
    $clerk = userOfCompany($tenant);

    actingAs($clerk, 'web')->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.user.is_owner', false)
        ->assertJsonPath('data.user.email_verified_at', null)
        ->assertJsonPath('data.user.two_factor_enabled', false)
        ->assertJsonPath('data.user.two_factor_enabled_at', null)
        ->assertJsonPath('data.company_header', headerOf($tenant));
});

it('answers only the signed-in user and their own company', function () {
    $other = Tenant::factory()->create(['name' => 'شركة النور']);
    userOfCompany($other);
    $lina = userOfCompany(alamal());

    actingAs($lina, 'web')->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.user.id', $lina->id)
        ->assertJsonPath('data.company.id', $lina->tenant_id)
        ->assertJsonPath('data.company_header.name', 'شركة الأمل للتجارة');
});

it('answers null company for the platform owner', function () {
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => bcrypt('password')]);

    actingAs(User::forSignIn()->findOrFail($id), 'web')->getJson('/api/v1/me')->assertOk()->assertExactJson(['data' => [
        'user' => ['id' => $id, 'name' => 'Owner', 'email' => 'owner@platform.test', 'phone' => null, 'branch_id' => null,
            'branch' => null, 'is_owner' => false, 'is_platform_owner' => true, 'email_verified_at' => null, 'two_factor_enabled' => false,
            'two_factor_enabled_at' => null, 'role' => null],
        'abilities' => [],
        'company' => null,
        'subscription' => null,
        'read_only' => false,
        'require_two_factor' => false,
        'company_header' => null,
    ]]);
});

it('never carries a secret field', function () {
    $sami = userOfCompany(alamal());

    $body = (string) actingAs($sami, 'web')->getJson('/api/v1/me')->assertOk()->getContent();

    foreach (['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'failed_login_count', 'locked_until'] as $field) {
        expect($body)->not->toContain("\"{$field}\"");
    }
});

it('answers company_blocked to a user of a suspended company', function () {
    $tenant = alamal();
    $sami = userOfCompany($tenant);
    $tenant->forceFill(['status' => TenantStatus::Suspended])->save();

    actingAs($sami, 'web')->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('code', 'company_blocked');
});

it('401 without a session', function () {
    Auth::forgetGuards();

    getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
});

it('answers the default branch by name, also when it is switched off (decision 57)', function () {
    $tenant = alamal();
    [$branch, $huda] = app(TenantContext::class)->run($tenant->id, function () {
        $branch = Branch::query()->create(['code' => 'NAB', 'name' => 'فرع نابلس', 'is_default' => false, 'is_active' => false]);

        return [$branch, User::factory()->create(['branch_id' => $branch->id])];
    });

    actingAs($huda, 'web')->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.user.branch', ['id' => $branch->id, 'name' => 'فرع نابلس']);
});

it('answers a null branch for a company user without one (decision 57)', function () {
    $user = app(TenantContext::class)->run(alamal()->id, fn () => User::factory()->create(['branch_id' => null]));

    actingAs($user, 'web')->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.user.branch', null);
});
