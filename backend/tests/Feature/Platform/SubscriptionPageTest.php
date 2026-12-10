<?php

namespace Tests\Feature\Platform\SubscriptionPage;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Platform\Mail\RenewalRequested;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Services\SubscriptionService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Subscriptions;

use function Pest\Laravel\actingAs;

/*
| S5-01's API (docs/packages/PK-10.md PK-10-P3-04): GET /api/v1/subscription answers the current row,
| the usage against the plan's limits, the active plans, the earlier rows and the platform's contact;
| POST /api/v1/subscription/renewal-request queues one email to the platform owner and writes no row,
| 3 a day per company (the renewal limiter), also while the company is read-only (V-33). Both on
| subscription.manage. A company registered on 15/06/2026 at 13:00 in Asia/Hebron (UTC+3) has a
| 14-day trial on starter whose last covered day is 29/06 (it ends 29/06 21:00 UTC).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Mail::fake();
    Carbon::setTestNow('2026-06-15 10:00:00');
    config(['platform.contact.email' => 'sales@platform.test', 'platform.contact.phone' => '0599000000',
        'platform.payment_instructions' => 'حوالة إلى حساب المنصة']);
});

afterEach(function () {
    app(TenantContext::class)->clear();
    Carbon::setTestNow();
});

function company(string $email = 'owner@nour.test', string $name = 'شركة النور للتجارة'): User
{
    $owner = app(RegistrationService::class)->register(['name' => $name, 'legal_name' => null,
        'tax_number' => '562345678', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => $email, 'phone' => '0599123456', 'password' => 'Nour-Trade-2026!']);
    Auth::forgetGuards(); // registration signs its owner in

    return $owner;
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function call(User $user, string $method, string $uri, array $body = []): TestResponse
{
    Auth::forgetGuards();

    return actingAs(User::forSignIn()->findOrFail($user->id), 'web')->json($method, $uri, $body);
}

/** @return array<string, mixed> */
function request(Plan $plan): array
{
    return ['plan_id' => $plan->id, 'billing_cycle' => 'monthly', 'message' => 'نريد الباقة الاحترافية <b>شهريًا</b>'];
}

it('the owner reads the current row, usage, plans and history', function () {
    $owner = company();
    $starter = Plan::query()->where('code', 'starter')->firstOrFail();
    $trialId = (int) DB::table('subscriptions')->where('tenant_id', $owner->tenant_id)->value('id');
    $pro = Plan::factory()->pro()->create();
    Plan::factory()->create(['code' => 'old', 'is_active' => false]);
    app(TenantContext::class)->run((int) $owner->tenant_id, fn () => User::factory()->role('accountant')->create());
    Subscriptions::onPlan($owner, $pro); // a yearly period on pro from now to the end of 15/06/2027 in Hebron
    $currentId = (int) DB::table('subscriptions')->where('tenant_id', $owner->tenant_id)->where('is_current', true)->value('id');

    Carbon::setTestNow('2026-06-20 10:00:00');
    $plan = fn (Plan $p) => ['id' => $p->id, 'code' => $p->code, 'name_ar' => $p->name_ar, 'price_monthly' => $p->price_monthly,
        'price_yearly' => $p->price_yearly, 'currency_code' => 'USD', 'max_users' => $p->max_users,
        'max_branches' => $p->max_branches, 'trial_days' => $p->trial_days];

    call($owner, 'GET', '/api/v1/subscription')->assertOk()->assertExactJson(['data' => [
        'current' => ['status' => 'active', 'billing_cycle' => 'yearly', 'starts_at' => '2026-06-15T10:00:00Z',
            'trial_ends_at' => null, 'current_period_ends_at' => '2027-06-15T21:00:00Z', 'ends_on' => '2027-06-15', 'suspended_at' => null, 'suspended_on' => null,
            'trial_days_left' => null, 'days_left' => 360, 'plan' => $plan($pro)],
        'usage' => ['users_count' => 2, 'branches_count' => 1],
        // Active plans only, by monthly price.
        'plans' => [$plan($starter), $plan($pro)],
        'history' => [['id' => $trialId, 'status' => 'trial', 'billing_cycle' => null, 'starts_at' => '2026-06-15T10:00:00Z',
            'trial_ends_at' => '2026-06-29T21:00:00Z', 'current_period_ends_at' => null, 'ends_on' => '2026-06-29',
            'plan' => ['id' => $starter->id, 'name_ar' => 'باقة البداية']]],
        'contact' => ['email' => 'sales@platform.test', 'phone' => '0599000000', 'payment_instructions' => 'حوالة إلى حساب المنصة'],
    ]]);
    expect($currentId)->not->toBe($trialId);
});

