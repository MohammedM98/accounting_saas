<?php

namespace Tests\Feature\Core\TwoFactor;

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\CompanyRoles;
use App\Modules\Core\Services\TwoFactorService;
use App\Support\TenantContext;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiRoutes;
use Tests\Support\Browser;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\json;
use function Pest\Laravel\travel;
use function Pest\Laravel\withoutMiddleware;

/*
| Two-factor (S1-05, S1-07 part 8; docs/packages/PK-02.md PK-02-P3-04). The user turns it on with
| an authenticator app (POST /api/v1/me/two-factor, then …/confirm), gets eight single-use recovery
| codes, makes new ones and turns it off with the current password. With it on, the right password
| keeps a pending sign-in for 5 minutes and POST /api/v1/two-factor-challenge signs in with a code
| or a recovery code. A wrong code is a failed sign-in (SB-07, decisions 49 and 53) and counts per
| user on the two-factor limiter (SB-05). Each test runs at 09:00:10, ten seconds into a 30-second step.
*/

uses(RefreshDatabase::class);

const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

const RECOVERY = ['k3v9q-7xw2m', 'p8d4r-2nf6t', 'h5j7b-9cy3w', 'z2m8x-4qk6v', 'r7t3n-5wp9d', 'c4f6h-8bj2x', 'w9q5k-3mz7r', 'n6x2p-7tv4c'];

beforeEach(function () {
    Carbon::setTestNow('2026-12-03 09:00:10');
    config(['session.driver' => 'database']);
    app()['env'] = 'local'; // Laravel skips CSRF under tests; the Browser sends the XSRF token as the frontend does
});
afterEach(function () {
    app()['env'] = 'testing';
    app(TenantContext::class)->clear();
});

/** A user of a new company with the password "password", two-factor on with SECRET and RECOVERY unless asked otherwise. */
function ahmad(bool $twoFactor = true, string $email = 'ahmad@alamal.ps'): User
{
    $tenant = Tenant::factory()->create(['name' => 'شركة الأمل للتجارة']);
    $user = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create(['email' => $email]));
    if ($twoFactor) {
        app(TenantContext::class)->run($tenant->id, fn () => $user->forceFill(['two_factor_secret' => SECRET,
            'two_factor_recovery_codes' => json_encode(RECOVERY), 'two_factor_confirmed_at' => now()->subDay()])->save());
    }

    return stored($user);
}

function stored(User $user): User
{
    return User::forSignIn()->findOrFail($user->id);
}

/** Turns the company setting require_two_factor of $user's company on. */
function requireTwoFactor(User $user): void
{
    setRequireTwoFactor($user, true);
}

function setRequireTwoFactor(User $user, bool $on): void
{
    app(TenantContext::class)->run((int) $user->tenant_id,
        fn () => TenantSetting::query()->updateOrCreate(['key' => 'require_two_factor'], ['value' => $on]));
}

/** The code the authenticator app shows $secondsAgo seconds ago. */
function codeAt(int $secondsAgo = 0, string $secret = SECRET): string
{
    return app(Google2FA::class)->oathTotp($secret, intdiv(now()->subSeconds($secondsAgo)->getTimestamp(), 30));
}

/** @return list<string> the recovery codes left, decrypted */
function codesLeft(User $user): array
{
    return json_decode((string) stored($user)->two_factor_recovery_codes, true);
}

