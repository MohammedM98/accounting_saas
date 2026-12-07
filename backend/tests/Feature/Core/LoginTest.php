<?php

namespace Tests\Feature\Core\Login;

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TestRoutes;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\travelTo;

/*
| POST /api/v1/login (docs/packages/PK-01.md, PK-01-P3-03): the sign-in examples of section 2 by
| name, then the other edges of SignInService. GET /api/v1/me answers the company's name, and the
| test route GET /api/v1/test/context shows the session runs as the user's company.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => TestRoutes::company());
afterEach(fn () => app(TenantContext::class)->clear());

/** A user of a new company "شركة الأمل للتجارة", with the password "password". */
function sami(string $email = 'sami@alamal.ps'): User
{
    $tenant = Tenant::factory()->create(['name' => 'شركة الأمل للتجارة']);

    return app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create(['email' => $email]));
}

/** @return TestResponse<Response> */
function signIn(string $email, string $password, bool $remember = false): TestResponse
{
    Auth::forgetGuards();

    // From the frontend's origin, so Sanctum starts the session the sign-in writes to.
    return postJson('/api/v1/login', ['email' => $email, 'password' => $password, 'remember' => $remember],
        ['Origin' => config('cors.allowed_origins')[0]]);
}

/** The user's row as stored, read without a company. */
function stored(User $user): User
{
    return User::forSignIn()->findOrFail($user->id);
}

/** @return array<string, mixed> */
function invalidCredentials(): array
{
    return ['message' => __('errors.invalid_credentials', [], 'ar'), 'code' => 'invalid_credentials',
        'errors' => ['email' => [__('errors.invalid_credentials', [], 'ar')]]];
}

it('signs in with the right email and password: two_factor false, last_login_at set, and /me answers the company\'s name', function () {
    travelTo(Carbon::parse('2026-12-03 10:00:00'));
    $sami = sami();

    signIn('sami@alamal.ps', 'password')->assertOk()->assertExactJson(['data' => ['two_factor' => false]]);

    expect(stored($sami)->last_login_at?->toDateTimeString())->toBe('2026-12-03 10:00:00')
        ->and(Auth::guard('web')->id())->toBe($sami->id);
    // S1-01: one login row with the IP (SB-11).
    $logins = DB::table('audit_logs')->where('event', 'login')->get();
    expect($logins)->toHaveCount(1)->and($logins[0]->user_id)->toBe($sami->id)->and($logins[0]->ip_address)->toBe('127.0.0.1');
    getJson('/api/v1/test/context')->assertOk()->assertExactJson(['data' => ['tenant_id' => $sami->tenant_id]]);
    getJson('/api/v1/me')->assertOk()->assertJsonPath('data.company.name', 'شركة الأمل للتجارة')
        ->assertJsonPath('data.user.id', $sami->id);
});

it('refuses a wrong password with invalid_credentials on email and counts it', function () {
    $sami = sami();

    signIn('sami@alamal.ps', 'wrong-password')->assertStatus(422)->assertExactJson(invalidCredentials());

    expect(stored($sami)->failed_login_count)->toBe(1)
        ->and(stored($sami)->locked_until)->toBeNull()
        ->and(Auth::guard('web')->guest())->toBeTrue();
});

it('locks after five wrong passwords between 10:00:00 and 10:00:50 until 10:15:50, then signs in at 10:16 and resets the count', function () {
    $sami = sami();
    foreach (['10:00:00', '10:00:10', '10:00:20', '10:00:40', '10:00:50'] as $time) {
        travelTo(Carbon::parse("2026-12-03 {$time}"));
        signIn('sami@alamal.ps', 'wrong-password')->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
    }
    expect(stored($sami)->failed_login_count)->toBe(5)
        ->and(stored($sami)->locked_until?->toDateTimeString())->toBe('2026-12-03 10:15:50');

    // The right password at 10:03: refused before the password is checked, with the time left.
    travelTo(Carbon::parse('2026-12-03 10:03:00'));
    signIn('sami@alamal.ps', 'password')->assertStatus(429)
        ->assertExactJson(['message' => __('errors.account_locked', [], 'ar'), 'code' => 'account_locked'])
        ->assertHeader('Retry-After', (string) (12 * 60 + 50));
    expect(Auth::guard('web')->guest())->toBeTrue()
        ->and(stored($sami)->failed_login_count)->toBe(5);

    travelTo(Carbon::parse('2026-12-03 10:16:00'));
    signIn('sami@alamal.ps', 'password')->assertOk()->assertExactJson(['data' => ['two_factor' => false]]);
    expect(stored($sami)->failed_login_count)->toBe(0)
        ->and(stored($sami)->locked_until)->toBeNull()
        ->and(Auth::guard('web')->id())->toBe($sami->id);
});

it('refuses a sixth sign-in with one email in one minute with 429 too_many_attempts and Retry-After', function () {
    sami();
    for ($i = 0; $i < 5; $i++) {
        signIn('sami@alamal.ps', 'password')->assertOk();
    }

    signIn('sami@alamal.ps', 'password')->assertStatus(429)
        ->assertExactJson(['message' => __('errors.too_many_attempts', [], 'ar'), 'code' => 'too_many_attempts'])
        ->assertHeader('Retry-After');
});

