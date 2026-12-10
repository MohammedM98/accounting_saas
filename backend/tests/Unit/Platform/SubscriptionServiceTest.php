<?php

namespace Tests\Unit\Platform\SubscriptionService;

use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Queries\AuditLogQuery;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Platform\Enums\BillingCycle;
use App\Modules\Platform\Enums\SubscriptionStatus;
use App\Modules\Platform\Jobs\ExpireSubscriptions;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Registration\StartTrial;
use App\Modules\Platform\Services\CurrentSubscription;
use App\Modules\Platform\Services\SubscriptionService;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/*
| SubscriptionService, CurrentSubscription and the hourly ExpireSubscriptions (PK-10 section 1,
| PK-10-P3-01). Today is 15/06/2026 and the tests' plans are basic and pro of section 2, basic the
| registration plan. A company registered by the service is in Asia/Hebron (UTC+3 in summer, UTC+2 in
| winter): an end typed as a date is stored as the UTC moment of the next local midnight.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-06-15 09:00:00'); // 12:00 in Hebron
    Plan::factory()->basic()->create();
    Plan::factory()->pro()->create();
    config(['platform.default_plan' => 'basic']);
});

afterEach(function () {
    app(TenantContext::class)->clear();
    Carbon::setTestNow();
});

/** Registers a company through the service, as POST /api/v1/register does. */
function registerCompany(string $email = 'owner@example.test'): Tenant
{
    $owner = app(RegistrationService::class)->register(
        ['name' => 'شركة '.$email, 'legal_name' => null, 'tax_number' => null, 'base_currency_code' => 'ILS'],
        ['name' => 'المالك', 'email' => $email, 'phone' => '0590000000', 'password' => 'Password-2026'],
    );
    Auth::guard('web')->logout();

    return Tenant::findOrFail($owner->tenant_id);
}

/** @return array<int, Subscription> the company's rows, oldest first */
function rowsOf(Tenant $tenant): array
{
    return app(TenantContext::class)->run($tenant->id, fn () => Subscription::with('plan')->orderBy('id')->get()->values()->all());
}

function currentOf(Tenant $tenant): Subscription
{
    return app(TenantContext::class)->run($tenant->id, fn () => Subscription::with('plan')->where('is_current', true)->sole());
}

/** basic or pro of PK-10 section 2. */
function plan(string $code): Plan
{
    return Plan::where('code', $code)->sole();
}

function service(): SubscriptionService
{
    return app(SubscriptionService::class);
}

/** The ApiException $fn throws, for its code, status and fields. */
function refusal(callable $fn): ApiException
{
    try {
        $fn();
    } catch (ApiException $e) {
        return $e;
    }
    throw new \LogicException('Expected an ApiException.');
}

/** @return array<int, AuditLog> the platform rows (tenant_id NULL) about subscriptions, oldest first */
function platformRows(): array
{
    return AuditLog::withoutGlobalScope('tenant')->whereNull('tenant_id')->where('auditable_type', 'subscriptions')
        ->orderBy('id')->get()->values()->all();
}

it('registration starts a trial on the default plan', function () {
    expect(config('registration.parts'))->toContain(StartTrial::class);

    $tenant = registerCompany();

    $row = currentOf($tenant);
    expect(rowsOf($tenant))->toHaveCount(1)
        ->and($row->status)->toBe(SubscriptionStatus::Trial)
        ->and($row->plan->code)->toBe('basic')
        ->and($row->billing_cycle)->toBeNull()
        ->and($row->starts_at->toDateTimeString())->toBe('2026-06-15 09:00:00')
        // The last covered day is 29/06 in Hebron; the trial ends at its local midnight after it.
        ->and($row->trial_ends_at?->utc()->toDateTimeString())->toBe('2026-06-29 21:00:00')
        ->and(app(CurrentSubscription::class)->daysLeft($row))->toBe(14)
        ->and(app(CurrentSubscription::class)->isReadOnly($tenant->id))->toBeFalse();

    // A registration plan with no trial days is a server fault, and the registration writes nothing.
    plan('basic')->update(['trial_days' => 0]);
    expect(fn () => registerCompany('second@example.test'))->toThrow(\RuntimeException::class)
        ->and(Tenant::count())->toBe(1);
});

