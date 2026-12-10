<?php

namespace Tests\Feature\Platform\Subscription;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Services\SubscriptionService;
use App\Support\PublicRoutes;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Subscriptions;

use function Pest\Laravel\actingAs;

/*
| V-33, the read-only company (docs/packages/PK-10.md PK-10-P3-02): EnsureCompanyWritable answers 423
| company_read_only to every write of a company whose current subscription is expired or suspended, or
| a trial or paid period past its end before the hourly job ran, before any ability check; reads,
| sign-out, the verification resend, the subscription routes and the user's own password, two-factor
| and sessions pass (owner's decision 3, config/read_only_exempt.php). GET /api/v1/me answers
| subscription and read_only by the same rule. A company registered on 15/06/2026 at 13:00 in
| Asia/Hebron (UTC+3) has a 14-day trial whose last covered day is 29/06 (it ends 29/06 21:00 UTC).
| PK-10-P6-01 adds the walk over every route.
*/

uses(RefreshDatabase::class);

const PASSWORD = 'Nour-Trade-2026!';

beforeEach(function () {
    Notification::fake();
    Carbon::setTestNow('2026-06-15 10:00:00');
});

afterEach(function () {
    app(TenantContext::class)->clear();
    Carbon::setTestNow();
});

/** A company registered as S1-02 does it, with its trial; its owner. */
function owner(): User
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'legal_name' => null,
        'tax_number' => '562345678', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => 'owner@nour.test', 'phone' => '0599123456', 'password' => PASSWORD]);
    Auth::forgetGuards(); // registration signs its owner in

    return $owner;
}

function viewerOf(User $owner): User
{
    return app(TenantContext::class)->run((int) $owner->tenant_id,
        fn () => User::factory()->role('viewer')->create(['email' => 'viewer@nour.test']));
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

/** The trial ended yesterday and the hourly job ran. */
function expire(User $owner): void
{
    Carbon::setTestNow('2026-06-30 10:00:00');
    app(SubscriptionService::class)->expireDue();
    expect(DB::table('subscriptions')->where('tenant_id', $owner->tenant_id)->where('is_current', true)->value('status'))->toBe('expired');
}

/** @param  TestResponse<Response>  $response */
function refused(TestResponse $response): void
{
    $response->assertStatus(423)->assertExactJson([
        'message' => 'انتهى الاشتراك أو أُوقف: الشركة للقراءة فقط حتى التجديد', 'code' => 'company_read_only']);
}

/** Three writes of three abilities: a branch, a setting, a user. None is written. */
function writesAreRefused(User $user): void
{
    $branches = DB::table('branches')->count();
    $users = DB::table('users')->count();
    refused(send($user, 'POST', '/api/v1/branches', ['code' => 'NBL', 'name' => 'فرع نابلس']));
    refused(send($user, 'PUT', '/api/v1/settings', ['company_phone' => '022222222']));
    refused(send($user, 'POST', '/api/v1/users', ['name' => 'لينا', 'email' => 'lina@nour.test', 'role_key' => 'accountant']));
    expect(DB::table('branches')->count())->toBe($branches)->and(DB::table('users')->count())->toBe($users);
}

it('V-33 makes an expired company read-only', function () {
    $owner = owner();
    $viewer = viewerOf($owner);
    send($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'فرع رام الله'])->assertCreated();

    expire($owner);

    writesAreRefused($owner);
    // Before any ability check: the viewer, who may write none of them, gets 423 too, not 403.
    writesAreRefused($viewer);
    send($owner, 'GET', '/api/v1/me')->assertOk()->assertJsonPath('data.read_only', true);
});

it('V-33 a suspended company is read-only', function () {
    $owner = owner();
    app(SubscriptionService::class)->suspend(Tenant::findOrFail($owner->tenant_id), 'لم يُدفع');

    writesAreRefused($owner);
    // The trial's days are not shown for a suspended trial.
    send($owner, 'GET', '/api/v1/me')->assertOk()->assertJsonPath('data.read_only', true)
        ->assertJsonPath('data.subscription', ['status' => 'suspended', 'trial_ends_at' => '2026-06-29T21:00:00Z',
            'current_period_ends_at' => null, 'trial_days_left' => null]);
});

it('a trial past its end is read-only before the job runs', function () {
    $owner = owner();

    Carbon::setTestNow('2026-06-29 20:59:59'); // the last second of 29/06 in Hebron
    send($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'فرع رام الله'])->assertCreated();

    Carbon::setTestNow('2026-06-29 22:00:00'); // an hour into 30/06, the job not yet run
    expect(Subscription::forPlatform()->where('tenant_id', $owner->tenant_id)->where('is_current', true)->value('status')->value)->toBe('trial');
    writesAreRefused($owner);
});

