<?php

namespace Tests\Feature\Security\SecurityLog;

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\Browser;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\withServerVariables;

/*
| SB-11: every security event writes one audit_logs row through AuditLogger::securityEvent, inside
| the action's transaction, with the IP, the user agent and the user who acts, and never a password,
| a hash or a key named after one (docs/packages/PK-03.md section 1, PK-03-P3-02). The own profile and
| the email link write their own updated rows, since they write the user's row through a query.
*/

uses(RefreshDatabase::class);

const IP = '203.0.113.7';

const AGENT = 'Mozilla/5.0 (SecurityLogTest)';

const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

/** A new password of low entropy that passes PasswordRule. */
const NEW_PASSWORD = 'aaaaaaaa11';

beforeEach(function () {
    Carbon::setTestNow('2026-12-03 09:00:10');
    Notification::fake();
    config(['session.driver' => 'database']);
    app()['env'] = 'local'; // Laravel skips CSRF under tests; the Browser sends the XSRF token as the frontend does
    withServerVariables(['REMOTE_ADDR' => IP, 'HTTP_USER_AGENT' => AGENT]);
});
afterEach(function () {
    app()['env'] = 'testing';
    app(TenantContext::class)->clear();
});

/** A user of the company of $owner, with the password "password", two-factor on with SECRET when asked. */
function member(User $owner, bool $twoFactor = false): User
{
    return app(TenantContext::class)->run((int) $owner->tenant_id, function () use ($twoFactor) {
        $user = User::factory()->role('accountant')->create(['email' => 'huda@alamal.ps']);
        if ($twoFactor) {
            $user->forceFill(['two_factor_secret' => SECRET, 'two_factor_recovery_codes' => json_encode(['aaaaa-bbbbb']),
                'two_factor_confirmed_at' => now()->subDay()])->save();
        }

        return User::forSignIn()->findOrFail($user->id);
    });
}

/** @param  array<string, mixed>  $values  written to the user's own row */
function setOwnRow(User $user, array $values): void
{
    User::forSignIn()->whereKey($user->id)->update($values);
}

/** The authenticator app's code of $secret, $stepsAgo 30-second steps ago. */
function code(string $secret = SECRET, int $stepsAgo = 0): string
{
    return app(Google2FA::class)->oathTotp($secret, intdiv(now()->getTimestamp(), 30) - $stepsAgo);
}

