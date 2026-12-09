<?php

namespace Tests\Feature\Core\PasswordReset;

use App\Modules\Core\Jobs\SendPasswordResetLink;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AccountService;
use App\Modules\Core\Services\UserService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\HashManager;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Support\Browser;

use function Pest\Laravel\travel;
use function Pest\Laravel\withServerVariables;

/*
| Password reset by email (S1-03, S1-04; docs/packages/PK-02.md PK-02-P3-03). POST
| /api/v1/forgot-password answers the same bytes whatever the email, and a queued job looks the user
| up, writes the hashed token and mails the link; POST /api/v1/reset-password takes a token less
| than 60 minutes old, once, sets the password, ends every session and clears the lockout. A wrong,
| used or expired link is validation_failed on token (screens S1, point 4). The queue runs sync and
| the mailer is the array one in tests, so the link is read back from the sent email.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-03 09:00:00'));
afterEach(function () {
    app()['env'] = 'testing';
    app(TenantContext::class)->clear();
});

/** A user of a new company, with the password "password". */
function sami(string $email = 'sami@alamal.ps', bool $active = true): User
{
    $tenant = Tenant::factory()->create(['name' => 'شركة الأمل للتجارة']);

    return app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create(['email' => $email, 'is_active' => $active]));
}

function stored(User $user): User
{
    return User::forSignIn()->findOrFail($user->id);
}

/** @return TestResponse<Response> sent as an API client, without the Origin a Browser left on the test case */
function forgot(string $email, string $ip = '10.0.0.1'): TestResponse
{
    return withServerVariables(['REMOTE_ADDR' => $ip])->flushHeaders()->postJson('/api/v1/forgot-password', ['email' => $email]);
}

/**
 * @param  array<string, mixed>  $changes
 * @return TestResponse<Response>
 */
function reset(string $token, string $email, array $changes = [], string $ip = '10.0.0.1'): TestResponse
{
    return withServerVariables(['REMOTE_ADDR' => $ip])->flushHeaders()->postJson('/api/v1/reset-password', [...['token' => $token,
        'email' => $email, 'password' => 'New-Pass-2026', 'password_confirmation' => 'New-Pass-2026'], ...$changes]);
}

/** @return Collection<int, SentMessage> */
function sentMail(): Collection
{
    $transport = Mail::mailer()->getSymfonyTransport();
    assert($transport instanceof ArrayTransport);

    return $transport->messages();
}

/** @return array{token: string, email: string, url: string} the link of the last email sent */
function lastLink(): array
{
    $message = sentMail()->last()?->getOriginalMessage();
    assert($message instanceof Email);
    preg_match('/href="([^"]+\/reset-password\?token=([^&"]+)&email=([^&"]+))"/', html_entity_decode((string) $message->getHtmlBody()), $match);

    return ['token' => $match[2] ?? '', 'email' => urldecode($match[3] ?? ''), 'url' => $match[1] ?? ''];
}

function tokenRows(): int
{
    return DB::table('password_reset_tokens')->count();
}

/** @param  TestResponse<Response>  $response */
function refusedToken(TestResponse $response): void
{
    $response->assertStatus(422)->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.token.0', __('passwords.token', [], 'ar'));
}

