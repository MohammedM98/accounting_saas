<?php

namespace Tests\Unit\Core\RegistrationService;

use App\Modules\Core\Abilities;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

use function Pest\Laravel\freezeTime;

/*
| RegistrationService::register (docs/packages/PK-01.md section 1): one transaction for the company,
| its currencies, its default branch, its owner and every part of config/registration.php, run as
| the new company; the verification email is queued only once that transaction has committed.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** What a part of config/registration.php saw when it ran. */
final class Seen
{
    /** @var list<array<string, mixed>> */
    public static array $calls = [];
}

/** A later package's part: records where it ran. */
final class RecordingPart
{
    public function __invoke(Tenant $tenant, User $owner): void
    {
        Seen::$calls[] = ['part' => self::class, 'level' => DB::transactionLevel(), 'company' => app(TenantContext::class)->id(),
            'tenant' => $tenant->id, 'owner' => $owner->id, 'rows' => DB::table('currencies')->where('tenant_id', $tenant->id)->count()];
    }
}

final class SecondPart
{
    public function __invoke(Tenant $tenant, User $owner): void
    {
        Seen::$calls[] = ['part' => self::class];
    }
}

final class FailingPart
{
    public function __invoke(Tenant $tenant, User $owner): void
    {
        throw new RuntimeException('a later package fails');
    }
}

/** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
function input(string $email = 'owner@alamal.ps'): array
{
    return [
        ['name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي', 'email' => $email, 'password' => 'amal2026pass'],
    ];
}

/** @return array<string, int> */
function rowCounts(): array
{
    return collect(['tenants', 'currencies', 'branches', 'roles', 'permissions', 'users'])->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
}

it('leaves no row when a part fails', function () {
    Notification::fake();
    config(['registration.parts' => [RecordingPart::class, FailingPart::class]]);

    expect(fn () => app(RegistrationService::class)->register(...input()))->toThrow(RuntimeException::class, 'a later package fails')
        ->and(rowCounts())->toBe(['tenants' => 0, 'currencies' => 0, 'branches' => 0, 'roles' => 0, 'permissions' => 0, 'users' => 0])
        ->and(app(TenantContext::class)->has())->toBeFalse();
    Notification::assertNothingSent();
});

it('writes the four roles before the owner, who gets the role owner', function () {
    Notification::fake();
    $inserts = [];
    DB::listen(function ($query) use (&$inserts) {
        if (preg_match('/^insert into `(roles|permissions|users)`/', $query->sql, $table) === 1) {
            $inserts[] = $table[1];
        }
    });

    $owner = app(RegistrationService::class)->register(...input());

    // The PK-02 users check refuses a company user without a role, so the roles come first.
    expect(array_values(array_unique($inserts)))->toBe(['roles', 'permissions', 'users']);
    app(TenantContext::class)->run((int) $owner->tenant_id, function () use ($owner) {
        expect($owner->role?->key)->toBe('owner');
        $roles = Role::with('permissions')->orderBy('id')->get();
        expect($roles->pluck('key')->all())->toBe(Abilities::roles())
            ->and($roles->map(fn (Role $role) => $role->permissions->pluck('ability')->all())->all())
            ->toBe(array_map(fn (string $key) => Abilities::forRole($key), Abilities::roles()));
    });
});

it('runs every part of config/registration.php in the same transaction', function () {
    Notification::fake();
    Seen::$calls = [];
    config(['registration.parts' => [RecordingPart::class, SecondPart::class]]);
    $outer = DB::transactionLevel();

    $owner = app(RegistrationService::class)->register(...input());

    expect(Seen::$calls)->toBe([
        ['part' => RecordingPart::class, 'level' => $outer + 1, 'company' => $owner->tenant_id, 'tenant' => $owner->tenant_id, 'owner' => $owner->id, 'rows' => 3],
        ['part' => SecondPart::class],
    ])->and(app(TenantContext::class)->has())->toBeFalse();
});

it('queues the verification email only after the transaction commits', function () {
    freezeTime();
    $transport = Mail::mailer()->getSymfonyTransport();
    expect($transport)->toBeInstanceOf(ArrayTransport::class);
    $sent = fn () => $transport instanceof ArrayTransport ? $transport->messages() : collect();

    // Called inside a caller's transaction, the email waits for that one too (the queue runs sync in tests).
    $owner = DB::transaction(function () use ($sent) {
        $owner = app(RegistrationService::class)->register(...input());
        expect($sent())->toHaveCount(0);

        return $owner;
    });

    expect($sent())->toHaveCount(1);
    $message = $sent()->sole()->getOriginalMessage();
    preg_match('/href="([^"]+\/api\/v1\/email\/verify\/[^"]+)"/', html_entity_decode((string) $message->getHtmlBody()), $match);
    $link = $match[1] ?? '';
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

    expect($message->getTo()[0]->getAddress())->toBe('owner@alamal.ps')
        ->and($message->getSubject())->toBe(__('mail.verify.subject', [], 'ar'))
        ->and(parse_url($link, PHP_URL_PATH))->toBe("/api/v1/email/verify/{$owner->id}/".sha1('owner@alamal.ps'))
        ->and((int) $query['expires'])->toBe(now()->addMinutes(60)->getTimestamp())
        ->and($query)->toHaveKey('signature');
});

it('answers email_taken when the email is taken between the form check and the insert', function () {
    Notification::fake();
    app(RegistrationService::class)->register(...input());
    $before = rowCounts();

    $refused = null;
    try {
        app(RegistrationService::class)->register(...input('Owner@AlAmal.ps'));
    } catch (ApiException $e) {
        $refused = [$e->errorCode, $e->status, array_keys($e->errors)];
    }
    expect($refused)->toBe(['email_taken', 422, ['user.email']])
        ->and(rowCounts())->toBe($before);
});