it('ends_on and suspended_on are the company\'s local days, the day days_left counts to', function () {
    $owner = company();
    // Europe/London: GMT in January, BST (UTC+1) in July; neither is the Asia/Hebron of registration.
    DB::table('tenants')->where('id', $owner->tenant_id)->update(['timezone' => 'Europe/London']);
    $tenant = Tenant::findOrFail($owner->tenant_id);
    app(SubscriptionService::class)->recordPaidPeriod($tenant, ['plan_id' => Plan::query()->where('code', 'starter')->value('id'),
        'billing_cycle' => 'yearly', 'current_period_ends_at' => '2027-01-15']);
    Carbon::setTestNow('2026-07-14 22:30:00'); // 23:30 on 14/07 in London, already 15/07 in Hebron
    app(SubscriptionService::class)->suspend($tenant, null);

    Carbon::setTestNow('2027-01-10 12:00:00');
    $current = call($owner, 'GET', '/api/v1/subscription')->assertOk()->json('data.current');
    // Stored as the next local midnight; the day shown is the one before it, not 16/01.
    expect($current['current_period_ends_at'])->toBe('2027-01-16T00:00:00Z')
        ->and($current['ends_on'])->toBe('2027-01-15')
        ->and($current['suspended_on'])->toBe('2026-07-14')
        ->and($current['days_left'])->toBe(5)
        ->and(Carbon::now('Europe/London')->addDays($current['days_left'])->toDateString())->toBe($current['ends_on']);
    call($owner, 'GET', '/api/v1/me')->assertJsonPath('data.subscription.ends_on', '2027-01-15')
        ->assertJsonPath('data.subscription.suspended_on', '2026-07-14');

    Carbon::setTestNow('2027-01-15 23:59:59'); // the last second of the last covered day: 0 days, that day shown
    call($owner, 'GET', '/api/v1/subscription')->assertJsonPath('data.current.ends_on', '2027-01-15')
        ->assertJsonPath('data.current.days_left', 0);
});

it('the accountant gets 403', function () {
    $owner = company();
    $accountant = app(TenantContext::class)->run((int) $owner->tenant_id,
        fn () => User::factory()->role('accountant')->create(['email' => 'acc@nour.test']));

    call($accountant, 'GET', '/api/v1/subscription')->assertForbidden()->assertJsonPath('code', 'forbidden');
    call($accountant, 'POST', '/api/v1/subscription/renewal-request', request(Plan::factory()->pro()->create()))
        ->assertForbidden()->assertJsonPath('code', 'forbidden');
    Mail::assertNothingQueued();

    // Decision 101: a role without the ability is not counted, so it never uses up the owner's three.
    foreach (range(1, 4) as $i) {
        call($accountant, 'POST', '/api/v1/subscription/renewal-request', request(Plan::query()->where('code', 'pro')->firstOrFail()))->assertForbidden();
    }
    call($owner, 'POST', '/api/v1/subscription/renewal-request', request(Plan::query()->where('code', 'pro')->firstOrFail()))->assertOk();
});

it('a renewal request queues one email and writes no row', function () {
    $owner = company();
    $pro = Plan::factory()->pro()->create();
    $inactive = Plan::factory()->create(['code' => 'old', 'is_active' => false]);
    $tables = ['audit_logs', 'subscriptions', 'plans', 'tenants', 'users'];
    $before = array_map(fn ($t) => DB::table($t)->count(), $tables);

    call($owner, 'POST', '/api/v1/subscription/renewal-request', request($pro))
        ->assertOk()->assertExactJson(['data' => ['sent' => true]]);

    expect(array_map(fn ($t) => DB::table($t)->count(), $tables))->toBe($before);
    Mail::assertQueuedCount(1);
    Mail::assertQueued(RenewalRequested::class, function (RenewalRequested $mail) use ($owner) {
        $html = $mail->render();

        return $mail->hasTo('sales@platform.test') && $mail->afterCommit === true
            && str_contains($html, 'شركة النور للتجارة') && str_contains($html, 'سامي خليل') && str_contains($html, 'owner@nour.test')
            && str_contains($html, 'الاحترافية') && str_contains($html, 'سنوي') === false && str_contains($html, 'شهري')
            && str_contains($html, '&lt;b&gt;شهريًا&lt;/b&gt;') // the message is escaped
            && str_contains($html, 'رقم الشركة <bdi>'.$owner->tenant_id.'</bdi>') && $mail->hasReplyTo('owner@nour.test');
    });

    // An inactive plan, an unknown cycle and a message over 1,000 characters are refused; nothing more is queued.
    call($owner, 'POST', '/api/v1/subscription/renewal-request', ['plan_id' => $inactive->id, 'billing_cycle' => 'weekly',
        'message' => str_repeat('a', 1001)])->assertUnprocessable()->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors(['plan_id', 'billing_cycle', 'message'], 'errors');
    Mail::assertQueuedCount(1);

    // The company's own current plan stays a valid choice after the platform owner switches it off (decision 108).
    DB::table('plans')->where('code', 'starter')->update(['is_active' => false]);
    call($owner, 'POST', '/api/v1/subscription/renewal-request', ['plan_id' => DB::table('plans')->where('code', 'starter')->value('id'),
        'billing_cycle' => 'yearly'])->assertOk();
    Mail::assertQueuedCount(2);
});

