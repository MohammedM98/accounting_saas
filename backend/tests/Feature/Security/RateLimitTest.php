<?php

namespace Tests\Feature\Security\RateLimit;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TestRoutes;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travel;
use function Pest\Laravel\withServerVariables;

/*
| SB-05: the named limiters of App\Providers\RateLimitServiceProvider. PK-01-P3-01 builds the api
| limiter (120 a minute per user), PK-01-P3-02 registration (5 an hour per IP), PK-01-P3-03 sign-in
| (5 a minute per email and IP) and verification (3 per 15 minutes per user); PK-02-P3-03 the
| password reset (3 per 15 minutes per email; the reset tries under their own key of route, email and IP);
| PK-02-P3-04 the two-factor code (5 a minute per user, the IP with no pending user; decision 49).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    TestRoutes::company();
});
afterEach(fn () => app(TenantContext::class)->clear());

/**
 * @param  TestResponse<Response>  $response
 * @return TestResponse<Response>
 */
function tooMany(TestResponse $response): TestResponse
{
    return $response->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertHeader('Retry-After');
}

it('SB-05 limits sign-in, registration, verification, reset, two-factor and API calls', function () {
    $tenant = Tenant::factory()->create();
    [$sami, $lina, $omar, $nour] = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->count(4)->create()->all());

    // Sign-in: 5 a minute per email and IP, whatever the case of the email and whether it is known
    // (an unknown email, so the lockout of SB-07 does not answer first).
    $login = fn (string $email, string $ip = '10.0.0.1') => withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/v1/login', ['email' => $email, 'password' => 'wrong-password']);
    for ($i = 0; $i < 5; $i++) {
        $login('ghost@alamal.ps')->assertStatus(422);
    }
    tooMany($login('Ghost@AlAmal.PS'));
    $login('other@alamal.ps')->assertStatus(422);              // another email from the same IP
    $login('ghost@alamal.ps', '10.0.0.2')->assertStatus(422);  // the same email from another IP

    // Registration: 5 an hour per IP, every attempt counted (RegistrationTest has the successful ones).
    $register = fn () => withServerVariables(['REMOTE_ADDR' => '10.0.0.3'])->postJson('/api/v1/register');
    for ($i = 0; $i < 5; $i++) {
        $register()->assertStatus(422);
    }
    tooMany($register());

    // Every /api/v1 call: 120 a minute per user.
    for ($i = 0; $i < 120; $i++) {
        actingAs($sami, 'web')->getJson('/api/v1/test/context')->assertOk();
    }
    tooMany(actingAs($sami, 'web')->getJson('/api/v1/test/context'));
    Auth::forgetGuards();
    actingAs($lina, 'web')->getJson('/api/v1/test/context')->assertOk();

    // The verification email: 3 resends per 15 minutes per user.
    for ($i = 0; $i < 3; $i++) {
        actingAs($lina, 'web')->postJson('/api/v1/email/verification-notification')->assertOk();
    }
    tooMany(actingAs($lina, 'web')->postJson('/api/v1/email/verification-notification'));
    Auth::forgetGuards();
    actingAs($omar, 'web')->postJson('/api/v1/email/verification-notification')->assertOk();

    // The reset link: 3 per 15 minutes per email, whatever the IP and the case; the reset tries count
    // apart (route, email and IP), so they neither use up the link requests nor a stranger the owner's tries.
    $forgot = fn (string $email, string $ip = '10.0.0.6') => withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/v1/forgot-password', ['email' => $email]);
    $reset = fn (string $ip = '10.0.0.6') => withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/v1/reset-password', ['email' => 'nour@alamal.ps', 'token' => str_repeat('a', 64)]);
    for ($i = 0; $i < 3; $i++) {
        $reset()->assertStatus(422);
    }
    tooMany($reset());
    $reset('10.0.0.7')->assertStatus(422);
    for ($i = 0; $i < 3; $i++) {
        $forgot('nour@alamal.ps', "10.0.1.{$i}")->assertOk();
    }
    tooMany($forgot('Nour@AlAmal.PS'));
    $forgot('other@alamal.ps')->assertOk();
    // An "email" shaped like the reset key does not count against that key: the owner's reset tries stay.
    for ($i = 0; $i < 3; $i++) {
        withServerVariables(['REMOTE_ADDR' => '10.0.0.8'])->postJson('/api/v1/forgot-password', ['email' => 'reset|nour@alamal.ps|10.0.0.9']);
    }
    $reset('10.0.0.9')->assertStatus(422);

    // The two-factor code: 5 a minute per user on the confirm route (TwoFactorTest walks the challenge
    // across sessions); a challenge with no pending user counts by IP.
    Auth::forgetGuards();
    $confirm = fn (User $user) => actingAs($user, 'web')->postJson('/api/v1/me/two-factor/confirm', ['code' => '000000']);
    for ($i = 0; $i < 5; $i++) {
        $confirm($nour)->assertStatus(422);
        Auth::forgetGuards();
    }
    tooMany($confirm($nour));
    Auth::forgetGuards();
    $confirm($omar)->assertStatus(422);
    Auth::forgetGuards();
    $challenge = fn (string $ip = '10.0.0.10') => withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/v1/two-factor-challenge', ['code' => '000000']);
    for ($i = 0; $i < 5; $i++) {
        $challenge()->assertUnauthorized();
    }
    tooMany($challenge());
    $challenge('10.0.0.11')->assertUnauthorized();

    // Each window ends: a minute for sign-in and the API, 15 minutes for verification and reset, an hour for registration.
    travel(61)->seconds();
    $login('ghost@alamal.ps')->assertStatus(422);
    Auth::forgetGuards();
    actingAs($sami, 'web')->getJson('/api/v1/test/context')->assertOk();
    Auth::forgetGuards();
    tooMany(actingAs($lina, 'web')->postJson('/api/v1/email/verification-notification'));
    travel(15)->minutes();
    actingAs($lina, 'web')->postJson('/api/v1/email/verification-notification')->assertOk();
    $forgot('nour@alamal.ps')->assertOk();
    $reset()->assertStatus(422);
    tooMany($register());
    travel(45)->minutes();
    $register()->assertStatus(422);
});