it('a paid period switches the old row off and adds an active row', function () {
    $tenant = registerCompany();
    // A start after today is refused: the days before it would be unpaid but writable.
    $e = refusal(fn () => service()->recordPaidPeriod($tenant, ['plan_id' => plan('pro')->id, 'billing_cycle' => 'monthly',
        'starts_at' => '2026-06-20', 'current_period_ends_at' => '2026-07-15']));
    expect([$e->errorCode, array_keys($e->errors)])->toBe(['validation_failed', ['starts_at']]);

    $paid = service()->recordPaidPeriod($tenant, ['plan_id' => plan('pro')->id, 'billing_cycle' => 'monthly',
        'current_period_ends_at' => '2026-07-15', 'notes' => 'حوالة بنكية']);

    [$trial, $first] = rowsOf($tenant);
    expect($trial->is_current)->toBeFalse()
        ->and($trial->status)->toBe(SubscriptionStatus::Trial)
        ->and($first->id)->toBe($paid->id)
        ->and($first->is_current)->toBeTrue()
        ->and($first->status)->toBe(SubscriptionStatus::Active)
        ->and($first->billing_cycle)->toBe(BillingCycle::Monthly)
        ->and($first->plan->code)->toBe('pro')
        // A trial is not a paid period: the first one starts now.
        ->and($first->starts_at->toDateTimeString())->toBe('2026-06-15 09:00:00')
        ->and($first->current_period_ends_at?->utc()->toDateTimeString())->toBe('2026-07-15 21:00:00')
        ->and($first->trial_ends_at)->toBeNull();

    // A renewal while the period runs starts at its stored end: no day falls between the two rows.
    service()->recordPaidPeriod($tenant, ['plan_id' => plan('pro')->id, 'billing_cycle' => 'yearly',
        'current_period_ends_at' => '2027-07-15']);
    $rows = rowsOf($tenant);
    expect($rows)->toHaveCount(3)
        ->and($rows[1]->is_current)->toBeFalse()
        ->and($rows[2]->starts_at->utc()->toDateTimeString())->toBe('2026-07-15 21:00:00')
        ->and($rows[2]->billing_cycle)->toBe(BillingCycle::Yearly);

    // A typed start never cuts the running period short; the day after its last covered day is its own end.
    $e = refusal(fn () => service()->recordPaidPeriod($tenant, ['plan_id' => plan('pro')->id, 'billing_cycle' => 'monthly',
        'starts_at' => '2026-08-01', 'current_period_ends_at' => '2026-08-31']));
    expect([$e->errorCode, array_keys($e->errors)])->toBe(['validation_failed', ['starts_at']]);
    service()->recordPaidPeriod($tenant, ['plan_id' => plan('pro')->id, 'billing_cycle' => 'monthly',
        'starts_at' => '2027-07-16', 'current_period_ends_at' => '2027-08-15']);
    expect(currentOf($tenant)->starts_at->utc()->toDateTimeString())->toBe('2027-07-15 21:00:00');

    // Refused, and nothing changes: an end not after today, an end not after the start, an inactive plan.
    $before = count(rowsOf($tenant));
    foreach ([
        [['current_period_ends_at' => '2026-06-15'], 'current_period_ends_at'],
        [['starts_at' => '2027-08-16', 'current_period_ends_at' => '2027-08-15'], 'current_period_ends_at'],
        [['plan_id' => Plan::factory()->create(['is_active' => false])->id], 'plan_id'],
    ] as [$data, $field]) {
        $e = refusal(fn () => service()->recordPaidPeriod($tenant, [...['plan_id' => plan('pro')->id, 'billing_cycle' => 'monthly',
            'current_period_ends_at' => '2026-09-30'], ...$data]));
        expect([$e->errorCode, $e->status, array_keys($e->errors)])->toBe(['validation_failed', 422, [$field]]);
    }
    expect(rowsOf($tenant))->toHaveCount($before);
});

