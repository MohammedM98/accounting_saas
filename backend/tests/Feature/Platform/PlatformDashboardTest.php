<?php

namespace Tests\Feature\Platform\PlatformDashboard;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Models\Plan;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\PendingCommand;
use LogicException;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\getJson;

/*
| The platform base (docs/packages/PK-10.md PK-10-P3-05): /api/v1/platform answers the platform owner
| only (EnsurePlatformOwner, SB-01), the company routes refuse them (no ability), platform:owner
| creates the one platform owner with a password typed at the prompt, and GET /api/v1/platform/dashboard
| answers S5-04's figures, mrr per currency (yearly prices summed, then divided by 12 once with Money),
| new companies by month, the counts by state (V-33's rule) and the two due lists. Today is
| 15/06/2026 10:00 UTC.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-06-15 10:00:00'));

afterEach(function () {
    app(TenantContext::class)->clear();
    Carbon::setTestNow();
});

function owner(): User
{
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => bcrypt('password'), 'created_at' => now(), 'updated_at' => now()]);

    return User::forSignIn()->findOrFail($id);
}

/**
 * A company with one current row: $status on $plan, its end $end (a trial's or a period's), made at $createdAt.
 */
function company(string $name, Plan $plan, string $status, ?string $cycle = null, ?string $end = null, string $createdAt = '2026-06-01 09:00:00'): Tenant
{
    $tenant = Tenant::factory()->withoutSubscription()->create(['name' => $name]);
    DB::table('tenants')->where('id', $tenant->id)->update(['created_at' => $createdAt]);
    DB::table('subscriptions')->insert(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'status' => $status,
        'billing_cycle' => $cycle, 'starts_at' => '2026-05-01 00:00:00',
        'trial_ends_at' => $status === 'trial' ? $end : null,
        'current_period_ends_at' => $status === 'trial' ? null : $end,
        'suspended_at' => $status === 'suspended' ? '2026-06-10 00:00:00' : null,
        'is_current' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $tenant;
}

/** @param  array<string, mixed>  $arguments */
function ownerCommand(array $arguments): PendingCommand
{
    $pending = artisan('platform:owner', $arguments);

    return $pending instanceof PendingCommand ? $pending : throw new LogicException('The console output is not mocked.');
}

/** The plan, by code: basic and pro of section 2, starter from its migration. */
function plan(string $code): Plan
{
    return Plan::query()->where('code', $code)->first()
        ?? ($code === 'basic' ? Plan::factory()->basic()->create() : Plan::factory()->pro()->create());
}

it('the platform owner reads the figures and mrr', function () {
    $starter = plan('starter');
    $basic = plan('basic');
    $pro = plan('pro');
    $a = company('شركة الأمل', $starter, 'trial', end: '2026-06-19 21:00:00', createdAt: '2026-04-10 08:00:00');
    company('شركة البناء', $starter, 'trial', end: '2026-07-20 21:00:00');
    company('شركة الجبل', $starter, 'trial', end: '2026-06-14 21:00:00'); // past its end: expired before the job runs
    $d = company('شركة الدار', $basic, 'active', 'monthly', '2026-07-01 21:00:00', '2026-05-03 08:00:00');
    $e = company('شركة الهدى', $pro, 'active', 'monthly', '2026-06-30 21:00:00');
    company('شركة الوادي', $pro, 'active', 'yearly', '2027-05-01 21:00:00');
    company('شركة الزيتون', $pro, 'expired', 'monthly', '2026-06-01 21:00:00', '2025-12-20 08:00:00');
    company('شركة الحرية', $pro, 'suspended', 'monthly', '2026-06-25 21:00:00'); // suspended: no mrr
    company('شركة النخيل', $pro, 'active', 'monthly', '2026-06-14 21:00:00'); // past its end: no mrr, expired
    DB::table('tenants')->where('id', $e->id)->update(['status' => 'suspended']); // blocked, still counted by its subscription

    $response = actingAs(owner())->getJson('/api/v1/platform/dashboard')->assertOk();

    expect($response->json('data.figures'))->toBe([
        'companies_total' => ['value' => 9, 'previous' => 3, 'change' => '200.00'],
        'trial_count' => 2,
        'active_count' => 3,
        'inactive_count' => 4,
        'blocked_count' => 1,
    ])
        ->and($response->json('data.mrr'))->toBe([['currency_code' => 'USD', 'amount' => '111.6667']])
        ->and($response->json('data.by_status'))->toBe([
            ['status' => 'trial', 'count' => 2], ['status' => 'active', 'count' => 3],
            ['status' => 'expired', 'count' => 3], ['status' => 'suspended', 'count' => 1],
        ])
        ->and($response->json('data.new_by_month'))->toHaveCount(12)
        ->and($response->json('data.new_by_month.0'))->toBe(['month' => '2025-07', 'count' => 0])
        ->and(array_slice((array) $response->json('data.new_by_month'), 5))->toBe([
            ['month' => '2025-12', 'count' => 1], ['month' => '2026-01', 'count' => 0], ['month' => '2026-02', 'count' => 0],
            ['month' => '2026-03', 'count' => 0], ['month' => '2026-04', 'count' => 1], ['month' => '2026-05', 'count' => 1],
            ['month' => '2026-06', 'count' => 6],
        ])
        ->and($response->json('data.trials_ending'))->toBe([[
            'tenant' => ['id' => $a->id, 'name' => 'شركة الأمل'], 'plan' => ['id' => $starter->id, 'name_ar' => 'باقة البداية'],
            'trial_ends_at' => '2026-06-19T21:00:00Z', 'current_period_ends_at' => null,
        ]])
        ->and(array_column((array) $response->json('data.renewals_due'), 'tenant'))->toBe([
            ['id' => $e->id, 'name' => 'شركة الهدى'], ['id' => $d->id, 'name' => 'شركة الدار'],
        ]);
});

it('mrr divides a yearly price by 12 with Money', function () {
    $yearly = Plan::factory()->create(['code' => 'y100', 'price_monthly' => '10.0000', 'price_yearly' => '100.0000']);
    $ils = Plan::factory()->create(['code' => 'ils', 'currency_code' => 'ILS', 'price_monthly' => '30.5000', 'price_yearly' => '300.0000']);
    company('شركة أ', $yearly, 'active', 'yearly', '2027-01-01 21:00:00');
    company('شركة ب', $yearly, 'active', 'yearly', '2027-01-01 21:00:00');
    company('شركة ج', $ils, 'active', 'monthly', '2026-07-01 21:00:00');

    // 100 + 100 = 200, ÷ 12 once = 16.6667; two thirds rounded apart would give 8.3333 × 2 = 16.6666.
    expect(actingAs(owner())->getJson('/api/v1/platform/dashboard')->assertOk()->json('data.mrr'))->toBe([
        ['currency_code' => 'ILS', 'amount' => '30.5000'],
        ['currency_code' => 'USD', 'amount' => '16.6667'],
    ]);
});

it('a company owner gets 403', function () {
    $tenant = Tenant::factory()->create();
    $user = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create());

    actingAs($user)->getJson('/api/v1/platform/dashboard')->assertStatus(403)->assertJsonPath('code', 'forbidden');

    // EnsurePlatformOwner answers before the company's checks (here two-factor required; P3-07 adds the platform writes).
    app(TenantContext::class)->run($tenant->id, fn () => TenantSetting::query()->create(['key' => 'require_two_factor', 'value' => true]));
    DB::table('subscriptions')->where('tenant_id', $tenant->id)->update(['status' => 'expired']);
    getJson('/api/v1/platform/dashboard')->assertStatus(403)->assertJsonPath('code', 'forbidden');
    getJson('/api/v1/users')->assertStatus(403)->assertJsonPath('code', 'two_factor_required'); // the company check still runs on its routes
});

