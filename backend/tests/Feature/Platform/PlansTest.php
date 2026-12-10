<?php

namespace Tests\Feature\Platform\Plans;

use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Services\PlanService;
use App\Modules\Platform\Services\SubscriptionService;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\actingAs;

/*
| The platform owner's plans (docs/packages/PK-10.md PK-10-P3-08; screen S5-07 parts 2, 3 and 5):
| GET, POST and PUT /api/v1/platform/plans, /deactivate, /activate and DELETE through PlanService.
| Prices are decimal strings (R-09); the code and the currency are fixed once a subscription uses
| the plan; the currency is one of config/platform.php's billing_currencies; the registration plan
| (starter, from its migration, decision 96) is never switched off or deleted and keeps a trial
| day; a used plan is never deleted (R-12, has_history). Each change writes one platform audit row
| (tenant_id NULL). Today is 15/06/2026 10:00 UTC.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Carbon::setTestNow('2026-06-15 10:00:00');
});

afterEach(function () {
    app(TenantContext::class)->clear();
    Carbon::setTestNow();
});

function platformOwner(): User
{
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => bcrypt('password'), 'created_at' => now(), 'updated_at' => now()]);

    return User::forSignIn()->findOrFail($id);
}

/** A company registered as S1-02 does it (a trial on starter), with $users active users in all; its owner. */
function company(string $email, int $users = 1): User
{
    $owner = app(RegistrationService::class)->register(['name' => "شركة {$email}", 'legal_name' => null,
        'tax_number' => null, 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => $email, 'phone' => '0599123456', 'password' => 'Nour-Trade-2026!']);
    Auth::forgetGuards(); // registration signs its owner in
    for ($n = 2; $n <= $users; $n++) {
        DB::table('users')->insert(['tenant_id' => $owner->tenant_id, 'name' => "مستخدم {$n}", 'email' => "u{$n}.{$email}",
            'password' => bcrypt('password'), 'role_id' => $owner->role_id, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    return $owner;
}

/** $owner's company moves to a paid period on $plan, ending on $end. */
function onPlan(User $owner, Plan $plan, string $end = '2026-07-15'): void
{
    app(SubscriptionService::class)->recordPaidPeriod(Tenant::query()->findOrFail($owner->tenant_id),
        ['plan_id' => $plan->id, 'billing_cycle' => 'monthly', 'current_period_ends_at' => $end]);
    app(TenantContext::class)->clear();
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function send(User $user, string $method, string $uri, array $body = []): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs(User::forSignIn()->findOrFail($user->id), 'web')->json($method, $uri, $body);
}

/**
 * @param  array<string, mixed>  $over
 * @return array<string, mixed> a valid plan body
 */
function body(array $over = []): array
{
    return [...['code' => 'basic', 'name_ar' => 'أساسية', 'price_monthly' => '20.0000', 'price_yearly' => '200.0000',
        'currency_code' => 'USD', 'max_users' => 3, 'max_branches' => 1, 'trial_days' => 14], ...$over];
}

/** @return list<array{event: string, id: int|null, tenant_id: int|null}> the audit rows on plans, oldest first */
function planEvents(): array
{
    return array_values(AuditLog::withoutGlobalScope('tenant')->where('auditable_type', 'plans')->orderBy('id')->get()
        ->map(fn (AuditLog $a) => ['event' => $a->event, 'id' => $a->auditable_id, 'tenant_id' => $a->tenant_id])->all());
}

function starter(): Plan
{
    return Plan::query()->where('code', 'starter')->firstOrFail();
}

it('creates a plan with decimal prices', function () {
    $platform = platformOwner();

    $id = send($platform, 'POST', '/api/v1/platform/plans', body(['price_monthly' => '20.5', 'price_yearly' => '200.1234', 'max_users' => null]))
        ->assertCreated()
        ->assertJsonPath('data.code', 'basic')
        ->assertJsonPath('data.name_ar', 'أساسية')
        ->assertJsonPath('data.price_monthly', '20.5000')
        ->assertJsonPath('data.price_yearly', '200.1234')
        ->assertJsonPath('data.currency_code', 'USD')
        ->assertJsonPath('data.max_users', null)
        ->assertJsonPath('data.max_branches', 1)
        ->assertJsonPath('data.trial_days', 14)
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.is_default', false)
        ->assertJsonPath('data.subscriptions_count', 0)
        ->json('data.id');
    expect(DB::table('plans')->where('id', $id)->value('price_yearly'))->toBe('200.1234')
        ->and(planEvents())->toBe([['event' => 'created', 'id' => $id, 'tenant_id' => null]]);

    // A float, five decimals or a negative price is refused; a taken code too.
    send($platform, 'POST', '/api/v1/platform/plans', body(['code' => 'x1', 'price_monthly' => 20.5]))
        ->assertStatus(422)->assertJsonPath('code', 'invalid_amount');
    send($platform, 'POST', '/api/v1/platform/plans', body(['code' => 'x1', 'price_yearly' => '1.23456']))
        ->assertStatus(422)->assertJsonPath('code', 'invalid_amount');
    send($platform, 'POST', '/api/v1/platform/plans', body(['code' => 'x1', 'price_monthly' => '-1.0000']))
        ->assertStatus(422)->assertJsonValidationErrors('price_monthly');
    send($platform, 'POST', '/api/v1/platform/plans', body())
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('code');
    send($platform, 'POST', '/api/v1/platform/plans', body(['code' => 'x1', 'trial_days' => 91, 'max_users' => 0]))
        ->assertStatus(422)->assertJsonValidationErrors(['trial_days', 'max_users']);
    expect(Plan::query()->count())->toBe(2);
    // Two saves of one code at once: the second meets the unique key, answered as the form would (422, not a 500).
    try {
        app(PlanService::class)->create(['code' => 'basic', 'name_ar' => 'ب', 'price_monthly' => '1', 'price_yearly' => '1',
            'currency_code' => 'USD', 'max_users' => null, 'max_branches' => null, 'trial_days' => 0]);
        $refused = null;
    } catch (ApiException $e) {
        $refused = [$e->status, $e->getMessage(), array_keys($e->errors)];
    }
    expect($refused)->toBe([422, 'validation_failed', ['code']]);

    // The list by monthly price: starter, the registration plan with its one company, then basic.
    company('a@nour.test');
    send($platform, 'GET', '/api/v1/platform/plans')->assertOk()
        ->assertJsonPath('meta', ['page' => 1, 'per_page' => 25, 'total' => 2])
        ->assertJsonPath('data.0.code', 'starter')
        ->assertJsonPath('data.0.is_default', true)
        ->assertJsonPath('data.0.subscriptions_count', 1)
        ->assertJsonPath('data.1.code', 'basic')
        ->assertJsonPath('data.1.price_monthly', '20.5000');
    send($platform, 'GET', '/api/v1/platform/plans?sort=-price_monthly')->assertOk()->assertJsonPath('data.0.code', 'basic');
    send($platform, 'POST', "/api/v1/platform/plans/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    send($platform, 'GET', '/api/v1/platform/plans?filter[is_active]=0')->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.code', 'basic');
    send($platform, 'POST', "/api/v1/platform/plans/{$id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
    expect(array_column(planEvents(), 'event'))->toBe(['created', 'updated', 'updated']);
});

it('the code is fixed once used', function () {
    $platform = platformOwner();
    $plan = Plan::factory()->pro()->create();

    send($platform, 'PUT', "/api/v1/platform/plans/{$plan->id}", body(['code' => 'pro2', 'max_users' => 10, 'max_branches' => 5]))
        ->assertOk()->assertJsonPath('data.code', 'pro2');

    onPlan(company('a@nour.test'), $plan);
    send($platform, 'PUT', "/api/v1/platform/plans/{$plan->id}", body(['code' => 'pro3', 'max_users' => 10, 'max_branches' => 5]))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('code');
    // The same code with a new name and price is a change.
    send($platform, 'PUT', "/api/v1/platform/plans/{$plan->id}", body(['code' => 'pro2', 'name_ar' => 'المحترفة', 'price_monthly' => '55.0000',
        'max_users' => 10, 'max_branches' => 5]))
        ->assertOk()->assertJsonPath('data.name_ar', 'المحترفة')->assertJsonPath('data.price_monthly', '55.0000')
        ->assertJsonPath('data.subscriptions_count', 1);
    expect($plan->fresh()?->code)->toBe('pro2');
    send($platform, 'PUT', '/api/v1/platform/plans/999999', body())->assertNotFound();
});

it('over_limit_count counts the companies above a lowered limit', function () {
    $platform = platformOwner();
    $plan = Plan::factory()->create(['max_users' => 5, 'max_branches' => 3]);
    onPlan(company('a@nour.test', 4), $plan);
    onPlan(company('b@nour.test', 2), $plan);
    company('c@nour.test', 4); // on starter: not counted

    send($platform, 'PUT', "/api/v1/platform/plans/{$plan->id}", body(['code' => $plan->code, 'max_users' => 3, 'max_branches' => 3]))
        ->assertOk()->assertJsonPath('data.max_users', 3)->assertJsonPath('data.over_limit_count', 1);
    // A lower limit removes no one: the four users stay active.
    expect(DB::table('users')->where('is_active', true)->whereNotNull('tenant_id')->count())->toBe(10);
    send($platform, 'PUT', "/api/v1/platform/plans/{$plan->id}", body(['code' => $plan->code, 'max_users' => 1, 'max_branches' => 3]))
        ->assertOk()->assertJsonPath('data.over_limit_count', 2);
    // The branch limit counts too: b's second active branch is over a limit of 1.
    $b = User::forSignIn()->where('email', 'b@nour.test')->firstOrFail();
    DB::table('branches')->insert(['tenant_id' => $b->tenant_id, 'code' => 'RAM', 'name' => 'فرع رام الله', 'is_active' => true,
        'created_at' => now(), 'updated_at' => now()]);
    send($platform, 'PUT', "/api/v1/platform/plans/{$plan->id}", body(['code' => $plan->code, 'max_users' => null, 'max_branches' => 1]))
        ->assertOk()->assertJsonPath('data.over_limit_count', 1);
    send($platform, 'PUT', "/api/v1/platform/plans/{$plan->id}", body(['code' => $plan->code, 'max_users' => null, 'max_branches' => null]))
        ->assertOk()->assertJsonPath('data.over_limit_count', 0);
    // The list and the other answers carry no over_limit_count.
    send($platform, 'GET', '/api/v1/platform/plans')->assertOk()->assertJsonMissingPath('data.0.over_limit_count');
});

it('the registration plan cannot be switched off, deleted or given 0 trial days', function () {
    $platform = platformOwner();
    $starter = starter();
    $same = fn (array $over) => body(['code' => 'starter', 'max_users' => 5, 'max_branches' => 3, ...$over]);

    send($platform, 'POST', "/api/v1/platform/plans/{$starter->id}/deactivate")
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('plan');
    send($platform, 'DELETE', "/api/v1/platform/plans/{$starter->id}")
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('plan');
    send($platform, 'PUT', "/api/v1/platform/plans/{$starter->id}", $same(['trial_days' => 0]))
        ->assertStatus(422)->assertJsonValidationErrors('trial_days');
    // Its code is the configuration's: never changed, even unused.
    send($platform, 'PUT', "/api/v1/platform/plans/{$starter->id}", $same(['code' => 'start']))
        ->assertStatus(422)->assertJsonValidationErrors('code');
    // Both refusals at once, the code's as the registration plan's (it is used by no company here).
    send($platform, 'PUT', "/api/v1/platform/plans/{$starter->id}", $same(['code' => 'start', 'trial_days' => 0]))
        ->assertStatus(422)->assertJsonValidationErrors(['code' => 'باقة التسجيل', 'trial_days' => 'باقة التسجيل']);
    expect(starter()->only(['is_active', 'trial_days', 'code']))->toBe(['is_active' => true, 'trial_days' => 14, 'code' => 'starter'])
        ->and(planEvents())->toBe([]);

    send($platform, 'PUT', "/api/v1/platform/plans/{$starter->id}", $same(['trial_days' => 1]))
        ->assertOk()->assertJsonPath('data.trial_days', 1)->assertJsonPath('data.is_default', true);
    // Another plan may have no trial.
    send($platform, 'POST', '/api/v1/platform/plans', body(['trial_days' => 0]))->assertCreated()->assertJsonPath('data.trial_days', 0);
});

it('the currency is one of the billing currencies and fixed once used', function () {
    $platform = platformOwner();
    send($platform, 'POST', '/api/v1/platform/plans', body(['currency_code' => 'EUR']))
        ->assertStatus(422)->assertJsonValidationErrors('currency_code');

    config(['platform.billing_currencies' => ['USD', 'EUR']]);
    $plan = Plan::factory()->pro()->create();
    $pro = fn (string $currency) => body(['code' => 'pro', 'currency_code' => $currency, 'max_users' => 10, 'max_branches' => 5]);
    send($platform, 'PUT', "/api/v1/platform/plans/{$plan->id}", $pro('EUR'))->assertOk()->assertJsonPath('data.currency_code', 'EUR');

    onPlan(company('a@nour.test'), $plan);
    send($platform, 'PUT', "/api/v1/platform/plans/{$plan->id}", $pro('USD'))
        ->assertStatus(422)->assertJsonValidationErrors('currency_code');
    expect($plan->fresh()?->currency_code)->toBe('EUR');
    // EUR leaves the billing currencies: the used plan keeps it and can still be renamed.
    config(['platform.billing_currencies' => ['USD']]);
    send($platform, 'PUT', "/api/v1/platform/plans/{$plan->id}", [...$pro('EUR'), 'name_ar' => 'المحترفة'])
        ->assertOk()->assertJsonPath('data.name_ar', 'المحترفة')->assertJsonPath('data.currency_code', 'EUR');
    send($platform, 'POST', '/api/v1/platform/plans', body(['code' => 'euro', 'currency_code' => 'EUR']))
        ->assertStatus(422)->assertJsonValidationErrors('currency_code');
});

it('a used plan cannot be deleted (has_history)', function () {
    $platform = platformOwner();
    $plan = Plan::factory()->pro()->create();
    $other = Plan::factory()->create(['max_users' => 10, 'max_branches' => 5]);
    $owner = company('a@nour.test');
    onPlan($owner, $plan);
    onPlan($owner, $other, '2026-08-15'); // the plan is history now, no longer current

    send($platform, 'DELETE', "/api/v1/platform/plans/{$plan->id}")->assertStatus(409)->assertJsonPath('code', 'has_history');
    // The two factories' created rows only.
    expect(Plan::query()->whereKey($plan->id)->exists())->toBeTrue()
        ->and(array_slice(planEvents(), 2))->toBe([]);
    send($platform, 'POST', "/api/v1/platform/plans/{$plan->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
});

it('an unused plan is deleted', function () {
    $platform = platformOwner();
    $plan = Plan::factory()->create();

    send($platform, 'DELETE', "/api/v1/platform/plans/{$plan->id}")->assertOk()->assertJsonPath('data.deleted', true);
    expect(Plan::query()->whereKey($plan->id)->exists())->toBeFalse()
        ->and(planEvents())->toBe([['event' => 'created', 'id' => $plan->id, 'tenant_id' => null],
            ['event' => 'deleted', 'id' => $plan->id, 'tenant_id' => null]]);
    send($platform, 'DELETE', "/api/v1/platform/plans/{$plan->id}")->assertNotFound();
});

it('a company user gets 403', function () {
    $owner = company('a@nour.test');
    $plan = Plan::factory()->create();

    foreach ([['GET', '/api/v1/platform/plans'], ['POST', '/api/v1/platform/plans'], ['PUT', "/api/v1/platform/plans/{$plan->id}"],
        ['PUT', '/api/v1/platform/plans/999999'], ['POST', "/api/v1/platform/plans/{$plan->id}/deactivate"],
        ['POST', "/api/v1/platform/plans/{$plan->id}/activate"], ['DELETE', "/api/v1/platform/plans/{$plan->id}"]] as [$method, $uri]) {
        send($owner, $method, $uri, body(['code' => 'mine']))->assertStatus(403)->assertJsonPath('code', 'forbidden');
    }
    expect(Plan::query()->whereKey($plan->id)->exists())->toBeTrue()
        ->and(Plan::query()->where('code', 'mine')->exists())->toBeFalse()
        ->and(planEvents())->toBe([['event' => 'created', 'id' => $plan->id, 'tenant_id' => null]]); // the factory's only
});