it("a plan over the company's users is refused with plan_limit_reached", function () {
    $tenant = registerCompany();
    app(TenantContext::class)->run($tenant->id, function () {
        User::factory()->count(2)->create(); // 3 active users with the owner
        User::factory()->create(['is_active' => false]); // a switched-off user does not count
    });

    $e = refusal(fn () => service()->recordPaidPeriod($tenant, ['plan_id' => plan('basic')->id, 'billing_cycle' => 'monthly',
        'current_period_ends_at' => '2026-07-15']));
    expect([$e->errorCode, $e->status])->toBe(['plan_limit_reached', 409])
        ->and(rowsOf($tenant))->toHaveCount(1)
        ->and(currentOf($tenant)->status)->toBe(SubscriptionStatus::Trial);

    // The branches count the same way; a plan at the limit passes.
    $twoUsersOneBranch = Plan::factory()->create(['max_users' => 3, 'max_branches' => 1]);
    app(TenantContext::class)->run($tenant->id, fn () => Branch::create(['code' => 'B2', 'name' => 'فرع ثان']));
    $e = refusal(fn () => service()->recordPaidPeriod($tenant, ['plan_id' => $twoUsersOneBranch->id, 'billing_cycle' => 'monthly',
        'current_period_ends_at' => '2026-07-15']));
    expect($e->errorCode)->toBe('plan_limit_reached');

    $noLimit = Plan::factory()->create(['max_users' => null, 'max_branches' => 2]);
    expect(service()->recordPaidPeriod($tenant, ['plan_id' => $noLimit->id, 'billing_cycle' => 'monthly',
        'current_period_ends_at' => '2026-07-15'])->status)->toBe(SubscriptionStatus::Active);
});

it('extending a trial only for a company that never paid', function () {
    $tenant = registerCompany();

    $row = service()->extendTrial($tenant, '2026-07-10');
    $rows = rowsOf($tenant);
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->is_current)->toBeFalse()
        ->and($row->is_current)->toBeTrue()
        ->and($row->status)->toBe(SubscriptionStatus::Trial)
        ->and($row->plan_id)->toBe(plan('basic')->id)
        ->and($row->trial_ends_at?->utc()->toDateTimeString())->toBe('2026-07-10 21:00:00');

    // Not after the current end, not after today.
    foreach (['2026-07-10', '2026-06-15'] as $date) {
        $e = refusal(fn () => service()->extendTrial($tenant, $date));
        expect([$e->errorCode, array_keys($e->errors)])->toBe(['validation_failed', ['trial_ends_at']]);
    }

    // Once paid, never again, even after the paid period expired.
    service()->recordPaidPeriod($tenant, ['plan_id' => plan('basic')->id, 'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-07-15']);
    Carbon::setTestNow('2026-08-01 09:00:00');
    service()->expireDue();
    $e = refusal(fn () => service()->extendTrial($tenant, '2026-09-01'));
    expect([$e->errorCode, array_keys($e->errors)])->toBe(['validation_failed', ['trial_ends_at']])
        ->and(rowsOf($tenant))->toHaveCount(3);
});

it('suspend sets suspended_at', function () {
    $tenant = registerCompany();
    service()->recordPaidPeriod($tenant, ['plan_id' => plan('basic')->id, 'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-07-15', 'notes' => 'نقداً']);
    Carbon::setTestNow('2026-06-20 10:00:00');

    $row = service()->suspend($tenant, 'لم تُدفع الحوالة');
    expect($row->status)->toBe(SubscriptionStatus::Suspended)
        ->and($row->suspended_at?->toDateTimeString())->toBe('2026-06-20 10:00:00')
        ->and($row->is_current)->toBeTrue()
        ->and(rowsOf($tenant))->toHaveCount(2)
        ->and(app(CurrentSubscription::class)->isReadOnly($tenant->id))->toBeTrue();

    $e = refusal(fn () => service()->suspend($tenant, null));
    expect($e->errorCode)->toBe('validation_failed');

    // An extended trial never lifts a suspension.
    $trial = registerCompany('trial@example.test');
    service()->suspend($trial, null);
    $e = refusal(fn () => service()->extendTrial($trial, '2026-07-31'));
    expect([$e->errorCode, array_keys($e->errors)])->toBe(['validation_failed', ['trial_ends_at']])
        ->and(currentOf($trial)->status)->toBe(SubscriptionStatus::Suspended);
});