it('the platform owner gets 403 on a company route', function () {
    actingAs(owner());

    getJson('/api/v1/users')->assertStatus(403)->assertJsonPath('code', 'forbidden');
    getJson('/api/v1/subscription')->assertStatus(403)->assertJsonPath('code', 'forbidden');
});

it('platform:owner never takes the password on the command line', function () {
    // Its own definition: only the email and --replace; the application's options (--help, --env, ...) are added apart.
    $definition = Artisan::all()['platform:owner']->getNativeDefinition();
    expect(array_keys($definition->getArguments()))->toBe(['email'])
        ->and(array_keys($definition->getOptions()))->toBe(['replace']);

    ownerCommand(['email' => 'Admin@Platform.test'])
        ->expectsQuestion('Password', 'Platform-Owner-2026!')
        ->expectsQuestion('Password again', 'Platform-Owner-2026!')
        ->assertSuccessful();

    $owner = User::forSignIn()->where('is_platform_owner', true)->sole();
    expect($owner->email)->toBe('admin@platform.test')
        ->and($owner->tenant_id)->toBeNull()
        ->and(Hash::check('Platform-Owner-2026!', $owner->password))->toBeTrue();
    $row = DB::table('audit_logs')->whereNull('tenant_id')->where('auditable_type', 'users')->sole();
    expect($row->event)->toBe('created')->and((string) $row->new_values)->not->toContain('Platform-Owner-2026!');

    // A short password, or two that differ, is refused and nothing changes.
    ownerCommand(['email' => 'admin@platform.test'])
        ->expectsQuestion('Password', 'short')->expectsQuestion('Password again', 'short')->assertFailed();
    ownerCommand(['email' => 'admin@platform.test'])
        ->expectsQuestion('Password', 'Platform-Owner-2027!')->expectsQuestion('Password again', 'Platform-Owner-2028!')->assertFailed();
    expect(Hash::check('Platform-Owner-2026!', User::forSignIn()->whereKey($owner->id)->value('password')))->toBeTrue();

    // The same email resets the password and ends the platform owner's sessions.
    DB::table('sessions')->insert(['id' => 'platform-session', 'user_id' => $owner->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);
    ownerCommand(['email' => 'admin@platform.test'])
        ->expectsQuestion('Password', 'Platform-Owner-2027!')->expectsQuestion('Password again', 'Platform-Owner-2027!')->assertSuccessful();
    expect(Hash::check('Platform-Owner-2027!', User::forSignIn()->whereKey($owner->id)->value('password')))->toBeTrue()
        ->and(DB::table('sessions')->where('user_id', $owner->id)->exists())->toBeFalse()
        ->and(DB::table('audit_logs')->whereNull('tenant_id')->where('auditable_type', 'users')->pluck('event')->all())->toBe(['created', 'updated']);
});

it('platform:owner refuses a second email without --replace', function () {
    $owner = owner();

    ownerCommand(['email' => 'other@platform.test'])->assertFailed();
    expect(User::forSignIn()->where('is_platform_owner', true)->pluck('email')->all())->toBe(['owner@platform.test']);

    // An email a company user holds is refused too.
    $tenant = Tenant::factory()->create();
    $user = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create(['email' => 'taken@nour.test']));
    app(TenantContext::class)->clear();
    ownerCommand(['email' => 'taken@nour.test', '--replace' => true])->assertFailed();
    expect(User::forSignIn()->where('is_platform_owner', true)->pluck('email')->all())->toBe(['owner@platform.test']);

    DB::table('users')->where('id', $owner->id)->update(['two_factor_secret' => 'old-secret', 'two_factor_confirmed_at' => now()]);
    ownerCommand(['email' => 'other@platform.test', '--replace' => true])
        ->expectsQuestion('Password', 'Platform-Owner-2026!')->expectsQuestion('Password again', 'Platform-Owner-2026!')->assertSuccessful();
    $moved = User::forSignIn()->where('is_platform_owner', true)->sole();
    expect($moved->id)->toBe($owner->id)
        ->and($moved->email)->toBe('other@platform.test')
        ->and(Hash::check('Platform-Owner-2026!', $moved->password))->toBeTrue()
        ->and($moved->two_factor_secret)->toBeNull()
        ->and($moved->two_factor_confirmed_at)->toBeNull()
        ->and(User::forSignIn()->whereKey($user->id)->value('email'))->toBe('taken@nour.test');
});