/** A browser on the frontend, signed in as $user. */
function phone(User $user, bool $remember = false): Browser
{
    config(['session.driver' => 'database']);
    app()['env'] = 'local';
    $browser = new Browser(Browser::frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $browser->send('POST', '/api/v1/login', ['email' => $user->email, 'password' => 'password', 'remember' => $remember])->assertOk();

    return $browser;
}

it('Given an email no user has, when the user sends it, then the same success text shows and no password_reset_tokens row is written', function () {
    sami();

    forgot('nobody@alamal.ps')->assertOk()->assertExactJson(['data' => ['sent' => true]]);

    expect(tokenRows())->toBe(0)->and(sentMail())->toHaveCount(0);
});

it('Given a known email, when the user sends it, then a token row is written and the email holds a link valid for 60 minutes', function () {
    $sami = sami();

    forgot('Sami@AlAmal.PS')->assertOk()->assertExactJson(['data' => ['sent' => true]]);

    $row = DB::table('password_reset_tokens')->sole();
    $link = lastLink();
    $message = sentMail()->sole()->getOriginalMessage();
    assert($message instanceof Email);
    expect($row->email)->toBe('sami@alamal.ps')
        ->and($link['token'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($row->token)->not->toBe($link['token'])             // stored hashed
        ->and(Hash::check($link['token'], $row->token))->toBeTrue()
        ->and($link['email'])->toBe('sami@alamal.ps')
        ->and($link['url'])->toStartWith(Browser::frontend().'/reset-password?token=')
        ->and($message->getTo()[0]->getAddress())->toBe('sami@alamal.ps')
        ->and($message->getSubject())->toBe(__('mail.reset.subject', [], 'ar'))
        ->and((string) $message->getHtmlBody())->toContain(__('mail.reset.expires', ['minutes' => 60], 'ar'));

    // Still good after 59 minutes.
    travel(59)->minutes();
    reset($link['token'], $link['email'])->assertOk()->assertExactJson(['data' => ['reset' => true]]);
    expect(Hash::check('New-Pass-2026', stored($sami)->password))->toBeTrue();
});

it('Given three requests for one email in 15 minutes, when a fourth is sent, then it is refused with too_many_attempts', function () {
    sami();

    for ($i = 0; $i < 3; $i++) {
        forgot('sami@alamal.ps', "10.0.0.{$i}")->assertOk();
    }
    forgot('SAMI@alamal.ps', '10.0.0.9')->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertHeader('Retry-After');
    forgot('nobody@alamal.ps')->assertOk(); // another email

    travel(15)->minutes();
    forgot('sami@alamal.ps')->assertOk();
});

it('answers an unknown email byte-for-byte as a known one, and looks the user up in a queued job after the answer', function () {
    sami();
    sami('off@alamal.ps', active: false);

    $queue = Queue::getFacadeRoot();
    Queue::fake();
    $known = forgot('sami@alamal.ps')->assertOk();
    $unknown = forgot('nobody@alamal.ps')->assertOk();
    $off = forgot('off@alamal.ps')->assertOk();

    expect($unknown->getContent())->toBe($known->getContent())->and($off->getContent())->toBe($known->getContent())
        ->and(tokenRows())->toBe(0);
    Queue::assertPushed(SendPasswordResetLink::class, 3);

    // Run for real, a switched-off user gets no token and no email either.
    Queue::swap($queue);
    forgot('off@alamal.ps', '10.0.0.2')->assertOk();
    expect(tokenRows())->toBe(0)->and(sentMail())->toHaveCount(0);
});

it('Given a valid link, when the user saves a strong password, then they reach S1-01 with the notice, and a browser that was signed in as them gets 401 on its next call', function () {
    $sami = sami();
    $phone = phone($sami);
    $phone->send('GET', '/api/v1/me')->assertOk();
    forgot('sami@alamal.ps')->assertOk();
    $link = lastLink();

    reset($link['token'], $link['email'])->assertOk()->assertExactJson(['data' => ['reset' => true]]);

    $phone->send('GET', '/api/v1/me')->assertUnauthorized();
    expect(tokenRows())->toBe(0)
        ->and(Hash::check('New-Pass-2026', stored($sami)->password))->toBeTrue();
    withServerVariables([])->flushHeaders()->postJson('/api/v1/login', ['email' => 'sami@alamal.ps', 'password' => 'password'])->assertStatus(422);
});

it('Given a link older than 60 minutes, when the user saves, then it is refused with validation_failed on token and the link to S1-03 shows', function () {
    $sami = sami();
    forgot('sami@alamal.ps')->assertOk();
    $link = lastLink();

    travel(61)->minutes();
    refusedToken(reset($link['token'], $link['email']));

    expect(Hash::check('password', stored($sami)->password))->toBeTrue();
});

it('Given a link already used once, when it is used again, then it is refused the same way', function () {
    sami();
    forgot('sami@alamal.ps')->assertOk();
    $link = lastLink();
    reset($link['token'], $link['email'])->assertOk();

    refusedToken(reset($link['token'], $link['email'], ['password' => 'New-Pass-2027', 'password_confirmation' => 'New-Pass-2027']));
});

it('a reset ends every session and clears the lockout', function () {
    $sami = sami();
    $laptop = phone($sami);
    $phone = phone($sami, remember: true);
    $token = stored($sami)->remember_token;
    User::forSignIn()->whereKey($sami->id)->update(['failed_login_count' => 5, 'locked_until' => now()->addMinutes(15)]);
    forgot('sami@alamal.ps')->assertOk();
    $link = lastLink();

    reset($link['token'], $link['email'])->assertOk();

    expect(DB::table('sessions')->where('user_id', $sami->id)->count())->toBe(0)
        ->and(stored($sami)->failed_login_count)->toBe(0)
        ->and(stored($sami)->locked_until)->toBeNull()
        ->and(stored($sami)->remember_token)->not->toBe($token);
    $laptop->send('GET', '/api/v1/me')->assertUnauthorized();
    unset($phone->cookies[config('session.cookie')]); // the remember-me cookie alone signs nobody in
    $phone->send('GET', '/api/v1/me')->assertUnauthorized();
    // No longer locked: the new password signs in at once.
    $desk = new Browser(Browser::frontend());
    $desk->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $desk->send('POST', '/api/v1/login', ['email' => 'sami@alamal.ps', 'password' => 'New-Pass-2026'])->assertOk();
});

it('refuses a wrong token, a token of another email, an earlier link, an unknown email and a switched-off user on token, and a weak password with password_weak', function () {
    $sami = sami();
    sami('lina@alamal.ps');
    forgot('lina@alamal.ps')->assertOk();
    $lina = lastLink();
    forgot('sami@alamal.ps')->assertOk();
    $first = lastLink();
    forgot('sami@alamal.ps', '10.0.0.2')->assertOk(); // a new link replaces the earlier one
    $link = lastLink();

    refusedToken(reset(str_repeat('a', 64), 'sami@alamal.ps'));
    refusedToken(reset($lina['token'], 'sami@alamal.ps'));
    refusedToken(reset($first['token'], 'sami@alamal.ps', ip: '10.0.0.3'));
    refusedToken(reset($link['token'], 'nobody@alamal.ps'));
    reset($link['token'], 'sami@alamal.ps', ['password' => 'short', 'password_confirmation' => 'short'], '10.0.0.4')
        ->assertStatus(422)->assertJsonPath('code', 'password_weak')->assertJsonStructure(['errors' => ['password']]);
    reset('', 'not-an-email', ip: '10.0.0.4')->assertStatus(422)->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['token', 'email']]);

    User::forSignIn()->whereKey($sami->id)->update(['is_active' => false]);
    refusedToken(reset($link['token'], 'sami@alamal.ps', ip: '10.0.0.5'));
    expect(Hash::check('password', stored($sami)->password))->toBeTrue()->and(tokenRows())->toBe(2);
});

it('every reset checks exactly one hash, so the time of a refusal does not say whether the email has an account or a link', function () {
    sami();
    sami('lina@alamal.ps');
    forgot('lina@alamal.ps')->assertOk();
    Hash::swap(new class(app()) extends HashManager
    {
        public int $checks = 0;

        /** @param  array<string, mixed>  $options */
        public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = []): bool
        {
            $this->checks++;

            return parent::check($value, $hashedValue, $options);
        }
    });

    foreach (['nobody@alamal.ps', 'sami@alamal.ps', 'lina@alamal.ps'] as $email) { // no user; no link; a link and a wrong token
        $before = Hash::getFacadeRoot()->checks;
        refusedToken(reset(str_repeat('a', 64), $email));
        expect(Hash::getFacadeRoot()->checks - $before)->toBe(1, $email);
    }
});

