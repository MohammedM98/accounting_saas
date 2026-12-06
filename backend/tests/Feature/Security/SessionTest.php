<?php

namespace Tests\Feature\Security\Session;

use App\Modules\Core\Http\Requests\LoginRequest;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\Rules\PasswordRule;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Support\Browser;
use Tests\Support\TestRoutes;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\freezeSecond;
use function Pest\Laravel\travel;

/*
| SB-06: the Sanctum cookie session. A request from the frontend's origin gets a session and must
| carry the XSRF token on a write (419 csrf_mismatch without it); a request from any other origin
| gets no session (401); CORS answers only the frontend's origin, with credentials; the session
| cookie is HttpOnly, Secure and SameSite=Lax. Laravel skips the CSRF check under unit tests, so
| these tests run the app as 'local'; sessions live in the database, as on a server, and each
| request starts with no guard or session left from the one before, as a new PHP process would.
*/

uses(RefreshDatabase::class);

const EVIL = 'https://evil.example';

beforeEach(function () {
    TestRoutes::company();
    config(['session.driver' => 'database']);
    app()['env'] = 'local';
});

afterEach(function () {
    app()['env'] = 'testing';
    app(TenantContext::class)->clear();
});

/** A browser on the frontend, signed in as a new user of a new company. */
function signedIn(): Browser
{
    $tenant = Tenant::factory()->create();
    $user = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create());
    $browser = new Browser(Browser::frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $browser->send('POST', '/api/v1/login', ['email' => $user->email, 'password' => 'password'])->assertOk();

    return $browser;
}

it('SB-06 refuses requests without CSRF and from other origins', function () {
    $browser = signedIn();
    $browser->send('GET', '/api/v1/test/context')->assertOk();
    $browser->send('POST', '/api/v1/test/echo')->assertOk();

    // A write without the XSRF token: 419, and the session stays.
    $browser->send('POST', '/api/v1/test/echo', xsrf: false)
        ->assertStatus(419)->assertExactJson(['message' => __('errors.csrf_mismatch', [], 'ar'), 'code' => 'csrf_mismatch']);
    $browser->send('GET', '/api/v1/test/context')->assertOk();

    // The same cookies from another origin carry no session.
    $browser->from(EVIL)->send('GET', '/api/v1/test/context')->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
    $browser->from(EVIL)->send('POST', '/api/v1/test/echo')->assertStatus(401);
});