/** A browser on the frontend, with its CSRF cookie. */
function browser(): Browser
{
    $browser = new Browser(Browser::frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();

    return $browser;
}

/** A browser that sent the email and password of $user; with two-factor on it waits for the code. */
function signIn(User $user, string $password = 'password'): Browser
{
    $browser = browser();
    $browser->send('POST', '/api/v1/login', ['email' => $user->email, 'password' => $password])->assertOk();

    return $browser;
}

function lastLogId(): int
{
    return (int) DB::table('audit_logs')->max('id');
}

/**
 * The audit rows written since row $after, as stored, the JSON decoded.
 *
 * @return array<int, array<string, mixed>>
 */
function rowsAfter(int $after): array
{
    return DB::table('audit_logs')->where('id', '>', $after)->orderBy('id')->get()->map(function ($row) {
        $row = (array) $row;
        $row['old_values'] = json_decode($row['old_values'] ?? 'null', true);
        $row['new_values'] = json_decode($row['new_values'] ?? 'null', true);

        return $row;
    })->values()->all();
}

/**
 * Exactly one row since $after, written from the test's IP and user agent, with no password, hash or
 * key named after one (SB-08's names).
 *
 * @return array<string, mixed>
 */
function oneRowAfter(int $after): array
{
    $rows = rowsAfter($after);
    expect($rows)->toHaveCount(1);
    $row = $rows[0];
    expect($row['ip_address'])->toBe(IP)->and($row['user_agent'])->toBe(AGENT);

    $json = (string) json_encode([$row['old_values'], $row['new_values']]);
    expect($json)->not->toMatch('/"[^"]*(password|secret|token|recovery)[^"]*":/i')
        ->and($json)->not->toContain('$2y$')
        ->and($json)->not->toContain(NEW_PASSWORD)
        ->and($json)->not->toContain(SECRET);

    return $row;
}

/**
 * Each event of the contract: what is set up before (not counted), the action, and the row expected.
 *
 * @return array{act: Closure(): mixed, event: string, actor: ?User, subject: ?User, tenant: ?int, values: ?array<string, mixed>}
 */
function scenario(string $case): array
{
    $owner = TwoCompanies::make()->a;
    $tenant = (int) $owner->tenant_id;
    $failed = fn (User $user) => ['email' => $user->email];
    $own = fn (User $user, Closure $act, string $event = 'updated', ?array $values = null) => ['act' => $act, 'event' => $event,
        'actor' => $user, 'subject' => $user, 'tenant' => $tenant, 'values' => $values];

    switch ($case) {
        case 'login with the password':
            $huda = member($owner);
            $browser = browser();

            return $own($huda, fn () => $browser->send('POST', '/api/v1/login', ['email' => 'huda@alamal.ps', 'password' => 'password'])
                ->assertOk()->assertJsonPath('data.two_factor', false), 'login');

        case 'login with a two-factor code, the password step writing nothing':
            $huda = member($owner, twoFactor: true);
            $browser = browser();

            return $own($huda, function () use ($browser) {
                $browser->send('POST', '/api/v1/login', ['email' => 'huda@alamal.ps', 'password' => 'password'])
                    ->assertOk()->assertJsonPath('data.two_factor', true);
                $browser->send('POST', '/api/v1/two-factor-challenge', ['code' => code()])->assertOk();
            }, 'login');

        case 'login_failed of a wrong password':
            $huda = member($owner);
            $browser = browser();

            return $own($huda, fn () => $browser->send('POST', '/api/v1/login', ['email' => 'Huda@AlAmal.ps', 'password' => 'wrong'])
                ->assertStatus(422), 'login_failed', $failed($huda));

        case 'login_failed of an unknown email':
            $browser = browser();

            return ['act' => fn () => $browser->send('POST', '/api/v1/login', ['email' => 'Nobody@AlAmal.ps', 'password' => 'password'])
                ->assertStatus(422), 'event' => 'login_failed', 'actor' => null, 'subject' => null, 'tenant' => null,
                'values' => ['email' => 'nobody@alamal.ps']];

        case 'login_failed of a locked user':
            $huda = member($owner);
            setOwnRow($huda, ['failed_login_count' => 5, 'locked_until' => now()->addMinutes(10)]);
            $browser = browser();

            return $own($huda, fn () => $browser->send('POST', '/api/v1/login', ['email' => 'huda@alamal.ps', 'password' => 'password'])
                ->assertStatus(429), 'login_failed', $failed($huda));

        case 'login_failed of a switched-off user':
            $huda = member($owner);
            setOwnRow($huda, ['is_active' => false]);
            $browser = browser();

            return $own($huda, fn () => $browser->send('POST', '/api/v1/login', ['email' => 'huda@alamal.ps', 'password' => 'password'])
                ->assertStatus(422), 'login_failed', $failed($huda));

        case 'login_failed of a blocked company':
            $huda = member($owner);
            Tenant::query()->whereKey($tenant)->update(['status' => TenantStatus::Suspended]);
            $browser = browser();

            return $own($huda, fn () => $browser->send('POST', '/api/v1/login', ['email' => 'huda@alamal.ps', 'password' => 'password'])
                ->assertStatus(403), 'login_failed', $failed($huda));

        case 'login_failed of a wrong two-factor code':
            $huda = member($owner, twoFactor: true);
            $browser = signIn($huda);

            return $own($huda, fn () => $browser->send('POST', '/api/v1/two-factor-challenge', ['code' => '000000'])
                ->assertStatus(422), 'login_failed', $failed($huda));

        case 'login_failed of a pending user switched off before the code':
            $huda = member($owner, twoFactor: true);
            $browser = signIn($huda);
            setOwnRow($huda, ['is_active' => false]);

            return $own($huda, fn () => $browser->send('POST', '/api/v1/two-factor-challenge', ['code' => code()])
                ->assertUnauthorized(), 'login_failed', $failed($huda));

        case 'login_failed of a blocked company at the two-factor code':
            $huda = member($owner, twoFactor: true);
            $browser = signIn($huda);
            Tenant::query()->whereKey($tenant)->update(['status' => TenantStatus::Suspended]);

            return $own($huda, fn () => $browser->send('POST', '/api/v1/two-factor-challenge', ['code' => code()])
                ->assertStatus(403), 'login_failed', $failed($huda));

        case 'login_failed of a locked user at the current password':
            $huda = member($owner);
            $browser = signIn($huda);
            setOwnRow($huda, ['failed_login_count' => 5, 'locked_until' => now()->addMinutes(10)]);

            return $own($huda, fn () => $browser->send('PUT', '/api/v1/me/password', ['current_password' => 'password',
                'password' => NEW_PASSWORD, 'password_confirmation' => NEW_PASSWORD])->assertStatus(429), 'login_failed', $failed($huda));

        case 'login_failed of a wrong current password':
            $huda = member($owner);
            $browser = signIn($huda);

            return $own($huda, fn () => $browser->send('PUT', '/api/v1/me/password', ['current_password' => 'wrong',
                'password' => NEW_PASSWORD, 'password_confirmation' => NEW_PASSWORD])->assertStatus(422), 'login_failed', $failed($huda));

        case 'logout':
            $huda = member($owner);
            $browser = signIn($huda);

            return $own($huda, fn () => $browser->send('POST', '/api/v1/logout')->assertOk(), 'logout');

        case 'password_changed in «حسابي»':
            $huda = member($owner);
            $browser = signIn($huda);

            return $own($huda, fn () => $browser->send('PUT', '/api/v1/me/password', ['current_password' => 'password',
                'password' => NEW_PASSWORD, 'password_confirmation' => NEW_PASSWORD])->assertOk(), values: ['action' => 'password_changed']);

        case 'password_changed by the owner in the user form':
            $huda = member($owner);
            $desk = signIn($owner, TwoCompanies::PASSWORD);
            $body = ['name' => $huda->name, 'email' => $huda->email, 'role_id' => $huda->role_id, 'branch_id' => $huda->branch_id,
                'password' => NEW_PASSWORD, 'password_confirmation' => NEW_PASSWORD];

            return ['act' => fn () => $desk->send('PUT', "/api/v1/users/{$huda->id}", $body)->assertOk(), 'event' => 'updated',
                'actor' => $owner, 'subject' => $huda, 'tenant' => $tenant, 'values' => ['action' => 'password_changed']];

        case 'password_reset':
            $huda = member($owner);
            $token = Password::broker()->createToken($huda);
            $browser = browser();

            return $own($huda, fn () => $browser->send('POST', '/api/v1/reset-password', ['token' => $token, 'email' => $huda->email,
                'password' => NEW_PASSWORD, 'password_confirmation' => NEW_PASSWORD])->assertOk(), values: ['action' => 'password_reset']);

        case 'two_factor_on, the unconfirmed secret writing nothing':
            $huda = member($owner);
            $browser = signIn($huda);

            return $own($huda, function () use ($browser) {
                $key = $browser->send('POST', '/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk()->json('data.setup_key');
                $browser->send('POST', '/api/v1/me/two-factor/confirm', ['code' => code($key)])->assertOk();
            }, values: ['action' => 'two_factor_on']);

        case 'two_factor_off in «حسابي»':
            $huda = member($owner, twoFactor: true);
            $browser = signIn($huda);
            $browser->send('POST', '/api/v1/two-factor-challenge', ['code' => code()])->assertOk();

            return $own($huda, fn () => $browser->send('DELETE', '/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk(),
                values: ['action' => 'two_factor_off']);

        case 'two_factor_off by the owner\'s reset':
            $huda = member($owner, twoFactor: true);
            $desk = signIn($owner, TwoCompanies::PASSWORD);

            return ['act' => fn () => $desk->send('DELETE', "/api/v1/users/{$huda->id}/two-factor")->assertOk(), 'event' => 'updated',
                'actor' => $owner, 'subject' => $huda, 'tenant' => $tenant, 'values' => ['action' => 'two_factor_off']];

        case 'recovery_codes_regenerated':
            $huda = member($owner, twoFactor: true);
            $browser = signIn($huda);
            $browser->send('POST', '/api/v1/two-factor-challenge', ['code' => code()])->assertOk();

            return $own($huda, fn () => $browser->send('POST', '/api/v1/me/two-factor/recovery-codes', ['current_password' => 'password'])
                ->assertOk(), values: ['action' => 'recovery_codes_regenerated']);
    }

    throw new \LogicException("No scenario {$case}.");
}

it('SB-11 logs every security event', function (string $case) {
    $scenario = scenario($case);
    $after = lastLogId();

    ($scenario['act'])();

    $row = oneRowAfter($after);
    expect($row['event'])->toBe($scenario['event'])
        ->and($row['tenant_id'])->toBe($scenario['tenant'])
        ->and($row['user_id'])->toBe($scenario['actor']?->id)
        ->and($row['auditable_type'])->toBe($scenario['subject'] === null ? null : 'users')
        ->and($row['auditable_id'])->toBe($scenario['subject']?->id)
        ->and($row['old_values'])->toBeNull()
        ->and($row['new_values'])->toBe($scenario['values']);
})->with([
    'login with the password',
    'login with a two-factor code, the password step writing nothing',
    'login_failed of a wrong password',
    'login_failed of an unknown email',
    'login_failed of a locked user',
    'login_failed of a switched-off user',
    'login_failed of a blocked company',
    'login_failed of a wrong two-factor code',
    'login_failed of a pending user switched off before the code',
    'login_failed of a blocked company at the two-factor code',
    'login_failed of a locked user at the current password',
    'login_failed of a wrong current password',
    'logout',
    'password_changed in «حسابي»',
    'password_changed by the owner in the user form',
    'password_reset',
    'two_factor_on, the unconfirmed secret writing nothing',
    'two_factor_off in «حسابي»',
    'two_factor_off by the owner\'s reset',
    'recovery_codes_regenerated',
]);

it('SB-11 turning off a two-factor that was never on writes no row', function () {
    $owner = TwoCompanies::make()->a;
    $huda = member($owner);
    $browser = signIn($huda);
    $browser->send('POST', '/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk(); // an unconfirmed secret
    $after = lastLogId();

    $browser->send('DELETE', '/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk();
    signIn($owner, TwoCompanies::PASSWORD)->send('DELETE', "/api/v1/users/{$huda->id}/two-factor")->assertOk();

    expect(rowsAfter($after))->toHaveCount(1)->and(rowsAfter($after)[0]['event'])->toBe('login'); // the owner's sign-in only
});

it('SB-11 logs the platform owner\'s sign-in with no company', function () {
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => bcrypt('password')]);
    $browser = browser();
    $after = lastLogId();

    $browser->send('POST', '/api/v1/login', ['email' => 'owner@platform.test', 'password' => 'password'])->assertOk();

    $row = oneRowAfter($after);
    expect($row['event'])->toBe('login')->and($row['tenant_id'])->toBeNull()->and($row['user_id'])->toBe($id);
});

it('SB-11 the own profile and the email link each write one updated row', function () {
    $owner = TwoCompanies::make()->a;
    $huda = member($owner);
    setOwnRow($huda, ['phone' => '0599000000']);
    $browser = signIn($huda);

    $after = lastLogId();
    $browser->send('PUT', '/api/v1/me', ['name' => 'هدى سالم', 'phone' => '0599000000'])->assertOk();
    $row = oneRowAfter($after);
    expect($row)->toMatchArray(['event' => 'updated', 'tenant_id' => $owner->tenant_id, 'user_id' => $huda->id,
        'auditable_type' => 'users', 'auditable_id' => $huda->id])
        ->and($row['old_values'])->toBe(['name' => $huda->name])
        ->and($row['new_values'])->toBe(['name' => 'هدى سالم']); // the phone did not change

    // Saved again unchanged: no row.
    $after = lastLogId();
    $browser->send('PUT', '/api/v1/me', ['name' => 'هدى سالم'])->assertOk();
    expect(rowsAfter($after))->toBe([]);

    // The email link (public): the row names nobody, as no route user is signed in by it.
    setOwnRow($huda, ['email_verified_at' => null]);
    $link = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $huda->id, 'hash' => sha1($huda->email)]);
    $after = lastLogId();
    browser()->send('GET', $link)->assertRedirect(Browser::frontend().'/?verified=1');
    $row = oneRowAfter($after);
    expect($row)->toMatchArray(['event' => 'updated', 'tenant_id' => $owner->tenant_id, 'user_id' => null,
        'auditable_type' => 'users', 'auditable_id' => $huda->id])
        ->and($row['old_values'])->toBe(['email_verified_at' => null])
        ->and($row['new_values'])->toBe(['email_verified_at' => now()->toJSON()]);

    // A second click keeps the first time and writes nothing.
    $after = lastLogId();
    browser()->send('GET', $link)->assertRedirect(Browser::frontend().'/?verified=1');
    expect(rowsAfter($after))->toBe([]);
});

it('SB-11 a rolled-back security action leaves no row', function () {
    $owner = TwoCompanies::make()->a;
    $huda = member($owner);
    $browser = signIn($huda);
    $after = lastLogId();

    // The password change fails after its audit row is written: the row goes with it.
    DB::listen(function ($query) {
        if (str_contains($query->sql, 'delete from `sessions`')) {
            throw new \RuntimeException('sessions table down');
        }
    });
    $browser->send('PUT', '/api/v1/me/password', ['current_password' => 'password',
        'password' => NEW_PASSWORD, 'password_confirmation' => NEW_PASSWORD])->assertStatus(500);

    expect(rowsAfter($after))->toBe([]);
});