/** A browser on the frontend, with its CSRF cookie. */
function browser(): Browser
{
    $browser = new Browser(Browser::frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();

    return $browser;
}

/** A browser on the frontend that sent the right password of $user: two-factor is asked for. */
function signIn(User $user, bool $remember = false): Browser
{
    $browser = browser();
    $browser->send('POST', '/api/v1/login', ['email' => $user->email, 'password' => 'password', 'remember' => $remember])
        ->assertOk()->assertExactJson(['data' => ['two_factor' => true]]);

    return $browser;
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function challenge(Browser $browser, array $body): TestResponse
{
    return $browser->send('POST', '/api/v1/two-factor-challenge', $body);
}

/**
 * @param  TestResponse<Response>  $response
 */
function invalidCode(TestResponse $response, string $field = 'code'): void
{
    $response->assertStatus(422)->assertJsonPath('code', 'two_factor_invalid')
        ->assertJsonPath("errors.{$field}.0", __('errors.two_factor_invalid', [], 'ar'));
}

// S1-05 and PK-02 section 2: the sign-in challenge.

it('Given two-factor on, when the user signs in with the right password, then the answer is two_factor: true and GET /api/v1/me answers 401 until the challenge succeeds', function () {
    $ahmad = ahmad();
    $browser = browser();
    $before = $browser->cookies[config('session.cookie')];

    $browser->send('POST', '/api/v1/login', ['email' => 'ahmad@alamal.ps', 'password' => 'password'])
        ->assertOk()->assertExactJson(['data' => ['two_factor' => true]]);
    $pending = $browser->cookies[config('session.cookie')];

    expect($pending)->not->toBe($before)->and(stored($ahmad)->last_login_at)->toBeNull();
    $browser->send('GET', '/api/v1/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');

    challenge($browser, ['code' => codeAt()])->assertOk()->assertExactJson(['data' => ['signed_in' => true]]);

    expect($browser->cookies[config('session.cookie')])->not->toBe($pending)
        ->and(stored($ahmad)->last_login_at?->toDateTimeString())->toBe('2026-12-03 09:00:10');
    $browser->send('GET', '/api/v1/me')->assertOk()->assertJsonPath('data.user.id', $ahmad->id)
        ->assertJsonPath('data.user.two_factor_enabled', true);
    // The pending sign-in is spent: the same session cannot challenge again.
    challenge($browser, ['code' => codeAt()])->assertUnauthorized();
});

it('after 5 minutes, or after the password was reset in the meantime, the right code is refused with 401 unauthenticated', function () {
    $ahmad = ahmad();
    $late = signIn($ahmad);
    $reset = signIn($ahmad);

    travel(301)->seconds();
    challenge($late, ['code' => codeAt()])->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    challenge($late, ['code' => codeAt()])->assertUnauthorized(); // and the pending sign-in is gone

    $fresh = signIn($ahmad);
    User::forSignIn()->whereKey($ahmad->id)->update(['password' => Hash::make('New-Pass-2026')]);
    challenge($fresh, ['code' => codeAt()])->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    challenge($reset, ['code' => codeAt()])->assertUnauthorized();
    $reset->send('GET', '/api/v1/me')->assertUnauthorized();
});

it('refuses the challenge with 401 for a user switched off or whose two-factor was reset since, and with 403 company_blocked for a suspended company', function () {
    $ahmad = ahmad();
    $off = signIn($ahmad);
    $reset = signIn($ahmad);
    $blocked = signIn($ahmad);

    User::forSignIn()->whereKey($ahmad->id)->update(['is_active' => false]);
    challenge($off, ['code' => codeAt()])->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    User::forSignIn()->whereKey($ahmad->id)->update(['is_active' => true, 'two_factor_confirmed_at' => null]);
    challenge($reset, ['code' => codeAt()])->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    User::forSignIn()->whereKey($ahmad->id)->update(['two_factor_confirmed_at' => now()]);
    Tenant::query()->whereKey($ahmad->tenant_id)->update(['status' => TenantStatus::Suspended->value]);
    challenge($blocked, ['code' => codeAt()])->assertForbidden()->assertJsonPath('code', 'company_blocked');

    expect(stored($ahmad)->last_login_at)->toBeNull();
});

it('Given a correct code, when the user submits, then they reach their home page and one login audit row is written', function () {
    $ahmad = ahmad();
    $remembered = signIn($ahmad, remember: true);
    $once = signIn($ahmad);

    $kept = challenge($remembered, ['code' => codeAt()])->assertOk();
    $remembered->send('GET', '/api/v1/me')->assertOk();
    travel(31)->seconds();
    $notKept = challenge($once, ['code' => codeAt()])->assertOk();

    // The remember choice of the password step is kept: only that browser gets a remember-me cookie.
    $recaller = fn (TestResponse $response) => array_values(array_map(fn ($cookie) => $cookie->isCleared(),
        array_filter($response->headers->getCookies(), fn ($cookie) => str_starts_with($cookie->getName(), 'remember_web_'))));
    expect($recaller($kept))->toBe([false])->and($recaller($notKept))->toBe([true]);
    unset($remembered->cookies[config('session.cookie')]); // the session ends; the cookie signs the user back in
    $remembered->send('GET', '/api/v1/me')->assertOk()->assertJsonPath('data.user.id', $ahmad->id);
});

it('writes the login audit row of a correct code', function () {
    $ahmad = ahmad();
    $browser = signIn($ahmad);
    expect(DB::table('audit_logs')->where('event', 'login')->count())->toBe(0); // the password alone signs nobody in

    challenge($browser, ['code' => codeAt()])->assertOk();

    $login = DB::table('audit_logs')->where('event', 'login')->sole(); // exactly one
    expect($login->user_id)->toBe($ahmad->id)->and($login->ip_address)->toBe('127.0.0.1');
});

it('Given a wrong code, when the user submits, then it is refused with two_factor_invalid and the field is cleared', function () {
    $ahmad = ahmad();
    $browser = signIn($ahmad);

    invalidCode(challenge($browser, ['code' => '000000']));
    invalidCode(challenge($browser, ['code' => 'not-a-code']));
    invalidCode(challenge($browser, ['recovery_code' => 'aaaaa-bbbbb']), 'recovery_code');

    expect(stored($ahmad)->failed_login_count)->toBe(3);
    $browser->send('GET', '/api/v1/me')->assertUnauthorized();
    // The pending sign-in stays: the right code still signs in, and resets the count.
    challenge($browser, ['code' => codeAt()])->assertOk();
    expect(stored($ahmad)->failed_login_count)->toBe(0);
});

it('Given five wrong codes in a minute, when a sixth is sent, then it is refused with too_many_attempts', function () {
    $ahmad = ahmad();
    $browser = signIn($ahmad);

    for ($i = 0; $i < 5; $i++) {
        invalidCode(challenge($browser, ['code' => '000000']));
    }
    challenge($browser, ['code' => codeAt()])->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertHeader('Retry-After');

    // The five wrong codes locked the account as five wrong passwords do (SB-07, decision 49).
    expect(stored($ahmad)->locked_until?->toDateTimeString())->toBe('2026-12-03 09:15:10');
    travel(61)->seconds();
    challenge($browser, ['code' => codeAt()])->assertStatus(429)->assertJsonPath('code', 'account_locked');
});

it('SB-05 five wrong codes from five sessions block the sixth', function () {
    $ahmad = ahmad();
    User::forSignIn()->whereKey($ahmad->id)->update(['failed_login_count' => 0]);
    $browsers = [];

    for ($i = 0; $i < 5; $i++) {
        $browsers[$i] = signIn($ahmad);
        // The right password leaves the count to the challenge (decision 53): it is not reset between sign-ins.
        expect(stored($ahmad)->failed_login_count)->toBe($i);
        invalidCode(challenge($browsers[$i], ['code' => '000000']));
    }

    challenge($browsers[0], ['code' => codeAt()])->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
    expect(stored($ahmad)->locked_until?->toDateTimeString())->toBe('2026-12-03 09:15:10');
    // Locked: once the sign-in limiter's minute is over, the right password is refused too, so no sixth session.
    travel(61)->seconds();
    browser()->send('POST', '/api/v1/login', ['email' => 'ahmad@alamal.ps', 'password' => 'password'])
        ->assertStatus(429)->assertJsonPath('code', 'account_locked');
});

it('the right password does not reset the failure count when two-factor is on; the right code does (decision 53)', function () {
    $ahmad = ahmad();
    User::forSignIn()->whereKey($ahmad->id)->update(['failed_login_count' => 3]);
    $browser = signIn($ahmad);

    expect(stored($ahmad)->failed_login_count)->toBe(3);
    challenge($browser, ['code' => codeAt()])->assertOk();
    expect(stored($ahmad)->failed_login_count)->toBe(0);

    // Without two-factor the right password still resets it (PK-01).
    $lina = ahmad(twoFactor: false, email: 'lina@alamal.ps');
    User::forSignIn()->whereKey($lina->id)->update(['failed_login_count' => 3]);
    browser()->send('POST', '/api/v1/login', ['email' => 'lina@alamal.ps', 'password' => 'password'])
        ->assertOk()->assertExactJson(['data' => ['two_factor' => false]]);
    expect(stored($lina)->failed_login_count)->toBe(0);
});

it('Given no pending sign-in, when the user opens /two-factor, then they are sent to S1-01', function () {
    $ahmad = ahmad();
    $browser = browser();

    challenge($browser, ['code' => codeAt()])->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    // A signed-in session has no pending sign-in either.
    $signedIn = signIn($ahmad);
    challenge($signedIn, ['code' => codeAt()])->assertOk();
    travel(31)->seconds();
    challenge($signedIn, ['code' => codeAt()])->assertUnauthorized();
});

it('asks for a code or a recovery code', function () {
    $browser = signIn(ahmad());

    challenge($browser, [])->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['code']]);
    challenge($browser, ['code' => ['123456']])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
});

