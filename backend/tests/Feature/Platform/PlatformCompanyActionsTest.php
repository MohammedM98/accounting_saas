<?php

namespace Tests\Feature\Platform\PlatformCompanyActions;

use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Services\SubscriptionService;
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
| The platform owner's five actions on a company (docs/packages/PK-10.md PK-10-P3-07; screen S5-06
| parts 3 and 5): record a paid period, extend a trial, suspend the subscription, block and unblock
| the company with its name typed again. The subscription actions go through SubscriptionService
| (PK-10-P3-01); a block sets tenants.status = 'suspended' and ends every session of the company's
| users (S5 point 9). Each writes a platform audit row (tenant_id NULL). A company registered on
| 15/06/2026 at 13:00 in Asia/Hebron (UTC+3) has a 14-day trial on starter whose last covered day
| is 29/06 (it ends 29/06 21:00 UTC).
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

/** A company registered as S1-02 does it, with its trial; its owner. */
function companyOwner(string $name = 'شركة النور للتجارة', string $email = 'owner@nour.test'): User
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
function send(User $user, string $method, string $uri, array $body = []): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs(User::forSignIn()->findOrFail($user->id), 'web')->json($method, $uri, $body);
}

/** @return list<array{status: string, is_current: int}> the rows of $user's company, oldest first */
function rows(User $user): array
{
    return array_values(DB::table('subscriptions')->where('tenant_id', $user->tenant_id)->orderBy('id')->get(['status', 'is_current'])
        ->map(fn ($r) => ['status' => (string) $r->status, 'is_current' => (int) $r->is_current])->all());
}

/** @return list<array{event: string, type: string|null, new: array<string, mixed>|null}> the platform audit rows, oldest first */
function platformEvents(): array
{
    return array_values(AuditLog::withoutGlobalScope('tenant')->whereNull('tenant_id')->whereIn('auditable_type', ['subscriptions', 'tenants'])
        ->orderBy('id')->get()->map(fn (AuditLog $a) => ['event' => $a->event, 'type' => $a->auditable_type, 'new' => $a->new_values])->all());
}

/** @return array{event: string, type: string|null, new: array<string, mixed>|null} the latest platform audit row */
function lastEvent(): array
{
    $events = platformEvents();
    expect($events)->not->toBeEmpty();

    return $events[count($events) - 1];
}

/** Two live sessions of $user, as the database session driver writes them. */
function signIn(User $user, string $prefix): void
{
    foreach ([1, 2] as $n) {
        DB::table('sessions')->insert(['id' => str_pad("{$prefix}{$n}", 40, 'x'), 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => '', 'last_activity' => now()->getTimestamp()]);
    }
}

it('records a paid period and lifts the read-only state', function () {
    $owner = companyOwner();
    $platform = platformOwner();
    Carbon::setTestNow('2026-06-30 10:00:00'); // the trial ended yesterday
    app(SubscriptionService::class)->expireDue();
    send($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'فرع رام الله'])->assertStatus(423);
    $pro = Plan::factory()->pro()->create();

    // A company user may not record its own payment (SB-01).
    send($owner, 'POST', "/api/v1/platform/companies/{$owner->tenant_id}/subscriptions", ['plan_id' => $pro->id,
        'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-07-30'])->assertStatus(403);

    send($platform, 'POST', "/api/v1/platform/companies/{$owner->tenant_id}/subscriptions", ['plan_id' => $pro->id,
        'billing_cycle' => 'monthly', 'starts_at' => '2026-06-30', 'current_period_ends_at' => '2026-07-30', 'notes' => 'حوالة بنكية'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.billing_cycle', 'monthly')
        ->assertJsonPath('data.starts_at', '2026-06-29T21:00:00Z')
        ->assertJsonPath('data.current_period_ends_at', '2026-07-30T21:00:00Z')
        ->assertJsonPath('data.notes', 'حوالة بنكية')
        ->assertJsonPath('data.plan.code', 'pro');

    expect(rows($owner))->toBe([['status' => 'expired', 'is_current' => 0], ['status' => 'active', 'is_current' => 1]])
        ->and(lastEvent())->toMatchArray(['event' => 'created', 'type' => 'subscriptions'])
        ->and(lastEvent()['new'])->toMatchArray(['status' => 'active', 'notes' => 'حوالة بنكية']);
    send($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'فرع رام الله'])->assertCreated();

    send($platform, 'POST', '/api/v1/platform/companies/999999/subscriptions', ['plan_id' => $pro->id,
        'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-07-30'])->assertNotFound()->assertJsonPath('code', 'not_found');
    // A company user learns nothing of which companies exist: 403 whatever the id.
    send($owner, 'POST', '/api/v1/platform/companies/999999/subscriptions', ['plan_id' => $pro->id,
        'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-07-30'])->assertStatus(403)->assertJsonPath('code', 'forbidden');
});