it('SB-06 CORS answers only the frontend origin, with credentials', function () {
    $preflight = fn (string $origin) => call('OPTIONS', '/api/v1/test/echo', server: [
        'HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ]);

    $preflight(Browser::frontend())->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', Browser::frontend())
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
    // With one allowed origin, CORS names it on every answer; the browser of another origin then refuses it.
    expect($preflight(EVIL)->headers->get('Access-Control-Allow-Origin'))->toBe(Browser::frontend());
    expect(config('cors.allowed_origins'))->toHaveCount(1)
        ->and(config('cors.allowed_origins_patterns'))->toBe([]);
});

it('SB-06 the session cookie is HttpOnly, Secure and SameSite=Lax', function () {
    config(['session.secure' => true]);
    $response = (new Browser(Browser::frontend()))->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $flags = function (string $name) use ($response): ?array {
        $cookie = collect($response->headers->getCookies())->first(fn (Cookie $c) => $c->getName() === $name);

        return $cookie ? [$cookie->isHttpOnly(), $cookie->isSecure(), $cookie->getSameSite()] : null;
    };

    expect($flags(config('session.cookie')))->toBe([true, true, 'lax'])
        // The XSRF cookie is read by the frontend's script, so it is not HttpOnly; it is Secure and Lax.
        ->and($flags('XSRF-TOKEN'))->toBe([false, true, 'lax']);
});

it('SB-07 locks after five failures and ends sessions on password change', function () {
    freezeSecond(); // the lock is stored to the second, so the Retry-After below is exact
    $tenant = Tenant::factory()->create();
    $user = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create());
    $browser = new Browser(Browser::frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();

    for ($i = 0; $i < 5; $i++) {
        $browser->send('POST', '/api/v1/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
    }
    travel(2)->minutes(); // past the per-minute limit of SB-05, so the lock answers, not the limiter

    $browser->send('POST', '/api/v1/login', ['email' => $user->email, 'password' => 'password'])
        ->assertStatus(429)->assertJsonPath('code', 'account_locked')->assertHeader('Retry-After', '780');
    $browser->send('GET', '/api/v1/test/context')->assertStatus(401);
    // Two browsers signed in, a password change in one: the other gets 401 on its next call (PK-02-P3-05).
    travel(15)->minutes();
    $first = new Browser(Browser::frontend());
    $first->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $first->send('POST', '/api/v1/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    $second = new Browser(Browser::frontend());
    $second->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $second->send('POST', '/api/v1/login', ['email' => $user->email, 'password' => 'password'])->assertOk();

    $first->send('PUT', '/api/v1/me/password', ['current_password' => 'password', 'password' => 'Changed-Pass-2026',
        'password_confirmation' => 'Changed-Pass-2026'])->assertOk();

    $second->send('GET', '/api/v1/test/context')->assertStatus(401);
    $first->send('GET', '/api/v1/test/context')->assertOk();
});

it('SB-07 the stored password is a bcrypt hash', function () {
    $form = ['company' => ['name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'ILS'],
        'user' => ['name' => 'سامي', 'email' => 'owner@alamal.ps', 'password' => 'amal2026pass', 'password_confirmation' => 'amal2026pass']];
    $browser = new Browser(Browser::frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $browser->send('POST', '/api/v1/register', $form)->assertCreated();

    $hash = (string) User::forSignIn()->where('email', 'owner@alamal.ps')->value('password');
    expect(password_get_info($hash)['algoName'])->toBe('bcrypt')
        ->and(password_verify('amal2026pass', $hash))->toBeTrue()
        ->and($hash)->not->toContain('amal2026pass');
});

it('SB-07 sign-out ends the session', function () {
    $browser = signedIn();
    $stolen = $browser->from(Browser::frontend());

    // Without the XSRF token: 419, and the session stays.
    $browser->send('POST', '/api/v1/logout', xsrf: false)->assertStatus(419)->assertJsonPath('code', 'csrf_mismatch');
    $browser->send('GET', '/api/v1/test/context')->assertOk();

    $browser->send('POST', '/api/v1/logout')->assertOk()->assertExactJson(['data' => ['signed_out' => true]]);
    $browser->send('GET', '/api/v1/test/context')->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
    // The old session cookie, kept by someone else, signs nobody in any more.
    $stolen->send('GET', '/api/v1/test/context')->assertStatus(401);
    // A guest cannot sign out.
    $browser->send('POST', '/api/v1/logout')->assertStatus(401);
});

it('SB-06 every write route of the API refuses a request without the XSRF token', function () {
    $writes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/') && array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== [])
        ->flatMap(fn ($route) => array_map(fn ($method) => [$method, '/'.$route->uri()], array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS'])));
    expect($writes->map(fn ($w) => implode(' ', $w))->all())
        ->toContain('POST /api/v1/register', 'POST /api/v1/login', 'POST /api/v1/logout', 'POST /api/v1/email/verification-notification');

    $browser = signedIn();
    foreach ($writes as [$method, $uri]) {
        $browser->send($method, (string) preg_replace('/\{[^}]+\}/', '1', $uri), xsrf: false)
            ->assertStatus(419)->assertJsonPath('code', 'csrf_mismatch');
    }
    $browser->send('GET', '/api/v1/me')->assertOk(); // the session stays
});

it('SB-07 sign-in and registration start a new session, so a session id planted before them signs nobody in', function (string $uri, callable $form) {
    $browser = new Browser(Browser::frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $planted = $browser->from(Browser::frontend()); // the session cookie as it was before signing in

    $browser->send('POST', $uri, $form())->assertSuccessful();

    $browser->send('GET', '/api/v1/me')->assertOk();
    $planted->send('GET', '/api/v1/me')->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
})->with([
    'sign-in' => ['/api/v1/login', function () {
        $tenant = Tenant::factory()->create();
        $user = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create());

        return ['email' => $user->email, 'password' => 'password'];
    }],
    'registration' => ['/api/v1/register', fn () => [
        'company' => ['name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'ILS'],
        'user' => ['name' => 'سامي', 'email' => 'owner@alamal.ps', 'password' => 'amal2026pass', 'password_confirmation' => 'amal2026pass'],
    ]],
]);

it('SB-07 every form that sets a password uses the shared password rule', function () {
    // Sign-in checks the stored password and sets none; every other password field sets one.
    $reads = [LoginRequest::class];
    $sets = [];
    $tenant = Tenant::factory()->create(); // the rules read the company for their exists and unique checks
    foreach (File::allFiles(app_path('Modules')) as $file) {
        if (! str_contains($file->getRelativePath(), 'Http/Requests')) {
            continue;
        }
        $class = 'App\\Modules\\'.str_replace('/', '\\', $file->getRelativePath()).'\\'.$file->getFilenameWithoutExtension();
        $request = new $class;
        if (! $request instanceof FormRequest || ! method_exists($request, 'rules')) {
            continue;
        }
        $fields = app(TenantContext::class)->run($tenant->id, fn (): array => (array) $request->rules());
        foreach ($fields as $field => $rules) {
            if (preg_match('/password$/', (string) $field) === 1 && ! str_ends_with((string) $field, 'current_password') && ! in_array($class, $reads, true)) {
                $sets[] = class_basename($class);
                $shared = array_filter((array) $rules, fn ($rule) => $rule instanceof PasswordRule);
                expect($shared)->not->toBe([], "{$class} {$field}");
            }
        }
    }
    expect($sets)->toEqualCanonicalizing(['ChangePasswordRequest', 'RegisterRequest', 'ResetPasswordRequest', 'StoreUserRequest', 'UpdateUserRequest']);
});

it('SB-07 the user form sets no password, email or two-factor on the caller\'s own row, which «حسابي» guards with the current password (decision 62)', function () {
    $companies = TwoCompanies::make();
    $owner = $companies->a;
    [$role, $second] = app(TenantContext::class)->run((int) $owner->tenant_id, fn () => [
        (int) Role::where('key', 'owner')->value('id'),
        User::factory()->role('owner')->create(['two_factor_secret' => 'SECONDKEY', 'two_factor_confirmed_at' => now()]),
    ]);
    app(TenantContext::class)->run((int) $owner->tenant_id, fn () => $owner->forceFill(['two_factor_secret' => 'OWNERKEY', 'two_factor_confirmed_at' => now()])->save());
    $form = ['name' => $owner->name, 'email' => $owner->email, 'role_id' => $role];
    $stored = fn (User $user) => User::forSignIn()->findOrFail($user->id);
    $as = function (User $user) {
        Auth::forgetGuards();

        return actingAs($user, 'web');
    };
    $hash = $stored($owner)->password;

    $as($owner)->putJson("/api/v1/users/{$owner->id}", [...$form, 'password' => 'Taken-Over-2026', 'password_confirmation' => 'Taken-Over-2026'])
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['password']);
    $as($owner)->putJson("/api/v1/users/{$owner->id}", [...$form, 'email' => 'thief@evil.test'])
        ->assertStatus(422)->assertJsonValidationErrors(['email']);
    $as($owner)->deleteJson("/api/v1/users/{$owner->id}/two-factor")->assertForbidden()->assertJsonPath('code', 'forbidden');
    expect($stored($owner)->password)->toBe($hash)->and($stored($owner)->email)->toBe($owner->email)
        ->and($stored($owner)->two_factor_confirmed_at)->not->toBeNull();

    // The same email in another case, and a save without a password, still work on the own row.
    $as($owner)->putJson("/api/v1/users/{$owner->id}", [...$form, 'name' => 'سامي', 'email' => strtoupper($owner->email)])->assertOk();
    // Another owner's row is unchanged: a new password and a two-factor reset.
    $as($owner)->putJson("/api/v1/users/{$second->id}", ['name' => $second->name, 'email' => $second->email, 'role_id' => $role,
        'password' => 'Nour-Pass-2026', 'password_confirmation' => 'Nour-Pass-2026'])->assertOk();
    $as($owner)->deleteJson("/api/v1/users/{$second->id}/two-factor")->assertOk();
    expect($stored($second)->two_factor_confirmed_at)->toBeNull();
});