it('Given a recovery code already used, when it is sent again, then it is refused with two_factor_invalid', function () {
    $ahmad = ahmad();

    challenge(signIn($ahmad), ['recovery_code' => ' '.strtoupper(RECOVERY[2]).' '])->assertOk();
    expect(codesLeft($ahmad))->toBe(array_values(array_diff(RECOVERY, [RECOVERY[2]])));

    invalidCode(challenge(signIn($ahmad), ['recovery_code' => RECOVERY[2]]), 'recovery_code');
    expect(codesLeft($ahmad))->toHaveCount(7);
});

it('a code from 30 seconds ago is accepted and one from 90 seconds ago is not', function () {
    $browser = signIn(ahmad());

    invalidCode(challenge($browser, ['code' => codeAt(90)]));
    invalidCode(challenge($browser, ['code' => codeAt(-60)]));
    challenge($browser, ['code' => codeAt(30)])->assertOk();
});

it('a code is accepted once', function () {
    $ahmad = ahmad();
    $code = codeAt();

    challenge(signIn($ahmad), ['code' => $code])->assertOk();
    invalidCode(challenge(signIn($ahmad), ['code' => $code]));
    travel(30)->seconds(); // still inside its window, and still spent
    invalidCode(challenge(signIn($ahmad), ['code' => $code]));

    // Two requests at the same moment: both have checked the code before either marks it. The
    // store lets the other request mark it between this one's check and its own mark.
    $ahmad = stored($ahmad);
    $twoFactor = app(TwoFactorService::class);
    $racing = new class extends ArrayStore
    {
        public ?\Closure $between = null;

        /** Atomic, as Redis's SET NX is: nothing runs between the check and the write. */
        public function add(string $key, mixed $value, int $seconds): bool
        {
            $this->runOther();

            return $this->get($key) === null && parent::put($key, $value, $seconds);
        }

        public function put($key, $value, $seconds)
        {
            $this->runOther();

            return parent::put($key, $value, $seconds);
        }

        private function runOther(): void
        {
            [$other, $this->between] = [$this->between, null];
            $other && $other();
        }
    };
    Cache::extend('racing', fn () => Cache::repository($racing));
    config(['cache.stores.racing' => ['driver' => 'racing'], 'cache.default' => 'racing']);
    Cache::forgetDriver('racing');
    travel(30)->seconds();
    $next = codeAt();
    $results = [];
    $racing->between = function () use (&$results, $twoFactor, $ahmad, $next) {
        $results[] = $twoFactor->verify($ahmad, $next, null);
    };
    $results[] = $twoFactor->verify($ahmad, $next, null);

    expect($results)->toBe([true, false]);
});