// Findings 2 and 3 of the whole-repo audit (docs/review/audit-pk00-pk04/report.md).

it('a reset link stops working after the password is changed in My account', function () {
    $sami = sami();
    forgot('sami@alamal.ps')->assertOk();
    $link = lastLink();

    app(AccountService::class)->changePassword(stored($sami), 'Own-Pass-2026');

    refusedToken(reset($link['token'], $link['email']));
    expect(Hash::check('Own-Pass-2026', stored($sami)->password))->toBeTrue()->and(tokenRows())->toBe(0);
});

it('a reset link stops working after an owner sets a new password for the user', function () {
    $sami = sami();
    forgot('sami@alamal.ps')->assertOk();
    $link = lastLink();

    app(TenantContext::class)->run((int) $sami->tenant_id, function () use ($sami) {
        User::factory()->role('owner')->create(['email' => 'owner@alamal.ps']); // V-32: the company keeps an owner
        app(UserService::class)->update(stored($sami), ['password' => 'Owner-Set-2026']);
    });

    refusedToken(reset($link['token'], $link['email']));
    expect(Hash::check('Owner-Set-2026', stored($sami)->password))->toBeTrue()->and(tokenRows())->toBe(0);
});

it('an accented or invisible-character variant of an email is refused, so it cannot pass the per-email limits', function (string $variant) {
    sami();
    $refused = fn (TestResponse $response) => $response->assertStatus(422)->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.email.0', __('validation.custom.email.ascii', [], 'ar'));

    $refused(forgot($variant));
    $refused(reset(str_repeat('a', 64), $variant));
    $refused(withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->flushHeaders()->postJson('/api/v1/login', ['email' => $variant, 'password' => 'password']));

    // Nor can an account be made with one, which then could not sign in.
    withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->flushHeaders()->postJson('/api/v1/register', [
        'company' => ['name' => 'شركة النور', 'base_currency_code' => 'ILS'],
        'user' => ['name' => 'نور', 'email' => $variant, 'password' => 'noor2026pass', 'password_confirmation' => 'noor2026pass'],
    ])->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonPath('errors', fn (array $errors) => $errors['user.email'][0] === __('validation.custom.user.email.ascii', [], 'ar'));

    expect(tokenRows())->toBe(0)->and(sentMail())->toHaveCount(0);
})->with([
    'an accent' => 'sámi@alamal.ps',
    'a soft hyphen' => "sa\u{00AD}mi@alamal.ps",
]);