/** The routes that send mail or check a secret, each with its own limiter on top of api (SB-05, Check). */
const OWN_LIMITER = [
    'POST /api/v1/register' => 'register',
    'POST /api/v1/login' => 'login',
    'POST /api/v1/email/verification-notification' => 'verification',
    'POST /api/v1/forgot-password' => 'forgot-password',
    'POST /api/v1/reset-password' => 'forgot-password',
    'POST /api/v1/two-factor-challenge' => 'two-factor',
    'POST /api/v1/me/two-factor/confirm' => 'two-factor',
    'GET /api/v1/accounts/export' => 'pdf-export',
    'GET /api/v1/journal-entries/{journalEntry}/export' => 'pdf-export',
    'GET /api/v1/reports/general-ledger/export' => 'pdf-export',
    'GET /api/v1/invoices/print' => 'pdf-export',
    'GET /api/v1/invoices/{invoice}/export' => 'pdf-export',
    'POST /api/v1/subscription/renewal-request' => 'renewal',
];

/**
 * Every route and the limiters it runs under, but the health check: /up starts no session, reads
 * nothing and writes nothing, and the stack's health checks call it.
 *
 * @return array<string, list<string>>
 */
function limitersOfEveryRoute(): array
{
    $limiters = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $name = $method.' /'.ltrim($route->uri(), '/');
            if ($name !== 'GET /up' && ! str_starts_with($route->uri(), 'api/v1/test/')) {
                $limiters[$name] = array_values(array_map(fn (string $m) => substr($m, strlen('throttle:')),
                    array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'throttle:'))));
            }
        }
    }
    ksort($limiters);

    return $limiters;
}

it('SB-05 every route but the health check is under the api limiter, and the routes that send mail or check a secret under their own', function () {
    $limiters = limitersOfEveryRoute();

    expect(array_keys($limiters))->toContain('GET /sanctum/csrf-cookie', ...array_keys(OWN_LIMITER));
    foreach ($limiters as $name => $names) {
        expect($names)->toBe(isset(OWN_LIMITER[$name]) ? ['api', OWN_LIMITER[$name]] : ['api'], $name);
    }
});

it('SB-05 the CSRF cookie, which starts a session, is limited to 120 a minute', function () {
    for ($i = 0; $i < 120; $i++) {
        withServerVariables(['REMOTE_ADDR' => '10.0.0.4'])->getJson('/sanctum/csrf-cookie')->assertNoContent();
    }
    tooMany(withServerVariables(['REMOTE_ADDR' => '10.0.0.4'])->getJson('/sanctum/csrf-cookie'));
    withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])->getJson('/sanctum/csrf-cookie')->assertNoContent();
});