it("refuses a plan over the company's limits", function () {
    $owner = companyOwner();
    app(TenantContext::class)->run((int) $owner->tenant_id, fn () => User::factory()->count(2)->create());
    $basic = Plan::factory()->basic()->create(); // 2 users; the company has 3 active
    $before = rows($owner);
    $events = count(platformEvents());

    send(platformOwner(), 'POST', "/api/v1/platform/companies/{$owner->tenant_id}/subscriptions", ['plan_id' => $basic->id,
        'billing_cycle' => 'yearly', 'current_period_ends_at' => '2027-06-14'])
        ->assertStatus(409)->assertJsonPath('code', 'plan_limit_reached');

    expect(rows($owner))->toBe($before)->and(platformEvents())->toHaveCount($events);
});

it('extends a trial only before any payment, past today and the current end', function () {
    $owner = companyOwner();
    $platform = platformOwner();
    $uri = "/api/v1/platform/companies/{$owner->tenant_id}/extend-trial";

    foreach (['2026-06-29', '2026-06-15', '2026-06-01', 'next week', '', '2040-01-01'] as $end) { // the current end, today, the past, not a date, none, past 2038
        send($platform, 'POST', $uri, ['trial_ends_at' => $end])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('trial_ends_at');
    }
    expect(rows($owner))->toBe([['status' => 'trial', 'is_current' => 1]]);

    send($platform, 'POST', $uri, ['trial_ends_at' => '2026-07-06'])->assertCreated()
        ->assertJsonPath('data.status', 'trial')->assertJsonPath('data.trial_ends_at', '2026-07-06T21:00:00Z')
        ->assertJsonPath('data.plan.code', 'starter');
    expect(rows($owner))->toBe([['status' => 'trial', 'is_current' => 0], ['status' => 'trial', 'is_current' => 1]])
        ->and(lastEvent())->toMatchArray(['event' => 'created', 'type' => 'subscriptions']);

    // Once paid, never again.
    send($platform, 'POST', "/api/v1/platform/companies/{$owner->tenant_id}/subscriptions", ['plan_id' => Plan::query()->where('code', 'starter')->value('id'),
        'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-07-14'])->assertCreated();
    send($platform, 'POST', $uri, ['trial_ends_at' => '2026-08-30'])->assertStatus(422)->assertJsonValidationErrors('trial_ends_at');
    expect(rows($owner))->toHaveCount(3);
});

it('a paid period ends after today', function () {
    $owner = companyOwner();
    $platform = platformOwner();
    $starter = Plan::query()->where('code', 'starter')->value('id');
    $uri = "/api/v1/platform/companies/{$owner->tenant_id}/subscriptions";

    foreach ([
        [['current_period_ends_at' => '2026-06-15'], 'current_period_ends_at'], // today
        [['current_period_ends_at' => '2026-06-10'], 'current_period_ends_at'], // the past
        [['starts_at' => '2026-06-10', 'current_period_ends_at' => '2026-06-09'], 'current_period_ends_at'], // before its start
        [['starts_at' => '2026-06-20', 'current_period_ends_at' => '2026-07-20'], 'starts_at'], // a start after today
        [['current_period_ends_at' => '15/07/2026'], 'current_period_ends_at'], // not Y-m-d
        [['current_period_ends_at' => '2040-01-01'], 'current_period_ends_at'], // past what a timestamp column holds: 422, not 500
        [['starts_at' => '1900-01-01', 'current_period_ends_at' => '2026-07-15'], 'starts_at'],
        [['current_period_ends_at' => '2026-07-15', 'billing_cycle' => 'weekly'], 'billing_cycle'],
        [['current_period_ends_at' => '2026-07-15', 'plan_id' => null], 'plan_id'],
        [['current_period_ends_at' => '2026-07-15', 'notes' => str_repeat('ن', 501)], 'notes'],
    ] as [$body, $field]) {
        send($platform, 'POST', $uri, $body + ['plan_id' => $starter, 'billing_cycle' => 'monthly'])
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors($field);
    }
    $inactive = Plan::factory()->pro()->create(['is_active' => false]);
    send($platform, 'POST', $uri, ['plan_id' => $inactive->id, 'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-07-15'])
        ->assertStatus(422)->assertJsonValidationErrors('plan_id');
    expect(rows($owner))->toBe([['status' => 'trial', 'is_current' => 1]]);

    send($platform, 'POST', $uri, ['plan_id' => $starter, 'billing_cycle' => 'monthly', 'current_period_ends_at' => '2026-06-16'])
        ->assertCreated()->assertJsonPath('data.current_period_ends_at', '2026-06-16T21:00:00Z');
});