it('a reset link stops working after an owner changes the user\'s email, so a new user of the old address cannot use it', function () {
    $sami = sami();
    forgot('sami@alamal.ps')->assertOk();
    $link = lastLink();

    app(TenantContext::class)->run((int) $sami->tenant_id, function () use ($sami) {
        User::factory()->role('owner')->create(['email' => 'owner@alamal.ps']); // V-32: the company keeps an owner
        app(UserService::class)->update(stored($sami), ['email' => 'sami.k@alamal.ps']);
        User::factory()->create(['email' => 'sami@alamal.ps']); // the old address given to someone else
    });

    refusedToken(reset($link['token'], $link['email']));
    expect(tokenRows())->toBe(0);
});

// AUDIT-FX-02: a link asked for before a password change is not written when its job runs after it.

it('a reset link asked for before the password is changed in My account is not sent when its job runs after the change', function () {
    $sami = sami();
    $job = new SendPasswordResetLink('sami@alamal.ps'); // asked for now, still waiting in the queue
    travel(1)->seconds();

    app(AccountService::class)->changePassword(stored($sami), 'Own-Pass-2026');
    travel(1)->seconds();
    app()->call([$job, 'handle']);

    expect(tokenRows())->toBe(0)->and(sentMail())->toHaveCount(0);
});

it('a reset link asked for before the password is reset by an earlier link is not sent when its job runs after the reset', function () {
    sami();
    forgot('sami@alamal.ps')->assertOk();
    $link = lastLink();
    $job = new SendPasswordResetLink('sami@alamal.ps');
    travel(1)->seconds();

    reset($link['token'], $link['email'])->assertOk();
    travel(1)->seconds();
    app()->call([$job, 'handle']);

    expect(tokenRows())->toBe(0)->and(sentMail())->toHaveCount(1);
});

it('a reset link asked for after the password change is still sent', function () {
    $sami = sami();
    app(AccountService::class)->changePassword(stored($sami), 'Own-Pass-2026');
    travel(1)->seconds();

    forgot('sami@alamal.ps')->assertOk();

    expect(tokenRows())->toBe(1)->and(sentMail())->toHaveCount(1);
});

it('a reset job that waited in the queue longer than a link lives is not sent', function () {
    sami();
    $job = new SendPasswordResetLink('sami@alamal.ps');
    travel((int) config('auth.passwords.users.expire') + 1)->minutes();

    app()->call([$job, 'handle']);

    expect(tokenRows())->toBe(0)->and(sentMail())->toHaveCount(0);
});

it('a reset link asked for before the password change is not sent when the cache is Redis, as on the server', function () {
    config(['cache.default' => 'redis']); // Redis hands a number back as a string
    $sami = sami();
    $job = new SendPasswordResetLink('sami@alamal.ps');
    travel(1)->seconds();

    try {
        app(AccountService::class)->changePassword(stored($sami), 'Own-Pass-2026');
        travel(1)->seconds();
        app()->call([$job, 'handle']);

        expect(tokenRows())->toBe(0)->and(sentMail())->toHaveCount(0);
    } finally {
        Cache::store('redis')->forget('password-changed|sami@alamal.ps');
    }
});
