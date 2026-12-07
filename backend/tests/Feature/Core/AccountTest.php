<?php

namespace Tests\Feature\Core\Account;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\SessionTerminator;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Browser;

use function Pest\Laravel\travel;

/*
| My account (S1-07 part 8; docs/packages/PK-02.md PK-02-P3-05): the profile (PUT /api/v1/me, name
| and phone only, never the email, screens S1 point 8), the password change (PUT /api/v1/me/password:
| the current password counts toward the lock, decision 54; the other sessions end, SB-07) and the
| user's own sessions (GET, DELETE one by its hash, DELETE the others; the session id itself never
| leaves the server, screens S1 point 16). Sessions live in the database and CSRF is checked, as on
| a server (tests/Support/Browser.php).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-03 09:00:00');
    config(['session.driver' => 'database']);
    app()['env'] = 'local';
});
afterEach(function () {
    app()['env'] = 'testing';
    app(TenantContext::class)->clear();
});

/** A user of a new company "شركة الأمل للتجارة", with the password "password". */
function huda(): User
{
    $tenant = Tenant::factory()->create(['name' => 'شركة الأمل للتجارة']);

    return app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create(['email' => 'huda@alamal.ps', 'phone' => '0599000000']));
}

function stored(User $user): User
{
    return User::forSignIn()->findOrFail($user->id);
}

/** A browser on the frontend, signed in as $user. */
function browserOf(User $user, bool $remember = false, string $password = 'password'): Browser
{
    $browser = new Browser(Browser::frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $browser->send('POST', '/api/v1/login', ['email' => $user->email, 'password' => $password, 'remember' => $remember])->assertOk();

    return $browser;
}

/** @return array<int, mixed> the user's session ids as stored */
function sessionIds(User $user): array
{
    return DB::table('sessions')->where('user_id', $user->id)->pluck('id')->all();
}

/**
 * @param  array<string, mixed>  $changes
 * @return TestResponse<Response>
 */
function changePassword(Browser $browser, array $changes = []): TestResponse
{
    return $browser->send('PUT', '/api/v1/me/password', $changes + ['current_password' => 'password',
        'password' => 'Huda-New-Pass-2026', 'password_confirmation' => 'Huda-New-Pass-2026']);
}

it('changes the name and the phone and answers the user object of GET /api/v1/me, never the email', function () {
    $huda = huda();
    $browser = browserOf($huda);

    $answer = $browser->send('PUT', '/api/v1/me', ['name' => 'هدى سالم', 'phone' => '0598111222', 'email' => 'other@alamal.ps',
        'branch_id' => null, 'is_owner' => true])->assertOk();

    expect($answer->json('data'))->toBe($browser->send('GET', '/api/v1/me')->json('data.user'))
        ->and($answer->json('data.name'))->toBe('هدى سالم')
        ->and($answer->json('data.phone'))->toBe('0598111222')
        ->and(stored($huda)->email)->toBe('huda@alamal.ps')
        ->and(stored($huda)->is_owner)->toBeFalse()
        ->and(stored($huda)->branch_id)->toBe($huda->branch_id);
});

it('keeps the stored phone when the body leaves it out, and clears it when it is null', function () {
    $huda = huda();
    $browser = browserOf($huda);

    $browser->send('PUT', '/api/v1/me', ['name' => 'هدى'])->assertOk()->assertJsonPath('data.phone', '0599000000');
    expect(stored($huda)->phone)->toBe('0599000000');
    $browser->send('PUT', '/api/v1/me', ['name' => 'هدى', 'phone' => null])->assertOk()->assertJsonPath('data.phone', null);
    expect(stored($huda)->phone)->toBeNull();
});

it('refuses a profile without a name, or a name over 150 characters, with validation_failed', function () {
    $browser = browserOf(huda());

    $browser->send('PUT', '/api/v1/me', ['phone' => '0598111222'])->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['name']);
    $browser->send('PUT', '/api/v1/me', ['name' => str_repeat('ه', 151)])->assertStatus(422)
        ->assertJsonValidationErrors(['name']);
});

it('lets the platform owner, who has no company, change their own name', function () {
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => bcrypt('password')]);
    $browser = browserOf(User::forSignIn()->findOrFail($id));

    $browser->send('PUT', '/api/v1/me', ['name' => 'مالك المنصة'])->assertOk()->assertJsonPath('data.name', 'مالك المنصة');

    expect(User::forSignIn()->findOrFail($id)->name)->toBe('مالك المنصة');
});