it('the job expires a trial and a paid period past their end', function () {
    $trial = registerCompany('a@example.test');
    $paid = registerCompany('b@example.test');
    $running = registerCompany('c@example.test');
    service()->recordPaidPeriod($paid, ['plan_id' => plan('basic')->id, 'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-07-15']);
    service()->recordPaidPeriod($running, ['plan_id' => plan('basic')->id, 'billing_cycle' => 'yearly', 'current_period_ends_at' => '2027-06-14']);

    // 16/07 00:00:01 in Hebron: both ends have passed, and the job has not run yet.
    Carbon::setTestNow('2026-07-15 21:00:01');
    $current = app(CurrentSubscription::class);
    expect($current->isReadOnly($trial->id))->toBeTrue()
        ->and($current->isReadOnly($paid->id))->toBeTrue()
        ->and($current->isReadOnly($running->id))->toBeFalse();

    ExpireSubscriptions::dispatchSync();

    expect(currentOf($trial)->status)->toBe(SubscriptionStatus::Expired)
        ->and(currentOf($paid)->status)->toBe(SubscriptionStatus::Expired)
        ->and(currentOf($running)->status)->toBe(SubscriptionStatus::Active)
        ->and($current->isReadOnly($trial->id))->toBeTrue()
        ->and(service()->expireDue())->toBe(0);

    // Scheduled every hour.
    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->description, 'ExpireSubscriptions'));
    expect($events)->toHaveCount(1)
        ->and($events->first()?->expression)->toBe('0 * * * *');
});

it('a renewal recorded during the job is not expired', function () {
    $tenant = registerCompany();
    Carbon::setTestNow('2026-06-30 09:00:00'); // the trial ended at 29/06 21:00 UTC

    // The renewal lands after the job read its list of companies, before it takes the company's lock.
    $renewed = false;
    DB::listen(function (QueryExecuted $query) use (&$renewed, $tenant) {
        if (! $renewed && str_contains($query->sql, 'from `subscriptions`')) {
            $renewed = true;
            service()->recordPaidPeriod($tenant, ['plan_id' => plan('basic')->id, 'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-07-30']);
        }
    });

    expect(service()->expireDue())->toBe(0)
        ->and($renewed)->toBeTrue()
        ->and(currentOf($tenant)->status)->toBe(SubscriptionStatus::Active)
        ->and(app(CurrentSubscription::class)->isReadOnly($tenant->id))->toBeFalse();
});

it('each change writes a platform audit row', function () {
    DB::table('users')->insert(['name' => 'مالك المنصة', 'email' => 'platform@example.test', 'password' => 'x',
        'is_platform_owner' => true, 'created_at' => now(), 'updated_at' => now()]);
    $platformOwner = User::forSignIn()->where('email', 'platform@example.test')->sole();

    $tenant = registerCompany();
    expect(platformRows())->toHaveCount(1); // the trial of the registration
    $extendable = registerCompany('second@example.test');

    Auth::guard('sanctum')->setUser($platformOwner);
    $paid = service()->recordPaidPeriod($tenant, ['plan_id' => plan('basic')->id, 'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-07-15', 'notes' => 'حوالة بنكية']);
    $trial = service()->extendTrial($extendable, '2026-07-31');
    service()->suspend($tenant, 'لم تُدفع');
    Carbon::setTestNow('2026-08-01 09:00:00');
    service()->expireDue();

    $rows = collect(platformRows())->slice(2)->values(); // after the two registrations' trials
    expect($rows->map(fn (AuditLog $r) => [$r->event, $r->auditable_id])->all())->toBe([
        ['created', $paid->id], ['created', $trial->id], ['updated', $paid->id], ['updated', $trial->id],
    ])
        ->and($rows[0]?->user_id)->toBe($platformOwner->id)
        ->and($rows[0]?->new_values)->toMatchArray(['notes' => 'حوالة بنكية'])
        ->and($rows[2]?->new_values)->toMatchArray(['status' => 'suspended', 'notes' => 'لم تُدفع'])
        ->and($rows[3]?->new_values)->toMatchArray(['status' => 'expired']);
});