it('reads, sign-out, the verification resend and the subscription routes pass', function () {
    // The subscription page and the renewal request are PK-10-P3-04's; stand-ins at their paths, in the
    // /api/v1 group, show that the middleware lets them through.
    Route::middleware('api')->prefix('api/v1')->middleware(PublicRoutes::GROUP)->group(function () {
        Route::get('subscription', fn () => new JsonResource(['page' => true]));
        Route::post('subscription/renewal-request', fn () => new JsonResource(['sent' => true]));
    });
    $owner = owner();
    expire($owner);

    send($owner, 'GET', '/api/v1/branches')->assertOk();
    send($owner, 'GET', '/api/v1/settings')->assertOk();
    send($owner, 'GET', '/api/v1/users')->assertOk();
    send($owner, 'GET', '/api/v1/me')->assertOk();
    send($owner, 'GET', '/api/v1/subscription')->assertOk()->assertExactJson(['data' => ['page' => true]]);
    send($owner, 'POST', '/api/v1/subscription/renewal-request')->assertOk()->assertExactJson(['data' => ['sent' => true]]);
    send($owner, 'POST', '/api/v1/email/verification-notification')->assertOk()->assertExactJson(['data' => ['sent' => true]]);
    send($owner, 'POST', '/api/v1/logout')->assertOk()->assertExactJson(['data' => ['signed_out' => true]]);
});

it("V-33 an expired company's user changes the password, two-factor and sessions", function () {
    $owner = owner();
    expire($owner);

    send($owner, 'PUT', '/api/v1/me/password', ['current_password' => PASSWORD,
        'password' => 'Nour-Trade-2027!', 'password_confirmation' => 'Nour-Trade-2027!'])->assertOk();
    expect(Hash::check('Nour-Trade-2027!', (string) DB::table('users')->where('id', $owner->id)->value('password')))->toBeTrue();

    send($owner, 'POST', '/api/v1/me/two-factor', ['current_password' => 'Nour-Trade-2027!'])->assertOk()
        ->assertJsonStructure(['data' => ['qr_svg', 'setup_key']]);
    send($owner, 'DELETE', '/api/v1/me/sessions')->assertOk();
});

it("V-33 an expired company's user cannot change the profile", function () {
    $owner = owner();
    expire($owner);

    refused(send($owner, 'PUT', '/api/v1/me', ['name' => 'سامي الخليلي', 'phone' => '0599123456']));
    expect(DB::table('users')->where('id', $owner->id)->value('name'))->toBe('سامي خليل');
});

it('me answers read_only and trial_days_left', function () {
    $owner = owner();

    send($owner, 'GET', '/api/v1/me')->assertOk()
        ->assertJsonPath('data.subscription', ['status' => 'trial', 'trial_ends_at' => '2026-06-29T21:00:00Z',
            'current_period_ends_at' => null, 'trial_days_left' => 14])
        ->assertJsonPath('data.read_only', false);

    Carbon::setTestNow('2026-06-29 20:00:00'); // 23:00 on the last covered day
    send($owner, 'GET', '/api/v1/me')->assertJsonPath('data.subscription.trial_days_left', 0)->assertJsonPath('data.read_only', false);

    Carbon::setTestNow('2026-06-29 21:00:00'); // midnight: the trial is over, the job not yet run
    send($owner, 'GET', '/api/v1/me')->assertJsonPath('data.subscription.status', 'trial')
        ->assertJsonPath('data.subscription.trial_days_left', 0)->assertJsonPath('data.read_only', true);

    // A paid period: no trial days, its end, writable again.
    app(SubscriptionService::class)->recordPaidPeriod(Tenant::findOrFail($owner->tenant_id), ['plan_id' => DB::table('plans')->where('code', 'starter')->value('id'),
        'billing_cycle' => 'yearly', 'current_period_ends_at' => '2027-06-29']);
    send($owner, 'GET', '/api/v1/me')->assertOk()
        ->assertJsonPath('data.subscription', ['status' => 'active', 'trial_ends_at' => null,
            'current_period_ends_at' => '2027-06-29T21:00:00Z', 'trial_days_left' => null])
        ->assertJsonPath('data.read_only', false);
    send($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'فرع رام الله'])->assertCreated();
});

it('paidThrough lets a test write past the trial (decision 96)', function () {
    $owner = owner();
    Subscriptions::paidThrough(Tenant::findOrFail($owner->tenant_id), '2027-06-14');

    Carbon::setTestNow('2026-12-01 10:00:00');
    send($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'فرع رام الله'])->assertCreated();
    send($owner, 'GET', '/api/v1/me')->assertJsonPath('data.subscription', ['status' => 'active', 'trial_ends_at' => null,
        'current_period_ends_at' => '2027-06-14T21:00:00Z', 'trial_days_left' => null]);
});