it('suspends with a note', function () {
    $owner = companyOwner();
    $platform = platformOwner();
    $uri = "/api/v1/platform/companies/{$owner->tenant_id}/suspend-subscription";

    send($platform, 'POST', $uri, ['notes' => str_repeat('ن', 501)])->assertStatus(422)->assertJsonValidationErrors('notes');
    send($platform, 'POST', $uri, ['notes' => 'لم يُدفع رسم حزيران'])->assertOk()
        ->assertJsonPath('data.status', 'suspended')->assertJsonPath('data.suspended_at', '2026-06-15T10:00:00Z');

    expect(lastEvent())->toMatchArray(['event' => 'updated', 'type' => 'subscriptions'])
        ->and(lastEvent()['new'])->toMatchArray(['status' => 'suspended', 'notes' => 'لم يُدفع رسم حزيران']);
    send($owner, 'GET', '/api/v1/me')->assertOk()->assertJsonPath('data.read_only', true);
    send($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'فرع رام الله'])->assertStatus(423);

    // Already suspended.
    send($platform, 'POST', $uri, ['notes' => 'مرة ثانية'])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
});

it('blocks with the name and signs the users out', function () {
    $owner = companyOwner();
    $other = companyOwner('شركة الأمل', 'owner@amal.test');
    $platform = platformOwner();
    $switchedOff = app(TenantContext::class)->run((int) $owner->tenant_id, fn () => User::factory()->create(['is_active' => false]));
    signIn($owner, 'a');
    signIn($switchedOff, 'c');
    signIn($other, 'b');

    send($owner, 'POST', "/api/v1/platform/companies/{$owner->tenant_id}/block", ['confirm_name' => 'شركة النور للتجارة'])->assertStatus(403);
    send($platform, 'POST', "/api/v1/platform/companies/{$owner->tenant_id}/block", ['confirm_name' => 'شركة النور للتجارة'])
        ->assertOk()->assertJsonPath('data', ['id' => $owner->tenant_id, 'status' => 'suspended']);

    expect(DB::table('tenants')->where('id', $owner->tenant_id)->value('status'))->toBe('suspended')
        ->and(DB::table('sessions')->where('user_id', $owner->id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $switchedOff->id)->count())->toBe(0) // active or not
        ->and(DB::table('sessions')->where('user_id', $other->id)->count())->toBe(2)
        ->and(lastEvent())->toBe(['event' => 'updated', 'type' => 'tenants', 'new' => ['status' => 'suspended']]);
    send($owner, 'GET', '/api/v1/me')->assertStatus(403)->assertJsonPath('code', 'company_blocked');

    // Already blocked.
    send($platform, 'POST', "/api/v1/platform/companies/{$owner->tenant_id}/block", ['confirm_name' => 'شركة النور للتجارة'])
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');
});

it('unblocks', function () {
    $owner = companyOwner();
    $platform = platformOwner();
    $uri = "/api/v1/platform/companies/{$owner->tenant_id}";

    send($platform, 'POST', "{$uri}/unblock", ['confirm_name' => 'شركة النور للتجارة'])->assertStatus(422); // not blocked
    send($platform, 'POST', "{$uri}/block", ['confirm_name' => 'شركة النور للتجارة'])->assertOk();
    send($platform, 'POST', "{$uri}/unblock", ['confirm_name' => 'شركة النور للتجارة'])
        ->assertOk()->assertJsonPath('data', ['id' => $owner->tenant_id, 'status' => 'active']);

    expect(DB::table('tenants')->where('id', $owner->tenant_id)->value('status'))->toBe('active')
        ->and(lastEvent())->toBe(['event' => 'updated', 'type' => 'tenants', 'new' => ['status' => 'active']]);
    send($owner, 'GET', '/api/v1/me')->assertOk();
});

it('refuses another name', function () {
    $owner = companyOwner();
    $platform = platformOwner();
    signIn($owner, 'a');
    $uri = "/api/v1/platform/companies/{$owner->tenant_id}";
    $events = count(platformEvents());

    foreach (['شركة النور', 'شركة النور للتجارة.', ''] as $name) {
        send($platform, 'POST', "{$uri}/block", ['confirm_name' => $name])
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('confirm_name');
    }
    expect(DB::table('tenants')->where('id', $owner->tenant_id)->value('status'))->toBe('active')
        ->and(DB::table('sessions')->where('user_id', $owner->id)->count())->toBe(2)
        ->and(platformEvents())->toHaveCount($events);

    send($platform, 'POST', "{$uri}/block", ['confirm_name' => 'شركة النور للتجارة'])->assertOk();
    send($platform, 'POST', "{$uri}/unblock", ['confirm_name' => 'شركة الأمل'])->assertStatus(422)->assertJsonValidationErrors('confirm_name');
    expect(DB::table('tenants')->where('id', $owner->tenant_id)->value('status'))->toBe('suspended');
});