it('checks and removes a recovery code under the user\'s row lock', function () {
    $ahmad = ahmad();
    DB::enableQueryLog();

    DB::transaction(fn () => expect(app(TwoFactorService::class)->verify($ahmad, null, RECOVERY[0]))->toBeTrue());

    $locks = array_filter(DB::getQueryLog(), fn (array $query) => preg_match('/from `users` where `users`.`id` = \? .*for update$/', $query['query']) === 1);
    expect($locks)->not->toBe([])->and(codesLeft($ahmad))->toHaveCount(7);
});

// S1-07 part 8: turning two-factor on, new recovery codes and turning it off.

it('POST /api/v1/me/two-factor answers the QR code and the setup key; a new unconfirmed secret replaces an earlier one', function () {
    $ahmad = ahmad(twoFactor: false);

    $first = actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk();
    $second = actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk();

    expect(array_keys($second->json('data')))->toBe(['qr_svg', 'setup_key'])
        ->and($second->json('data.setup_key'))->toMatch('/^[A-Z2-7]{32}$/')
        ->and($second->json('data.setup_key'))->not->toBe($first->json('data.setup_key'))
        ->and($second->json('data.qr_svg'))->toContain('<svg')
        ->and(stored($ahmad)->two_factor_secret)->toBe($second->json('data.setup_key'))
        ->and(stored($ahmad)->two_factor_confirmed_at)->toBeNull()
        ->and(stored($ahmad)->two_factor_recovery_codes)->toBeNull();
    invalidCode(actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor/confirm', ['code' => codeAt(0, $first->json('data.setup_key'))]));
    actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor/confirm', ['code' => codeAt(0, $second->json('data.setup_key'))])->assertOk();
});

it('Given the user turns two-factor on and types a wrong code, when they confirm, then it is refused with two_factor_invalid and two_factor_confirmed_at stays empty', function () {
    $ahmad = ahmad(twoFactor: false);
    invalidCode(actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor/confirm', ['code' => codeAt()])); // nothing started

    actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk();
    invalidCode(actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor/confirm', ['code' => '000000']));

    expect(stored($ahmad)->two_factor_confirmed_at)->toBeNull()
        ->and(stored($ahmad)->failed_login_count)->toBe(0); // signed in: not a failed sign-in
    actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor/confirm', [])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
});

it('confirming turns two-factor on and answers eight recovery codes, once', function () {
    $ahmad = ahmad(twoFactor: false);
    $key = actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor', ['current_password' => 'password'])->json('data.setup_key');

    $codes = actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor/confirm', ['code' => codeAt(0, $key)])
        ->assertOk()->json('data.recovery_codes');

    expect(array_keys(actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor/recovery-codes', ['current_password' => 'password'])->json('data')))
        ->toBe(['recovery_codes'])
        ->and($codes)->toHaveCount(8)->and(array_unique($codes))->toHaveCount(8)
        ->and(stored($ahmad)->two_factor_confirmed_at?->toDateTimeString())->toBe('2026-12-03 09:00:10');
    foreach ($codes as $code) {
        expect($code)->toMatch('/^[a-z0-9]{5}-[a-z0-9]{5}$/');
    }
});

it('Given two-factor was confirmed, when the user reloads the tab, then the recovery codes are not shown again; only "إنشاء رموز استرداد جديدة" is', function () {
    $ahmad = ahmad();

    $me = actingAs($ahmad, 'web')->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.user.two_factor_enabled', true);

    foreach ([...RECOVERY, SECRET] as $secret) {
        expect($me->getContent())->not->toContain($secret);
    }
    // While on, setting up again and confirming again are refused: only new codes or turning off.
    actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor', ['current_password' => 'password'])->assertStatus(409)->assertJsonPath('code', 'state_conflict');
    actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor/confirm', ['code' => codeAt()])->assertStatus(409)->assertJsonPath('code', 'state_conflict');
    expect(stored($ahmad)->two_factor_secret)->toBe(SECRET)->and(codesLeft($ahmad))->toBe(RECOVERY);
});

it('Given a company with require_two_factor on, when the user looks for "إيقاف التحقق الثنائي", then it is not shown, and a direct DELETE /api/v1/me/two-factor is refused with forbidden', function () {
    $ahmad = ahmad();
    requireTwoFactor($ahmad);

    // The tab hides the button on this answer (S1-07); the server refuses the call itself.
    actingAs($ahmad, 'web')->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.require_two_factor', true);
    actingAs($ahmad, 'web')->deleteJson('/api/v1/me/two-factor', ['current_password' => 'password'])
        ->assertForbidden()->assertJsonPath('code', 'forbidden');
    expect(stored($ahmad)->two_factor_confirmed_at)->not->toBeNull();
});

it('turning two-factor off is forbidden when the company requires it, before the password is checked', function () {
    $ahmad = ahmad();
    requireTwoFactor($ahmad);
    $logs = DB::table('audit_logs')->count();

    foreach (['password', 'wrong-password', null] as $password) {
        actingAs($ahmad, 'web')->deleteJson('/api/v1/me/two-factor', ['current_password' => $password])
            ->assertForbidden()->assertJsonPath('code', 'forbidden')->assertJsonMissingPath('errors');
    }

    // No failed sign-in counted (decision 54), nothing logged, two-factor still on.
    expect(stored($ahmad)->failed_login_count)->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe($logs)
        ->and(stored($ahmad)->two_factor_secret)->toBe(SECRET)
        ->and(stored($ahmad)->two_factor_confirmed_at)->not->toBeNull();

    // Without the requirement, the same call turns it off.
    setRequireTwoFactor($ahmad, false);
    actingAs($ahmad, 'web')->deleteJson('/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk();
});

it('SB-07 refuses every company route to a user without two-factor when the company requires it', function () {
    expect(config('two_factor_exempt'))->toBe(['POST /api/v1/logout', 'GET /api/v1/me', 'POST /api/v1/me/two-factor', 'POST /api/v1/me/two-factor/confirm']);

    withoutMiddleware(ThrottleRequests::class); // one user calls every route
    $lina = ahmad(twoFactor: false, email: 'lina@alamal.ps');
    requireTwoFactor($lina);
    $failures = [];
    foreach (ApiRoutes::walked() as $name => [$method, $route]) {
        $uri = preg_replace('/\{[^}]+\}/', '1', $route->uri());
        $response = actingAs($lina, 'web')->json($method, "/{$uri}");
        $refused = $response->status() === 403 && $response->json('code') === 'two_factor_required';
        $exempt = in_array($name, config('two_factor_exempt'), true);
        if ($refused === $exempt) {
            $failures[] = "{$name} answered {$response->status()} {$response->json('code')}";
        }
        if ($refused) {
            expect($response->json('message'))->toBe(__('errors.two_factor_required', [], 'ar'));
        }
    }

    expect($failures)->toBe([]);
    // The same user in a company that does not require it is let through.
    setRequireTwoFactor($lina, false);
    actingAs($lina, 'web')->getJson('/api/v1/me/sessions')->assertOk();
});

it('a user who confirms two-factor is let through at once', function () {
    $tenant = Tenant::factory()->create();
    app(CompanyRoles::class)->seed($tenant);
    [$owner, $accountant] = app(TenantContext::class)->run($tenant->id, fn () => [
        User::factory()->role('owner')->create(['email' => 'owner@alamal.ps']),
        User::factory()->role('accountant')->create(['email' => 'accountant@alamal.ps'])]);
    requireTwoFactor($owner);

    actingAs($accountant, 'web')->getJson('/api/v1/branches')->assertForbidden()->assertJsonPath('code', 'two_factor_required');
    actingAs($accountant, 'web')->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.require_two_factor', true)->assertJsonPath('data.user.two_factor_enabled', false);
    actingAs($accountant, 'web')->call('HEAD', '/api/v1/me')->assertOk(); // HEAD is the GET route's
    $key = actingAs($accountant, 'web')->postJson('/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk()->json('data.setup_key');
    actingAs($accountant, 'web')->getJson('/api/v1/branches')->assertForbidden()->assertJsonPath('code', 'two_factor_required'); // not yet confirmed
    actingAs($accountant, 'web')->postJson('/api/v1/me/two-factor/confirm', ['code' => codeAt(0, $key)])->assertOk();

    Auth::forgetGuards(); // Sanctum's guard keeps the user it read before the confirm
    actingAs(stored($accountant), 'web')->getJson('/api/v1/branches')->assertOk();
    Auth::forgetGuards();
    actingAs($owner, 'web')->postJson('/api/v1/logout')->assertOk(); // sign-out is never refused
});

it('the platform owner is never asked', function () {
    $company = ahmad(twoFactor: false);
    requireTwoFactor($company);
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => Hash::make('password')]);
    $platformOwner = User::forSignIn()->findOrFail($id);

    actingAs($platformOwner, 'web')->getJson('/api/v1/me/sessions')->assertOk();
    actingAs($platformOwner, 'web')->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.require_two_factor', false);
    actingAs($platformOwner, 'web')->postJson('/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk();
});

it('new recovery codes need the current password and replace the old ones; refused with state_conflict while two-factor is off', function () {
    $ahmad = ahmad();

    actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor/recovery-codes', ['current_password' => 'wrong-password'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid_credentials')->assertJsonStructure(['errors' => ['current_password']]);
    actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor/recovery-codes', [])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    expect(codesLeft($ahmad))->toBe(RECOVERY)->and(stored($ahmad)->failed_login_count)->toBe(1); // the wrong one counts (decision 54)

    $codes = actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor/recovery-codes', ['current_password' => 'password'])
        ->assertOk()->json('data.recovery_codes');

    expect($codes)->toHaveCount(8)->and(array_intersect($codes, RECOVERY))->toBe([])->and(codesLeft($ahmad))->toBe($codes);
    invalidCode(challenge(signIn($ahmad), ['recovery_code' => RECOVERY[0]]), 'recovery_code');

    $lina = ahmad(twoFactor: false, email: 'lina@alamal.ps');
    actingAs($lina, 'web')->postJson('/api/v1/me/two-factor/recovery-codes', ['current_password' => 'password'])
        ->assertStatus(409)->assertJsonPath('code', 'state_conflict');
});

it('turning two-factor off needs the current password and clears the three columns', function () {
    $ahmad = ahmad();

    actingAs($ahmad, 'web')->deleteJson('/api/v1/me/two-factor', ['current_password' => 'wrong-password'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid_credentials')->assertJsonStructure(['errors' => ['current_password']]);
    expect(stored($ahmad)->two_factor_confirmed_at)->not->toBeNull();

    actingAs($ahmad, 'web')->deleteJson('/api/v1/me/two-factor', ['current_password' => 'password'])
        ->assertOk()->assertExactJson(['data' => ['two_factor_enabled' => false]]);

    $row = DB::table('users')->where('id', $ahmad->id)->first(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
    expect((array) $row)->toBe(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null]);
    browser()->send('POST', '/api/v1/login', ['email' => 'ahmad@alamal.ps', 'password' => 'password'])
        ->assertOk()->assertExactJson(['data' => ['two_factor' => false]]);
});

it('turning two-factor on asks for the current password (decision 55)', function () {
    $ahmad = ahmad(twoFactor: false);

    actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor')->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor', ['current_password' => 'wrong-password'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid_credentials')->assertJsonStructure(['errors' => ['current_password']]);

    expect(stored($ahmad)->two_factor_secret)->toBeNull();
});

it('a wrong current password counts toward the lock: five lock the account and the sixth try is account_locked (decision 54)', function () {
    $ahmad = ahmad();
    $routes = [['POST', '/api/v1/me/two-factor/recovery-codes'], ['DELETE', '/api/v1/me/two-factor'], ['POST', '/api/v1/me/two-factor']];

    for ($i = 0; $i < 5; $i++) {
        [$method, $uri] = $routes[$i % 3];
        actingAs($ahmad, 'web')->json($method, $uri, ['current_password' => 'wrong-password'])->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
    }

    expect(stored($ahmad)->failed_login_count)->toBe(5)
        ->and(stored($ahmad)->locked_until?->toDateTimeString())->toBe('2026-12-03 09:15:10');
    actingAs($ahmad, 'web')->deleteJson('/api/v1/me/two-factor', ['current_password' => 'password'])
        ->assertStatus(429)->assertJsonPath('code', 'account_locked')->assertHeader('Retry-After');
    expect(stored($ahmad)->two_factor_confirmed_at)->not->toBeNull();
    travel(15)->minutes();
    actingAs($ahmad, 'web')->deleteJson('/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk();
});

it('a pending sign-in left in the browser ends when another user signs in there', function () {
    $ahmad = ahmad();
    $lina = ahmad(twoFactor: false, email: 'lina@alamal.ps');
    $browser = signIn($ahmad);

    $browser->send('POST', '/api/v1/login', ['email' => 'lina@alamal.ps', 'password' => 'password'])
        ->assertOk()->assertExactJson(['data' => ['two_factor' => false]]);

    challenge($browser, ['code' => codeAt()])->assertUnauthorized();
    $browser->send('GET', '/api/v1/me')->assertOk()->assertJsonPath('data.user.id', $lina->id);
});

it('a pending sign-in left in the browser ends when a new company is registered there', function () {
    $ahmad = ahmad();
    $browser = signIn($ahmad);

    $browser->send('POST', '/api/v1/register', [
        'company' => ['name' => 'شركة النور', 'base_currency_code' => 'ILS'],
        'user' => ['name' => 'نور', 'email' => 'owner@alnoor.ps', 'password' => 'noor2026pass', 'password_confirmation' => 'noor2026pass'],
    ])->assertCreated();

    // The new owner's code tries are no longer counted against the waiting user (finding 6 of the audit).
    challenge($browser, ['code' => codeAt()])->assertUnauthorized();
    $browser->send('GET', '/api/v1/me')->assertOk()->assertJsonPath('data.user.email', 'owner@alnoor.ps');
});

it('a code of a new secret is accepted in the step a code of the old secret was used in', function () {
    $ahmad = ahmad();
    challenge(signIn($ahmad), ['code' => codeAt()])->assertOk();
    User::forSignIn()->whereKey($ahmad->id)->update(['two_factor_confirmed_at' => null]); // as the owner's reset does

    $key = actingAs($ahmad, 'web')->flushHeaders()->postJson('/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk()->json('data.setup_key');
    actingAs($ahmad, 'web')->postJson('/api/v1/me/two-factor/confirm', ['code' => codeAt(0, $key)])->assertOk();
});

it('the two-factor routes of my account need a session', function () {
    foreach (['POST /api/v1/me/two-factor', 'POST /api/v1/me/two-factor/confirm', 'POST /api/v1/me/two-factor/recovery-codes', 'DELETE /api/v1/me/two-factor'] as $route) {
        [$method, $uri] = explode(' ', $route);
        json($method, $uri)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    }
});