it('refuses a user of a suspended company with company_blocked and makes no session; an older session is refused on its next call', function () {
    $sami = sami();
    signIn('sami@alamal.ps', 'password')->assertOk();
    $sami->tenant()->firstOrFail()->forceFill(['status' => TenantStatus::Suspended])->save();

    // The session made before the suspension.
    getJson('/api/v1/test/context')->assertStatus(403)->assertJsonPath('code', 'company_blocked');

    signIn('sami@alamal.ps', 'password')->assertStatus(403)
        ->assertExactJson(['message' => __('errors.company_blocked', [], 'ar'), 'code' => 'company_blocked']);
    expect(Auth::guard('web')->guest())->toBeTrue()
        ->and(session()->get(Auth::guard('web')->getName()))->toBeNull()
        ->and(stored($sami)->failed_login_count)->toBe(0);
});

it('a wrong password of a suspended company is still invalid_credentials', function () {
    $sami = sami();
    $sami->tenant()->firstOrFail()->forceFill(['status' => TenantStatus::Suspended])->save();

    signIn('sami@alamal.ps', 'wrong-password')->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
});

it('refuses an unknown email with invalid_credentials, as a wrong password', function () {
    sami();

    signIn('nobody@alamal.ps', 'password')->assertStatus(422)->assertExactJson(invalidCredentials());
});

it('checks an unknown email\'s dummy hash after the transaction, so no lock is held while it hashes', function () {
    $outside = DB::transactionLevel();
    $levels = [];
    // The Hash facade (the dummy check) records the transaction level of each check.
    Hash::swap(new class(app('hash'), function () use (&$levels) {
        $levels[] = DB::transactionLevel();
    })
    {
        public function __construct(private HashManager $hash, private Closure $seen) {}

        public function check(string $value, string $hashed): bool
        {
            ($this->seen)();

            return $this->hash->check($value, $hashed);
        }

        /** @param  list<mixed>  $arguments */
        public function __call(string $method, array $arguments): mixed
        {
            return $this->hash->{$method}(...$arguments);
        }
    });

    signIn('nobody@alamal.ps', 'Alamal-2026')->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
    expect($levels)->toBe([$outside]);
});

it('refuses a switched-off user with invalid_credentials after the right password, counting nothing', function () {
    $sami = sami();
    User::forSignIn()->whereKey($sami->id)->update(['is_active' => false]);

    signIn('sami@alamal.ps', 'password')->assertStatus(422)->assertExactJson(invalidCredentials());
    signIn('sami@alamal.ps', 'wrong-password')->assertStatus(422)->assertExactJson(invalidCredentials());

    expect(Auth::guard('web')->guest())->toBeTrue()
        ->and(stored($sami)->failed_login_count)->toBe(1);
});

it('reads the email in any case', function () {
    $sami = sami();

    signIn('Sami@AlAmal.PS', 'password')->assertOk();

    expect(Auth::guard('web')->id())->toBe($sami->id);
});

it('one wrong password after a lock ends does not lock again', function () {
    $sami = sami();
    travelTo(Carbon::parse('2026-12-03 10:00:00'));
    for ($i = 0; $i < 5; $i++) {
        signIn('sami@alamal.ps', 'wrong-password');
    }
    expect(stored($sami)->locked_until?->toDateTimeString())->toBe('2026-12-03 10:15:00');

    // The lock has ended: the count starts again from zero (decision 47), so one failure does not lock.
    travelTo(Carbon::parse('2026-12-03 10:20:00'));
    signIn('sami@alamal.ps', 'wrong-password')->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
    expect(stored($sami)->failed_login_count)->toBe(1)
        ->and(stored($sami)->locked_until)->toBeNull();

    // Five failures in a row still lock for 15 minutes.
    for ($i = 0; $i < 4; $i++) {
        signIn('sami@alamal.ps', 'wrong-password')->assertStatus(422);
    }
    expect(stored($sami)->failed_login_count)->toBe(5)
        ->and(stored($sami)->locked_until?->toDateTimeString())->toBe('2026-12-03 10:35:00');
    travelTo(Carbon::parse('2026-12-03 10:22:00')); // past the per-minute limit of SB-05, so the lock answers
    signIn('sami@alamal.ps', 'password')->assertStatus(429)->assertJsonPath('code', 'account_locked');
});

it('signs in the platform owner, who has no company', function () {
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => bcrypt('password')]);

    signIn('owner@platform.test', 'password')->assertOk()->assertExactJson(['data' => ['two_factor' => false]]);

    expect(Auth::guard('web')->id())->toBe($id)
        ->and(User::forSignIn()->findOrFail($id)->last_login_at)->not->toBeNull();
});

it('remember sets the remember-me cookie, and none without it', function () {
    sami();

    $remembered = fn (TestResponse $r) => collect($r->headers->getCookies())
        ->contains(fn ($c) => str_starts_with($c->getName(), 'remember_web_'));

    expect($remembered(signIn('sami@alamal.ps', 'password', remember: true)))->toBeTrue();

    // Without it, a remember-me cookie an earlier user left in this browser is removed.
    $cookie = collect(signIn('sami@alamal.ps', 'password')->headers->getCookies())
        ->first(fn ($c) => str_starts_with($c->getName(), 'remember_web_'));
    expect($cookie?->isCleared())->toBeTrue();
});

it('refuses a form without email or password with validation_failed', function () {
    postJson('/api/v1/login', ['email' => 'not-an-email'])->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors(['email', 'password']);
});