it("the company's own audit row never holds the notes", function () {
    $tenant = registerCompany();
    service()->recordPaidPeriod($tenant, ['plan_id' => plan('basic')->id, 'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-07-15', 'notes' => 'حوالة بنكية رقم 77']);
    service()->suspend($tenant, 'ملاحظة داخلية');

    $own = app(TenantContext::class)->run($tenant->id, fn () => AuditLog::where('auditable_type', 'subscriptions')->get());
    expect($own->count())->toBeGreaterThanOrEqual(3); // the trial, the switch-off, the paid row, the suspension
    foreach ($own as $row) {
        $text = (string) json_encode([$row->old_values, $row->new_values], JSON_UNESCAPED_UNICODE);
        expect(str_contains($text, 'notes') || str_contains($text, 'حوالة') || str_contains($text, 'ملاحظة'))->toBeFalse();
    }
    expect(json_encode(collect(platformRows())->pluck('new_values'), JSON_UNESCAPED_UNICODE))
        ->toContain('حوالة بنكية رقم 77')->toContain('ملاحظة داخلية');
});

it("an end typed as a date ends at the company's next local midnight", function () {
    $tenant = registerCompany();
    $current = app(CurrentSubscription::class);
    $row = service()->recordPaidPeriod($tenant, ['plan_id' => plan('basic')->id, 'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-07-15']);
    expect($row->current_period_ends_at?->utc()->toDateTimeString())->toBe('2026-07-15 21:00:00')
        ->and($current->daysLeft($row))->toBe(30);

    // 15/07 at 23:59 in Hebron: the last covered day, 0 days left, still writable.
    Carbon::setTestNow('2026-07-15 20:59:00');
    expect($current->daysLeft(currentOf($tenant)))->toBe(0)
        ->and($current->isReadOnly($tenant->id))->toBeFalse();
    // 16/07 at 00:00 in Hebron: read-only before the job runs.
    Carbon::setTestNow('2026-07-15 21:00:00');
    expect($current->daysLeft(currentOf($tenant)))->toBe(0)
        ->and($current->isReadOnly($tenant->id))->toBeTrue();

    // In winter Hebron is UTC+2; another time zone moves the moment with it.
    Carbon::setTestNow('2026-06-15 09:00:00');
    $row = service()->recordPaidPeriod($tenant, ['plan_id' => plan('basic')->id, 'billing_cycle' => 'yearly', 'starts_at' => '2026-07-16', 'current_period_ends_at' => '2026-12-31']);
    expect($row->current_period_ends_at?->utc()->toDateTimeString())->toBe('2026-12-31 22:00:00');
    $utc = registerCompany('x@example.test');
    DB::table('tenants')->where('id', $utc->id)->update(['timezone' => 'UTC']);
    $row = service()->extendTrial($utc, '2026-06-30');
    expect($row->trial_ends_at?->utc()->toDateTimeString())->toBe('2026-07-01 00:00:00');

    // A company with no current row is read-only (fails closed).
    expect($current->isReadOnly(Tenant::factory()->withoutSubscription()->create()->id))->toBeTrue();
});

it('the audit log labels a subscription by its plan code and status', function () {
    $tenant = registerCompany();

    $rows = app(TenantContext::class)->run($tenant->id, fn () => app(AuditLogQuery::class)->list([
        'from' => now()->subDay(), 'to' => now()->addDay(), 'auditable_type' => 'subscriptions']))->items();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->getAttribute('label'))->toBe('basic-trial');
});
