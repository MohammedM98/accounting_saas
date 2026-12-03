<?php

namespace Tests\Feature\Security\Session;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TestRoutes;

use function Pest\Laravel\call;
use function Pest\Laravel\freezeSecond;
use function Pest\Laravel\travel;
use function Pest\Laravel\withCredentials;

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

function frontend(): string
{
    return config('cors.allowed_origins')[0];
}

/** A browser: keeps the cookies the server sets, and sends the XSRF token when asked. */
final class Browser
{
    /** @var array<string, string> */
    public array $cookies = [];

    public function __construct(private string $origin) {}

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    public function send(string $method, string $uri, array $data = [], bool $xsrf = true): TestResponse
    {
        Auth::forgetGuards();
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        $headers = ['Origin' => $this->origin, 'Accept' => 'application/json'];
        if ($xsrf && isset($this->cookies['XSRF-TOKEN'])) {
            $headers['X-XSRF-TOKEN'] = $this->cookies['XSRF-TOKEN'];
        }
        $response = withCredentials()->withUnencryptedCookies($this->cookies)
            ->flushHeaders()->withHeaders($headers)->json($method, $uri, $data);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response;
    }

    public function from(string $origin): self
    {
        $other = new self($origin);
        $other->cookies = $this->cookies;

        return $other;
    }
}

/** A browser on the frontend, signed in as a new user of a new company. */
function signedIn(): Browser
{
    $tenant = Tenant::factory()->create();
    $user = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create());
    $browser = new Browser(frontend());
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

    $preflight(frontend())->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', frontend())
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
    // With one allowed origin, CORS names it on every answer; the browser of another origin then refuses it.
    expect($preflight(EVIL)->headers->get('Access-Control-Allow-Origin'))->toBe(frontend());
    expect(config('cors.allowed_origins'))->toHaveCount(1)
        ->and(config('cors.allowed_origins_patterns'))->toBe([]);
});

it('SB-06 the session cookie is HttpOnly, Secure and SameSite=Lax', function () {
    config(['session.secure' => true]);
    $response = (new Browser(frontend()))->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $flags = function (string $name) use ($response): ?array {
        $cookie = collect($response->headers->getCookies())->first(fn (Cookie $c) => $c->getName() === $name);

        return $cookie ? [$cookie->isHttpOnly(), $cookie->isSecure(), $cookie->getSameSite()] : null;
    };

    expect($flags(config('session.cookie')))->toBe([true, true, 'lax'])
        // The XSRF cookie is read by the frontend's script, so it is not HttpOnly; it is Secure and Lax.
        ->and($flags('XSRF-TOKEN'))->toBe([false, true, 'lax']);
});

it('SB-07 locks after five failures', function () {
    freezeSecond(); // the lock is stored to the second, so the Retry-After below is exact
    $tenant = Tenant::factory()->create();
    $user = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create());
    $browser = new Browser(frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();

    for ($i = 0; $i < 5; $i++) {
        $browser->send('POST', '/api/v1/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
    }
    travel(2)->minutes(); // past the per-minute limit of SB-05, so the lock answers, not the limiter

    $browser->send('POST', '/api/v1/login', ['email' => $user->email, 'password' => 'password'])
        ->assertStatus(429)->assertJsonPath('code', 'account_locked')->assertHeader('Retry-After', '780');
    $browser->send('GET', '/api/v1/test/context')->assertStatus(401);
});

it('SB-07 the stored password is a bcrypt hash', function () {
    $form = ['company' => ['name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'ILS'],
        'user' => ['name' => 'سامي', 'email' => 'owner@alamal.ps', 'password' => 'amal2026pass', 'password_confirmation' => 'amal2026pass']];
    $browser = new Browser(frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $browser->send('POST', '/api/v1/register', $form)->assertCreated();

    $hash = (string) User::forSignIn()->where('email', 'owner@alamal.ps')->value('password');
    expect(password_get_info($hash)['algoName'])->toBe('bcrypt')
        ->and(password_verify('amal2026pass', $hash))->toBeTrue()
        ->and($hash)->not->toContain('amal2026pass');
});

it('SB-07 sign-out ends the session', function () {
    $browser = signedIn();
    $stolen = $browser->from(frontend());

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
    $browser = new Browser(frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $planted = $browser->from(frontend()); // the session cookie as it was before signing in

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