it('changing the password ends the other sessions', function () {
    $huda = huda();
    $here = browserOf($huda);
    $other = browserOf($huda, remember: true);
    $token = stored($huda)->remember_token;

    changePassword($here)->assertOk()->assertExactJson(['data' => ['changed' => true]]);

    // The other browser is signed out, and its remember-me cookie signs nobody in.
    $other->send('GET', '/api/v1/me')->assertUnauthorized();
    unset($other->cookies[config('session.cookie')]);
    $other->send('GET', '/api/v1/me')->assertUnauthorized();
    // This browser goes on, the new password signs in, the old one does not.
    $here->send('GET', '/api/v1/me')->assertOk();
    expect(sessionIds($huda))->toHaveCount(1)
        ->and(stored($huda)->remember_token)->not->toBe($token);
    browserOf($huda, password: 'Huda-New-Pass-2026');
    $stranger = new Browser(Browser::frontend());
    $stranger->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $stranger->send('POST', '/api/v1/login', ['email' => 'huda@alamal.ps', 'password' => 'password'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
});

it('a wrong current password is invalid_credentials', function () {
    $huda = huda();
    $browser = browserOf($huda);

    changePassword($browser, ['current_password' => 'not-the-password'])->assertStatus(422)
        ->assertJsonPath('code', 'invalid_credentials')->assertJsonValidationErrors(['current_password']);

    // Counted toward the lock (decision 54): five in a row lock, then 429 before the password is read.
    expect(stored($huda)->failed_login_count)->toBe(1);
    for ($i = 0; $i < 4; $i++) {
        changePassword($browser, ['current_password' => 'not-the-password'])->assertStatus(422);
    }
    changePassword($browser)->assertStatus(429)->assertJsonPath('code', 'account_locked');
    expect(password_verify('password', stored($huda)->password))->toBeTrue();
    // The session the user is in keeps working.
    $browser->send('GET', '/api/v1/me')->assertOk();
});

it('refuses a weak new password or one that does not match its confirmation', function () {
    $browser = browserOf(huda());

    changePassword($browser, ['password' => 'short1', 'password_confirmation' => 'short1'])->assertStatus(422)
        ->assertJsonPath('code', 'password_weak')->assertJsonValidationErrors(['password']);
    changePassword($browser, ['password_confirmation' => 'Something-Else-2026'])->assertStatus(422)
        ->assertJsonValidationErrors(['password']);
    $browser->send('PUT', '/api/v1/me/password', [])->assertStatus(422)
        ->assertJsonValidationErrors(['current_password', 'password']);
});

it('a new password longer than 72 bytes is password_weak', function () {
    $huda = huda();
    $browser = browserOf($huda);
    $long = str_repeat('a', 63).'1234567890'; // 73 bytes

    changePassword($browser, ['password' => $long, 'password_confirmation' => $long])->assertStatus(422)
        ->assertJsonPath('code', 'password_weak')
        ->assertJsonPath('errors.password.0', __('errors.password_too_long', [], 'ar'));
    // An Arabic letter is 2 bytes: 32 letters and 10 digits are 74 bytes.
    $arabic = str_repeat('ك', 32).'1234567890';
    changePassword($browser, ['password' => $arabic, 'password_confirmation' => $arabic])->assertStatus(422)
        ->assertJsonPath('code', 'password_weak');
    // 72 bytes exactly is accepted.
    $edge = str_repeat('a', 62).'1234567890';
    changePassword($browser, ['password' => $edge, 'password_confirmation' => $edge])->assertOk();
    expect(password_verify($edge, stored($huda)->password))->toBeTrue();
});

it('lists the user\'s own sessions, newest first, the current one marked, with the fields of S1-07', function () {
    $huda = huda();
    $first = browserOf($huda);
    travel(1)->minutes();
    browserOf(huda2());
    travel(1)->minutes();
    $current = browserOf($huda);

    $rows = $current->send('GET', '/api/v1/me/sessions')->assertOk()->json('data');

    expect($rows)->toHaveCount(2)
        ->and(array_keys($rows[0]))->toBe(['id', 'device', 'ip_address', 'last_activity', 'is_current'])
        ->and(array_column($rows, 'is_current'))->toBe([true, false])
        ->and($rows[0]['last_activity'])->toBe('2026-12-03T09:02:00Z')
        ->and($rows[1]['last_activity'])->toBe('2026-12-03T09:00:00Z')
        ->and($rows[0]['id'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($rows[0]['ip_address'])->toBe('127.0.0.1');
    // The first browser, whose stored activity is older, still sees its own row first and marked.
    expect(array_column($first->send('GET', '/api/v1/me/sessions')->json('data'), 'is_current'))->toBe([true, false]);
});

/** A second user in another company, with sessions of their own. */
function huda2(): User
{
    $tenant = Tenant::factory()->create();

    return app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create(['email' => 'sara@other.ps']));
}

it('lists at most 50 sessions', function () {
    $huda = huda();
    $browser = browserOf($huda);
    foreach (range(1, 55) as $i) {
        DB::table('sessions')->insert(['id' => "old-session-{$i}", 'user_id' => $huda->id, 'ip_address' => '10.0.0.1',
            'user_agent' => null, 'payload' => '', 'last_activity' => now()->subMinutes(60)->getTimestamp() + $i]);
    }

    $rows = $browser->send('GET', '/api/v1/me/sessions')->assertOk()->json('data');

    expect($rows)->toHaveCount(50)->and($rows[0]['is_current'])->toBeTrue();
});

it('keeps the current session in the list when 50 others are newer', function () {
    $huda = huda();
    $browser = browserOf($huda);
    travel(10)->minutes();
    foreach (range(1, 55) as $i) {
        DB::table('sessions')->insert(['id' => "newer-session-{$i}", 'user_id' => $huda->id, 'ip_address' => '10.0.0.1',
            'user_agent' => null, 'payload' => '', 'last_activity' => now()->getTimestamp()]);
    }

    $rows = $browser->send('GET', '/api/v1/me/sessions')->assertOk()->json('data');

    expect($rows)->toHaveCount(50)->and(array_sum(array_column($rows, 'is_current')))->toBe(1)
        ->and($rows[0]['is_current'])->toBeTrue();
});

it('lists no expired session, and an expired one cannot be ended', function () {
    $huda = huda();
    $browser = browserOf($huda);
    // Past the 120-minute lifetime: the row stays until Laravel's cleanup, but signs nobody in.
    DB::table('sessions')->insert(['id' => 'expired-session', 'user_id' => $huda->id, 'ip_address' => '10.0.0.3',
        'user_agent' => null, 'payload' => '', 'last_activity' => now()->subMinutes((int) config('session.lifetime') + 1)->getTimestamp()]);

    expect($browser->send('GET', '/api/v1/me/sessions')->json('data'))->toHaveCount(1);
    $browser->send('DELETE', '/api/v1/me/sessions/'.SessionTerminator::hash('expired-session'))->assertNotFound();
});

it('reads the browser and the system from the user agent', function (?string $agent, ?string $device) {
    $huda = huda();
    $browser = browserOf($huda);
    DB::table('sessions')->insert(['id' => 'phone-session', 'user_id' => $huda->id, 'ip_address' => '10.0.0.2',
        'user_agent' => $agent, 'payload' => '', 'last_activity' => now()->subHour()->getTimestamp()]);

    expect($browser->send('GET', '/api/v1/me/sessions')->json('data.1.device'))->toBe($device);
})->with([
    'Chrome on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'Chrome · Windows'],
    'Safari on an iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', 'Safari · iOS'],
    'Edge on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', 'Edge · Windows'],
    'Firefox on Linux' => ['Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', 'Firefox · Linux'],
    'Chrome on Android' => ['Mozilla/5.0 (Linux; Android 14; SM-A546E) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36', 'Chrome · Android'],
    'Safari on a Mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', 'Safari · macOS'],
    'Edge on an iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 EdgiOS/131.0.2903.68 Mobile/15E148 Safari/605.1.15', 'Edge · iOS'],
    'Firefox on an iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/133.0 Mobile/15E148 Safari/605.1.15', 'Firefox · iOS'],
    'Chrome on a Chromebook' => ['Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'Chrome · ChromeOS'],
    'an unknown agent' => ['curl/8.5.0', null],
    'no agent' => [null, null],
]);

