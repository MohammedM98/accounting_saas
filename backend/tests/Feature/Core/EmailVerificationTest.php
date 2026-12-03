<?php

namespace Tests\Feature\Core\EmailVerification;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;
use function Pest\Laravel\travel;

/*
| The email link of S1-02 and S1-06 (docs/packages/PK-01.md, PK-01-P3-04): GET /api/v1/email/verify/{id}/{hash},
| public and signed for 60 minutes, sets email_verified_at and sends the browser to the frontend
| (`/?verified=1`, or `/?verified=0` for a link it did not use, decision 46);
| POST /api/v1/email/verification-notification queues the email again, 3 per 15 minutes per user.
| Verifying never blocks use (screens S1, point 7). The queue runs sync and the mailer is the array
| one in tests, so a sent email is read back from the transport.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-03 10:00:00'));
afterEach(fn () => app(TenantContext::class)->clear());

function unverified(string $email = 'sami@alamal.ps'): User
{
    $tenant = Tenant::factory()->create(['name' => 'شركة الأمل للتجارة']);

    return app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create(['email' => $email]));
}

/** @param  array<string, mixed>  $attributes */
function colleagueOf(User $user, array $attributes = []): User
{
    return app(TenantContext::class)->run($user->tenant_id ?? throw new \LogicException('A company user.'),
        fn () => User::factory()->create($attributes));
}

/** The link as the email builds it. */
function link(User $user, ?string $hash = null, int $minutes = 60): string
{
    return URL::temporarySignedRoute('verification.verify', now()->addMinutes($minutes),
        ['id' => $user->id, 'hash' => $hash ?? sha1($user->email)]);
}

function verifiedAt(User $user): ?string
{
    return User::forSignIn()->findOrFail($user->id)->email_verified_at?->toDateTimeString();
}

/** @return Collection<int, SentMessage> */
function sentMail(): Collection
{
    $transport = Mail::mailer()->getSymfonyTransport();
    assert($transport instanceof ArrayTransport);

    return $transport->messages();
}

/** The verify link inside a sent email. */
function linkIn(SentMessage $sent): string
{
    $message = $sent->getOriginalMessage();
    assert($message instanceof Email);
    preg_match('/href="([^"]+\/api\/v1\/email\/verify\/[^"]+)"/', html_entity_decode((string) $message->getHtmlBody()), $match);

    return $match[1] ?? '';
}

/** Where the link sends the browser: verified, or the link was not used (decision 46). */
function frontend(bool $verified = true): string
{
    return config('cors.allowed_origins')[0].'/?verified='.($verified ? '1' : '0');
}

it('a signed link sets email_verified_at and redirects', function () {
    $sami = unverified();

    $response = get(link($sami))->assertStatus(302)->assertRedirect(frontend());

    expect($response->getContent())->toBe('')
        ->and(verifiedAt($sami))->toBe('2026-12-03 10:00:00');
});

it('a second click keeps the first time', function () {
    $sami = unverified();
    get(link($sami))->assertStatus(302);
    travel(5)->minutes();

    get(link($sami))->assertStatus(302)->assertRedirect(frontend());

    expect(verifiedAt($sami))->toBe('2026-12-03 10:00:00');
});

it('works without a session and whoever is signed in', function () {
    $sami = unverified();
    $lina = colleagueOf($sami);

    actingAs($lina, 'web')->get(link($sami))->assertStatus(302);

    expect(verifiedAt($sami))->toBe('2026-12-03 10:00:00')
        ->and(verifiedAt($lina))->toBeNull();
});

it('a changed or expired link redirects to verified=0 and writes nothing', function () {
    $sami = unverified();
    $lina = colleagueOf($sami, ['email' => 'lina@alamal.ps']);
    $good = link($sami);

    $changed = [
        'another id' => str_replace("/verify/{$sami->id}/", "/verify/{$lina->id}/", $good),
        'another hash' => str_replace(sha1('sami@alamal.ps'), sha1('lina@alamal.ps'), $good),
        'a later expiry' => preg_replace('/expires=(\d+)/', 'expires='.now()->addDays(1)->getTimestamp(), $good),
        'no signature' => preg_replace('/&?signature=[0-9a-f]+/', '', $good),
        // Signed by the app, but the hash is not of the user's current email (an email changed since).
        'an earlier email' => link($sami, sha1('old@alamal.ps')),
        // Signed by the app, but the id is no user.
        // A link cut or changed by a mail client.
        'an id that is not a number' => str_replace("/verify/{$sami->id}/", "/verify/{$sami->id}x/", $good),
        'no such user' => URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $lina->id + 1000, 'hash' => sha1('ghost@alamal.ps')]),
    ];
    foreach ($changed as $case => $url) {
        expect($url)->not->toBe($good, $case);
        // A browser never sees a JSON error, whatever it asks for (decision 46).
        foreach ([[], ['Accept' => 'application/json']] as $headers) {
            $response = get((string) $url, $headers)->assertStatus(302)->assertRedirect(frontend(false));
            expect($response->getContent())->toBe('', $case);
        }
    }

    // Past its 60 minutes.
    $late = link($sami);
    travel(61)->minutes();
    get($late)->assertStatus(302)->assertRedirect(frontend(false));

    expect(verifiedAt($sami))->toBeNull()->and(verifiedAt($lina))->toBeNull();
});

it('resend queues the email again with a link that verifies', function () {
    $sami = unverified();

    actingAs($sami, 'web')->postJson('/api/v1/email/verification-notification')
        ->assertOk()->assertExactJson(['data' => ['sent' => true]]);

    expect(sentMail())->toHaveCount(1);
    $email = sentMail()->sole()->getOriginalMessage();
    assert($email instanceof Email);
    expect($email->getTo()[0]->getAddress())->toBe('sami@alamal.ps')
        ->and($email->getSubject())->toBe(__('mail.verify.subject', [], 'ar'));

    Auth::forgetGuards();
    get(linkIn(sentMail()->sole()))->assertStatus(302)->assertRedirect(frontend());
    expect(verifiedAt($sami))->toBe('2026-12-03 10:00:00');
});

it('resend sends nothing for an email already verified', function () {
    $sami = unverified();
    get(link($sami))->assertStatus(302);

    // The user as the next request reads it from the session.
    actingAs(User::forSignIn()->findOrFail($sami->id), 'web')->postJson('/api/v1/email/verification-notification')
        ->assertOk()->assertExactJson(['data' => ['sent' => true]]);

    expect(sentMail())->toHaveCount(0);
});

it('resend is limited to 3 in 15 minutes', function () {
    $sami = unverified();
    $resend = fn () => actingAs($sami, 'web')->postJson('/api/v1/email/verification-notification');

    for ($i = 0; $i < 3; $i++) {
        $resend()->assertOk();
    }
    $resend()->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertHeader('Retry-After');
    expect(sentMail())->toHaveCount(3);

    travel(15)->minutes();
    $resend()->assertOk();
    expect(sentMail())->toHaveCount(4);
});

it('resend needs a session', function () {
    postJson('/api/v1/email/verification-notification')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
});