it('the fourth request of a day gets 429', function () {
    $owner = company();
    $other = company('owner@other.test', 'شركة أخرى');
    $pro = Plan::factory()->pro()->create();

    foreach (range(1, 3) as $i) {
        Carbon::setTestNow('2026-06-15 1'.$i.':00:00');
        call($owner, 'POST', '/api/v1/subscription/renewal-request', request($pro))->assertOk();
    }
    call($owner, 'POST', '/api/v1/subscription/renewal-request', request($pro))
        ->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
    // Per company: another company still sends.
    call($other, 'POST', '/api/v1/subscription/renewal-request', request($pro))->assertOk();
    Mail::assertQueuedCount(4);

    // The 24 hours start at the first request (11:00 on 15/06 here): still refused just before, allowed after.
    Carbon::setTestNow('2026-06-16 10:59:00');
    call($owner, 'POST', '/api/v1/subscription/renewal-request', request($pro))->assertStatus(429);
    Carbon::setTestNow('2026-06-16 11:00:01');
    call($owner, 'POST', '/api/v1/subscription/renewal-request', request($pro))->assertOk();
});

it('an expired company may send it', function () {
    $owner = company();
    $pro = Plan::factory()->pro()->create();
    Carbon::setTestNow('2026-06-30 10:00:00');
    app(SubscriptionService::class)->expireDue();

    call($owner, 'GET', '/api/v1/me')->assertJsonPath('data.read_only', true);
    call($owner, 'GET', '/api/v1/subscription')->assertOk()->assertJsonPath('data.current.status', 'expired')
        ->assertJsonPath('data.current.trial_days_left', null)->assertJsonPath('data.current.days_left', null);
    call($owner, 'POST', '/api/v1/subscription/renewal-request', request($pro))->assertOk()->assertExactJson(['data' => ['sent' => true]]);
    Mail::assertQueued(RenewalRequested::class, 1);
});

it('with no contact address it goes to the platform owner, with neither to the log (decision 108)', function () {
    $owner = company();
    $pro = Plan::factory()->pro()->create();
    config(['platform.contact.email' => null]);
    $log = Log::spy();

    call($owner, 'POST', '/api/v1/subscription/renewal-request', request($pro))->assertOk();
    Mail::assertNothingQueued();
    $log->shouldHaveReceived('error')->once()->withArgs(fn (string $m, array $c) => str_contains($m, 'no platform address')
        && $c['company'] === 'شركة النور للتجارة' && $c['plan'] === 'الاحترافية' && $c['message'] === request($pro)['message']);

    DB::table('users')->insert(['name' => 'مالك المنصة', 'email' => 'boss@platform.test', 'password' => 'x',
        'is_platform_owner' => true, 'created_at' => now(), 'updated_at' => now()]);
    call($owner, 'POST', '/api/v1/subscription/renewal-request', request($pro))->assertOk();
    Mail::assertQueued(RenewalRequested::class, fn (RenewalRequested $m) => $m->hasTo('boss@platform.test'));

    // A mail that fails is logged with the whole request.
    (new RenewalRequested(1, 'ش', 'س', 's@x.test', null, 'الاحترافية', 'monthly', null))->failed(new RuntimeException('smtp down'));
    $log->shouldHaveReceived('error')->withArgs(fn (string $m, array $c) => str_contains($m, 'smtp down') && $c['tenant_id'] === 1);
});