it('the session id itself is never in an answer', function () {
    $huda = huda();
    $other = browserOf($huda);
    $browser = browserOf($huda);
    $ids = sessionIds($huda);

    $list = $browser->send('GET', '/api/v1/me/sessions')->assertOk();
    $hashes = array_column($list->json('data'), 'id');
    $ended = $browser->send('DELETE', '/api/v1/me/sessions/'.collect((array) $list->json('data'))->firstWhere('is_current', false)['id'])->assertOk();
    $others = $browser->send('DELETE', '/api/v1/me/sessions')->assertOk();

    expect($ids)->toHaveCount(2)->and(array_intersect($ids, $hashes))->toBe([]);
    foreach ([$list, $ended, $others] as $answer) {
        foreach ($ids as $id) {
            expect((string) $answer->getContent())->not->toContain($id);
        }
    }
    $other->send('GET', '/api/v1/me')->assertUnauthorized();
});

it('Given a user remembered on a phone and a laptop, when they end the laptop\'s session, then the laptop gets 401 and the phone keeps its session', function () {
    $huda = huda();
    $phone = browserOf($huda, remember: true);
    travel(1)->minutes();
    $laptop = browserOf($huda, remember: true);
    $token = stored($huda)->remember_token;
    $laptopHash = collect((array) $phone->send('GET', '/api/v1/me/sessions')->json('data'))->firstWhere('is_current', false)['id'];

    $phone->send('DELETE', "/api/v1/me/sessions/{$laptopHash}")->assertOk()->assertExactJson(['data' => ['ended' => true]]);

    $laptop->send('GET', '/api/v1/me')->assertUnauthorized();
    unset($laptop->cookies[config('session.cookie')]);
    $laptop->send('GET', '/api/v1/me')->assertUnauthorized();
    $phone->send('GET', '/api/v1/me')->assertOk();
    // The remember token was replaced; this browser, remembered, got a fresh cookie that still signs in.
    expect(stored($huda)->remember_token)->not->toBe($token);
    unset($phone->cookies[config('session.cookie')]);
    $phone->send('GET', '/api/v1/me')->assertOk();
});

it('ending a session of another user is 404', function () {
    $huda = huda();
    $sara = huda2();
    $browser = browserOf($huda);
    $saras = browserOf($sara);
    $sarasHash = $saras->send('GET', '/api/v1/me/sessions')->json('data.0.id');

    $browser->send('DELETE', "/api/v1/me/sessions/{$sarasHash}")->assertNotFound()->assertJsonPath('code', 'not_found');
    $browser->send('DELETE', '/api/v1/me/sessions/'.str_repeat('0', 64))->assertNotFound();

    $saras->send('GET', '/api/v1/me')->assertOk();
    expect(sessionIds($sara))->toHaveCount(1);
});

it('ending the current session by its hash is 404', function () {
    $huda = huda();
    $browser = browserOf($huda);
    $own = $browser->send('GET', '/api/v1/me/sessions')->json('data.0.id');

    $browser->send('DELETE', "/api/v1/me/sessions/{$own}")->assertNotFound()->assertJsonPath('code', 'not_found');
    $browser->send('GET', '/api/v1/me')->assertOk();
});

it('Given a user with three sessions, when they end the other sessions, then GET /api/v1/me/sessions lists one row with is_current: true', function () {
    $huda = huda();
    $sara = huda2();
    $first = browserOf($huda);
    $second = browserOf($huda);
    $current = browserOf($huda);
    browserOf($sara);

    $current->send('DELETE', '/api/v1/me/sessions')->assertOk()->assertExactJson(['data' => ['ended' => true]]);

    $rows = $current->send('GET', '/api/v1/me/sessions')->assertOk()->json('data');
    expect($rows)->toHaveCount(1)->and($rows[0]['is_current'])->toBeTrue()
        ->and(sessionIds($sara))->toHaveCount(1);
    $first->send('GET', '/api/v1/me')->assertUnauthorized();
    $second->send('GET', '/api/v1/me')->assertUnauthorized();
});

it('every own-account route needs a signed-in user', function (string $method, string $uri) {
    huda();
    $browser = new Browser(Browser::frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();

    $browser->send($method, $uri)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
})->with([
    ['PUT', '/api/v1/me'],
    ['PUT', '/api/v1/me/password'],
    ['GET', '/api/v1/me/sessions'],
    ['DELETE', '/api/v1/me/sessions'],
    ['DELETE', '/api/v1/me/sessions/'.str_repeat('a', 64)],
]);

it('writes the audit rows of the profile and the password change, without the password (SB-11)', function () {
    $huda = huda();
    $browser = browserOf($huda);
    $after = (int) DB::table('audit_logs')->max('id');

    $browser->send('PUT', '/api/v1/me', ['name' => 'هدى سالم', 'phone' => '0599000001'])->assertOk();
    changePassword($browser)->assertOk();

    $rows = DB::table('audit_logs')->where('id', '>', $after)->orderBy('id')->get(['user_id', 'old_values', 'new_values']);
    $values = $rows->map(fn ($row) => [json_decode((string) $row->old_values, true), json_decode((string) $row->new_values, true)])->all();
    expect($values)->toBe([
        [['name' => $huda->name, 'phone' => '0599000000'], ['name' => 'هدى سالم', 'phone' => '0599000001']],
        [null, ['action' => 'password_changed']],
    ])->and($rows->pluck('user_id')->all())->toBe([$huda->id, $huda->id]);
    expect($rows->pluck('new_values')->implode(''))->not->toContain('Huda-New-Pass-2026');
    expect($rows->pluck('new_values')->implode(''))->not->toContain('$2y$');
});
