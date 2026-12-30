<?php

namespace Tests\Feature\Core\Users;

use App\Modules\Core\Abilities;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\User;
use App\Modules\Core\Notifications\VerifyEmail;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Core\Services\UserService;
use App\Modules\Platform\Models\Plan;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Browser;
use Tests\Support\Locks;
use Tests\Support\Subscriptions;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;

/*
| The users of a company (S1-08, S1-09; docs/packages/PK-02.md PK-02-P3-02): list, show, add,
| edit, switch off and on, reset a lost two-factor, all on users.manage; the accountant (audit.view)
| reads the list as id and name only. V-32: the email is unique on the platform, the registering
| owner keeps the role owner and stays active, and a company always keeps an active owner. A new
| password or a switch-off ends that user's sessions and their remember-me cookie (SB-07). The audit
| rows are PK-03's, the plan limit PK-10's.
*/

uses(RefreshDatabase::class);

afterEach(function () {
    app()['env'] = 'testing';
    app(TenantContext::class)->clear();
});

/** A user of the company of $owner with the role $key, written as that company. */
/** @param  array<string, mixed>  $attributes */
function member(User $owner, string $key = 'viewer', array $attributes = []): User
{
    return app(TenantContext::class)->run((int) $owner->tenant_id, fn () => User::factory()->role($key)->create($attributes));
}

/** The id of the role $key, or of the default branch, of the company of $user. */
function roleOf(User $user, string $key): int
{
    return app(TenantContext::class)->run((int) $user->tenant_id, fn () => (int) Role::where('key', $key)->value('id'));
}

function branchOf(User $user): int
{
    return app(TenantContext::class)->run((int) $user->tenant_id, fn () => (int) Branch::where('is_default', true)->value('id'));
}

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed> the body of a valid new user of the company of $owner
 */
function layla(User $owner, array $changes = []): array
{
    return [...['name' => 'ليلى حداد', 'email' => 'Layla@AlAmal.ps', 'phone' => '0599111222',
        'role_id' => roleOf($owner, 'accountant'), 'branch_id' => branchOf($owner),
        'password' => 'Layla-Pass-2026', 'password_confirmation' => 'Layla-Pass-2026'], ...$changes];
}

/** Calls as $user, with no guard left from an earlier call. */
function signedAs(User $user): mixed
{
    Auth::forgetGuards();

    return actingAs($user, 'web');
}

/** A user read again past the company scope, as the database holds it. */
function stored(User $user): User
{
    return User::forSignIn()->findOrFail($user->id);
}

/** @return int the user's rows of the sessions table */
function sessionsOf(User $user): int
{
    return DB::table('sessions')->where('user_id', $user->id)->count();
}

/**
 * Sessions kept in the database and CSRF checked, as on a server (tests/Support/Browser.php); the
 * owner then calls through a browser too.
 */
function server(): void
{
    config(['session.driver' => 'database']);
    app()['env'] = 'local';
}

/** A browser on the frontend, signed in as $user ("password" is the factory's). */
function phone(User $user, bool $remember = false, string $password = 'password'): Browser
{
    $browser = new Browser(Browser::frontend());
    $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
    $browser->send('POST', '/api/v1/login', ['email' => $user->email, 'password' => $password, 'remember' => $remember])->assertOk();

    return $browser;
}

/** The registering owner's browser (TwoCompanies registers them with this password). */
function desk(User $owner): Browser
{
    return phone($owner, password: 'Nour-Trade-2026!');
}

/** @param  TestResponse<Response>  $response */
function refusedWith(TestResponse $response, int $status, string $code): void
{
    $response->assertStatus($status)->assertJsonPath('code', $code);
}

it('V-32 keeps emails unique, the owner in place and the plan limit', function () {
    $companies = TwoCompanies::make();
    $owner = $companies->a;
    $count = fn () => User::forSignIn()->where('tenant_id', $owner->tenant_id)->count();

    // An email used in another company, in any case.
    foreach (['owner@b.test', 'OWNER@B.test'] as $email) {
        refusedWith(signedAs($owner)->postJson('/api/v1/users', layla($owner, ['email' => $email])), 422, 'email_taken');
    }
    expect($count())->toBe(1);

    // The registering owner is never switched off, nor given another role.
    refusedWith(signedAs($owner)->postJson("/api/v1/users/{$owner->id}/deactivate"), 409, 'last_owner');
    refusedWith(signedAs($owner)->putJson("/api/v1/users/{$owner->id}", [...layla($owner), 'email' => $owner->email,
        'role_id' => roleOf($owner, 'viewer'), 'password' => null, 'password_confirmation' => null]), 409, 'last_owner');
    expect(stored($owner)->is_active)->toBeTrue()->and(stored($owner)->role_id)->toBe(roleOf($owner, 'owner'));

    // A third user on a plan with max_users = 2: refused, nothing written.
    Subscriptions::onPlan($owner, Plan::factory()->create(['max_users' => 2]));
    member($owner, 'accountant');
    // Decision 100's order: the company's tenants row FOR SHARE, then the users FOR UPDATE.
    Locks::assertCompanyFirst(Locks::during(fn () => refusedWith(signedAs($owner)->postJson('/api/v1/users', layla($owner)), 409, 'plan_limit_reached')), 'users');
    expect($count())->toBe(2);
});

it('V-32 a second owner cannot change the registering owner\'s email or password (decision 51), nor the registering owner in the user form (decision 62)', function () {
    $owner = TwoCompanies::make()->a;
    $second = member($owner, 'owner');
    $body = ['name' => 'سامي خليل', 'email' => 'owner@a.test', 'role_id' => roleOf($owner, 'owner')];

    refusedWith(signedAs($second)->putJson("/api/v1/users/{$owner->id}", [...$body, 'email' => 'second@alamal.ps']), 409, 'last_owner');
    refusedWith(signedAs($second)->putJson("/api/v1/users/{$owner->id}", [...$body, 'password' => 'Taken-Over-2026', 'password_confirmation' => 'Taken-Over-2026']), 409, 'last_owner');
    signedAs($second)->putJson("/api/v1/users/{$owner->id}", [...$body, 'phone' => '0599000111'])->assertOk();
    expect(stored($owner)->email)->toBe('owner@a.test')->and(Hash::check('Nour-Trade-2026!', stored($owner)->password))->toBeTrue();

    signedAs($owner)->putJson("/api/v1/users/{$owner->id}", [...$body, 'email' => 'sami@alamal.ps'])->assertStatus(422)->assertJsonValidationErrors(['email']);
    expect(stored($owner)->email)->toBe('owner@a.test');
});

it('answers email_taken when the unique key refuses an email the form let through (two saves at once)', function () {
    $owner = TwoCompanies::make()->a;
    app(TenantContext::class)->set((int) $owner->tenant_id);

    $refusal = null;
    try {
        app(UserService::class)->create(['name' => 'ن', 'email' => 'owner@b.test', 'role_id' => roleOf($owner, 'viewer'), 'password' => 'Race-Pass-2026']);
    } catch (ApiException $e) {
        $refusal = [$e->errorCode, $e->status, array_keys($e->errors)];
    }
    expect($refusal)->toBe(['email_taken', 422, ['email']]);
});

it('refuses a branch switched off or deleted after the form checked it, on branch_id (a branch written at the same moment)', function () {
    $owner = TwoCompanies::make()->a;
    app(TenantContext::class)->set((int) $owner->tenant_id);
    $off = Branch::factory()->create(['is_active' => false]);
    $kept = member($owner, 'viewer', ['branch_id' => $off->id]);

    $refusal = function (callable $save): ?array {
        try {
            $save();
        } catch (ApiException $e) {
            return [$e->errorCode, $e->status, array_keys($e->errors)];
        }

        return null;
    };
    $new = ['name' => 'ن', 'email' => 'new@a.test', 'role_id' => roleOf($owner, 'viewer'), 'password' => 'Race-Pass-2026'];
    expect($refusal(fn () => app(UserService::class)->create([...$new, 'branch_id' => $off->id])))->toBe(['validation_failed', 422, ['branch_id']])
        ->and($refusal(fn () => app(UserService::class)->create([...$new, 'branch_id' => 999999])))->toBe(['validation_failed', 422, ['branch_id']])
        ->and(DB::table('users')->where('email', 'new@a.test')->exists())->toBeFalse()
        // A user keeps the switched-off branch they already have (decision 59).
        ->and($refusal(fn () => app(UserService::class)->update($kept, ['name' => 'هالة', 'branch_id' => $off->id])))->toBeNull();
});

it('Given 30 users, when the list opens, then 25 rows show, the pager reads "1–25 من 30", and the call was GET /api/v1/users?page=1&per_page=25&sort=name', function () {
    $owner = TwoCompanies::make()->a;
    foreach (range(1, 29) as $n) {
        member($owner, 'viewer', ['name' => sprintf('مستخدم %02d', $n)]);
    }

    $first = signedAs($owner)->getJson('/api/v1/users?page=1&per_page=25&sort=name')->assertOk();

    $names = User::forSignIn()->where('tenant_id', $owner->tenant_id)->orderBy('name')->orderBy('id')->pluck('name')->all();
    expect($first->json('data'))->toHaveCount(25)
        ->and($first->json('meta'))->toBe(['page' => 1, 'per_page' => 25, 'total' => 30])
        ->and(array_column($first->json('data'), 'name'))->toBe(array_slice($names, 0, 25));
});

it('pages 30 users 25 at a time', function () {
    $owner = TwoCompanies::make()->a;
    foreach (range(1, 29) as $n) {
        member($owner);
    }

    $one = signedAs($owner)->getJson('/api/v1/users')->assertOk(); // the defaults: page 1, 25 a page, by name
    $two = signedAs($owner)->getJson('/api/v1/users?page=2')->assertOk();

    expect($one->json('meta'))->toBe(['page' => 1, 'per_page' => 25, 'total' => 30])
        ->and($two->json('meta'))->toBe(['page' => 2, 'per_page' => 25, 'total' => 30])
        ->and($two->json('data'))->toHaveCount(5)
        ->and(array_intersect(array_column($one->json('data'), 'id'), array_column($two->json('data'), 'id')))->toBe([]);
    foreach (['per_page=101', 'per_page=0', 'page=0', 'sort=password', 'sort=-role_id', 'filter[is_active]=2'] as $query) {
        refusedWith(signedAs($owner)->getJson("/api/v1/users?{$query}"), 422, 'validation_failed');
    }
});

it('answers each row with the fields of S1-08, filters by role and status, searches name and email, and sorts', function () {
    $owner = TwoCompanies::make()->a;
    $khaled = member($owner, 'data_entry', ['name' => 'خالد عمر', 'email' => 'khaled@alamal.ps', 'phone' => '0599222333',
        'branch_id' => branchOf($owner)]);
    app(TenantContext::class)->run((int) $owner->tenant_id, fn () => $khaled->forceFill(['is_active' => false,
        'two_factor_confirmed_at' => now(), 'two_factor_secret' => 'SECRET', 'last_login_at' => '2026-12-01 08:00:00'])->save());
    member($owner, 'accountant', ['name' => 'ليلى حداد', 'email' => 'layla@alamal.ps']);

    $row = signedAs($owner)->getJson('/api/v1/users?filter[role_id]='.roleOf($owner, 'data_entry'))->assertOk()->json('data');

    expect($row)->toBe([[
        'id' => $khaled->id, 'name' => 'خالد عمر', 'email' => 'khaled@alamal.ps', 'phone' => '0599222333',
        'is_active' => false, 'is_owner' => false, 'two_factor_enabled' => true, 'last_login_at' => '2026-12-01T08:00:00Z',
        'email_verified_at' => null,
        'role' => ['id' => roleOf($owner, 'data_entry'), 'key' => 'data_entry', 'name_ar' => 'مدخل بيانات'],
        'branch' => ['id' => branchOf($owner), 'name' => 'الفرع الرئيسي'],
    ]]);
    $names = fn (string $query) => array_column(signedAs($owner)->getJson("/api/v1/users?{$query}")->assertOk()->json('data'), 'name');
    expect($names('filter[is_active]=0'))->toBe(['خالد عمر'])
        ->and($names('filter[is_active]=1&sort=-name'))->toBe(['ليلى حداد', 'سامي خليل'])
        ->and($names('search=KHALED@'))->toBe(['خالد عمر'])
        ->and($names('search=حداد'))->toBe(['ليلى حداد'])
        ->and($names('search=%'))->toBe([]) // a wildcard is searched as itself
        ->and($names('sort=-last_login_at'))->toBe(['خالد عمر', 'سامي خليل', 'ليلى حداد'])
        ->and($names('sort=email'))->toBe(['خالد عمر', 'ليلى حداد', 'سامي خليل']);
});

it('Given the user who registered the company, when the owner opens its row menu, then there is no "تعطيل", and a direct POST /api/v1/users/{id}/deactivate is refused with last_owner', function () {
    $owner = TwoCompanies::make()->a;

    expect(signedAs($owner)->getJson('/api/v1/users')->assertOk()->json('data.0.is_owner'))->toBeTrue();
    refusedWith(signedAs($owner)->postJson("/api/v1/users/{$owner->id}/deactivate"), 409, 'last_owner');
    expect(stored($owner)->is_active)->toBeTrue();
});

it('Given an accountant, when they open /users, then the 403 page of S1-14 shows (refused)', function () {
    $owner = TwoCompanies::make()->a;
    $target = member($owner);
    $calls = [['GET', "/api/v1/users/{$target->id}"], ['POST', '/api/v1/users'], ['PUT', "/api/v1/users/{$target->id}"],
        ['POST', "/api/v1/users/{$target->id}/deactivate"], ['POST', "/api/v1/users/{$target->id}/activate"],
        ['DELETE', "/api/v1/users/{$target->id}/two-factor"]];

    foreach (['accountant', 'data_entry', 'viewer'] as $key) {
        $user = member($owner, $key);
        foreach ($calls as [$method, $uri]) {
            refusedWith(signedAs($user)->json($method, $uri, layla($owner)), 403, 'forbidden');
        }
        if ($key !== 'accountant') { // the accountant reads names only: the test below
            refusedWith(signedAs($user)->getJson('/api/v1/users'), 403, 'forbidden');
        }
    }
    expect(stored($target)->is_active)->toBeTrue()
        ->and(User::forSignIn()->where('email', 'layla@alamal.ps')->exists())->toBeFalse();

    // The platform owner holds no company ability.
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => bcrypt('password')]);
    $platform = User::forSignIn()->findOrFail($id);
    refusedWith(signedAs($platform)->getJson('/api/v1/users'), 403, 'forbidden');
    refusedWith(signedAs($platform)->postJson('/api/v1/users', layla($owner)), 403, 'forbidden');
    foreach ($calls as [$method, $uri]) { // a {user} route refuses them before reading a user with no company
        refusedWith(signedAs($platform)->json($method, $uri, layla($owner)), 403, 'forbidden');
    }
});

it('Given a plan with max_users = 2 and two active users, when the owner switches a third on, then it is refused with plan_limit_reached at the top', function () {
    $owner = TwoCompanies::make()->a;
    Subscriptions::onPlan($owner, Plan::factory()->create(['max_users' => 2]));
    member($owner, 'accountant');
    $third = member($owner, 'viewer', ['is_active' => false]);

    signedAs($owner)->postJson("/api/v1/users/{$third->id}/activate")->assertStatus(409)
        ->assertExactJson(['message' => __('errors.plan_limit_reached', [], 'ar'), 'code' => 'plan_limit_reached']);
    expect(stored($third)->is_active)->toBeFalse();

    // An inactive user is not counted, and switching on an active one changes nothing.
    signedAs($owner)->postJson("/api/v1/users/{$owner->id}/activate")->assertOk();
});

it('the accountant reads only id and name', function () {
    $owner = TwoCompanies::make()->a;
    $accountant = member($owner, 'accountant', ['name' => 'ليلى حداد']);

    signedAs($accountant)->getJson('/api/v1/users?sort=-name&search=ليلى&per_page=10')->assertOk()->assertExactJson([
        'data' => [['id' => $accountant->id, 'name' => 'ليلى حداد']],
        'meta' => ['page' => 1, 'per_page' => 10, 'total' => 1],
    ]);
    expect(signedAs($accountant)->getJson('/api/v1/users')->assertOk()->json('data'))
        ->toBe([['id' => $owner->id, 'name' => 'سامي خليل'], ['id' => $accountant->id, 'name' => 'ليلى حداد']]);
    // Hidden fields cannot be read back through a sort, a filter or a search on an email.
    foreach (['sort=-last_login_at', 'sort=email', 'filter[is_active]=1', 'filter[role_id]='.roleOf($owner, 'owner'),
        'search=owner@a.test', 'search=@', 'email=owner@a.test'] as $query) {
        refusedWith(signedAs($accountant)->getJson("/api/v1/users?{$query}"), 422, 'validation_failed');
    }
});

it('Given an email used in another company, when the owner saves a new user, then it is refused with email_taken beside the email and every other value stays in the form', function () {
    $companies = TwoCompanies::make();

    signedAs($companies->a)->postJson('/api/v1/users', layla($companies->a, ['email' => 'owner@b.test']))
        ->assertStatus(422)->assertExactJson(['message' => __('errors.email_taken', [], 'ar'), 'code' => 'email_taken',
            'errors' => ['email' => [__('errors.email_taken', [], 'ar')]]]);
    expect(User::forSignIn()->where('name', 'ليلى حداد')->exists())->toBeFalse();
});

it('Given the registering owner, when the form opens, then the role field is disabled, and a PUT that changes role_id is refused with last_owner', function () {
    $owner = TwoCompanies::make()->a;

    signedAs($owner)->getJson("/api/v1/users/{$owner->id}")->assertOk()->assertJsonPath('data.is_owner', true);
    refusedWith(signedAs($owner)->putJson("/api/v1/users/{$owner->id}", ['name' => 'سامي خليل', 'email' => 'owner@a.test',
        'role_id' => roleOf($owner, 'accountant')]), 409, 'last_owner');
    // The same values with the role unchanged are saved.
    signedAs($owner)->putJson("/api/v1/users/{$owner->id}", ['name' => 'سامي خليل الأحمد', 'email' => 'owner@a.test',
        'role_id' => roleOf($owner, 'owner')])->assertOk()->assertJsonPath('data.name', 'سامي خليل الأحمد');
});

it('Given valid values, when the owner saves a new user, then the answer is 201, S1-08 shows the user, and the audit row has no password in new_values', function () {
    $owner = TwoCompanies::make()->a;

    $response = signedAs($owner)->postJson('/api/v1/users', layla($owner))->assertCreated();

    $layla = User::forSignIn()->where('email', 'layla@alamal.ps')->firstOrFail(); // stored lower-case
    $response->assertExactJson(['data' => [
        'id' => $layla->id, 'name' => 'ليلى حداد', 'email' => 'layla@alamal.ps', 'phone' => '0599111222',
        'is_active' => true, 'is_owner' => false, 'two_factor_enabled' => false, 'last_login_at' => null, 'email_verified_at' => null,
        'role' => ['id' => roleOf($owner, 'accountant'), 'key' => 'accountant', 'name_ar' => 'محاسب'],
        'branch' => ['id' => branchOf($owner), 'name' => 'الفرع الرئيسي'],
    ]]);
    expect($layla->tenant_id)->toBe($owner->tenant_id)
        ->and(Hash::check('Layla-Pass-2026', $layla->password))->toBeTrue()
        ->and(array_column(signedAs($owner)->getJson('/api/v1/users')->json('data'), 'name'))->toContain('ليلى حداد');
    // On sign-in her abilities are the accountant column of C5 (docs/packages/PK-02.md section 2).
    expect(signedAs($layla)->getJson('/api/v1/me')->assertOk()->json('data.abilities'))->toBe(Abilities::forRole('accountant'));
    // Its created row (R-11, SB-11) is written as the owner and holds no password, hash or two-factor secret.
    $row = DB::table('audit_logs')->where('event', 'created')->where('auditable_type', 'users')->where('auditable_id', $layla->id)->sole();
    expect($row->user_id)->toBe($owner->id)->and($row->new_values)->toContain('ليلى حداد')
        ->and($row->new_values)->not->toContain('password')->and($row->new_values)->not->toContain('Layla-Pass-2026')
        ->and($row->new_values)->not->toContain('$2y$');
});

it('refuses a missing or wrong field with validation_failed and a weak password with password_weak', function () {
    $owner = TwoCompanies::make()->a;

    signedAs($owner)->postJson('/api/v1/users', [])->assertStatus(422)->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors(['name', 'email', 'role_id', 'password']);
    foreach ([['email' => 'not-an-email'], ['name' => str_repeat('ا', 151)], ['phone' => str_repeat('5', 31)],
        ['role_id' => 999999], ['branch_id' => 999999], ['password_confirmation' => 'mismatch1234']] as $wrong) {
        refusedWith(signedAs($owner)->postJson('/api/v1/users', layla($owner, $wrong)), 422, 'validation_failed');
    }
    refusedWith(signedAs($owner)->postJson('/api/v1/users', layla($owner, ['password' => 'short1', 'password_confirmation' => 'short1'])), 422, 'password_weak');
    // tenant_id, is_owner and is_active are not taken from the body.
    signedAs($owner)->postJson('/api/v1/users', layla($owner, ['tenant_id' => 999, 'is_owner' => true, 'is_active' => false]))->assertCreated()
        ->assertJsonPath('data.is_owner', false)->assertJsonPath('data.is_active', true);
    expect(User::forSignIn()->where('email', 'layla@alamal.ps')->value('tenant_id'))->toBe($owner->tenant_id);
});

it('edits a user: name, email, phone, role and branch, the password kept unless one is sent', function () {
    $owner = TwoCompanies::make()->a;
    $user = member($owner, 'viewer', ['email' => 'old@alamal.ps', 'email_verified_at' => now()]);
    $hash = stored($user)->password;

    signedAs($owner)->putJson("/api/v1/users/{$user->id}", ['name' => 'خالد عمر', 'email' => 'Khaled@AlAmal.ps', 'phone' => null,
        'role_id' => roleOf($owner, 'data_entry'), 'branch_id' => branchOf($owner)])
        ->assertOk()->assertJsonPath('data.email', 'khaled@alamal.ps')->assertJsonPath('data.role.key', 'data_entry')
        ->assertJsonPath('data.branch.id', branchOf($owner))
        // A changed email is not verified any more.
        ->assertJsonPath('data.email_verified_at', null);
    expect(stored($user)->password)->toBe($hash);

    // Its own email in another case is no conflict; another user's is.
    signedAs($owner)->putJson("/api/v1/users/{$user->id}", ['name' => 'خالد عمر', 'email' => 'KHALED@alamal.ps', 'role_id' => roleOf($owner, 'data_entry')])->assertOk();
    refusedWith(signedAs($owner)->putJson("/api/v1/users/{$user->id}", ['name' => 'خالد عمر', 'email' => 'owner@a.test', 'role_id' => roleOf($owner, 'data_entry')]), 422, 'email_taken');
    refusedWith(signedAs($owner)->putJson("/api/v1/users/{$user->id}", ['name' => 'خالد عمر', 'email' => 'khaled@alamal.ps',
        'role_id' => roleOf($owner, 'data_entry'), 'password' => 'weakweak', 'password_confirmation' => 'weakweak']), 422, 'password_weak');
});

it('Given a role_id of another company, when the owner saves a user with it, then it is refused with 422 validation_failed on role_id', function () {
    $companies = TwoCompanies::make();
    $user = member($companies->b);

    foreach (['role_id' => roleOf($companies->a, 'viewer'), 'branch_id' => branchOf($companies->a)] as $field => $ofA) {
        signedAs($companies->b)->postJson('/api/v1/users', layla($companies->b, [$field => $ofA]))
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors([$field]);
        signedAs($companies->b)->putJson("/api/v1/users/{$user->id}", [...layla($companies->b, [$field => $ofA]), 'password' => null, 'password_confirmation' => null])
            ->assertStatus(422)->assertJsonValidationErrors([$field]);
    }
    signedAs($companies->b)->getJson('/api/v1/users?filter[role_id]='.roleOf($companies->a, 'owner'))
        ->assertStatus(422)->assertJsonValidationErrors(['filter.role_id']);
});

it('refuses a switched-off branch, but a user keeps the one they have', function () {
    $owner = TwoCompanies::make()->a;
    $closed = app(TenantContext::class)->run((int) $owner->tenant_id,
        fn () => Branch::create(['code' => 'OLD', 'name' => 'فرع مغلق', 'is_active' => false]));
    $user = member($owner, 'viewer', ['branch_id' => $closed->id]);
    $other = member($owner);
    $edit = fn (User $who) => ['name' => 'خالد عمر', 'email' => $who->email, 'role_id' => roleOf($owner, 'viewer'), 'branch_id' => $closed->id];

    signedAs($owner)->postJson('/api/v1/users', layla($owner, ['branch_id' => $closed->id]))->assertStatus(422)->assertJsonValidationErrors(['branch_id']);
    signedAs($owner)->putJson("/api/v1/users/{$other->id}", $edit($other))->assertStatus(422)->assertJsonValidationErrors(['branch_id']);
    signedAs($owner)->putJson("/api/v1/users/{$user->id}", $edit($user))->assertOk()->assertJsonPath('data.branch.id', $closed->id);
});

it('mails a verification link to a changed email, and to no one when it stays', function () {
    $owner = TwoCompanies::make()->a;
    $user = member($owner, 'viewer', ['email' => 'old@alamal.ps']);
    Notification::fake(); // after registration's own mails
    $body = ['name' => 'خالد عمر', 'email' => 'old@alamal.ps', 'role_id' => roleOf($owner, 'viewer')];

    signedAs($owner)->putJson("/api/v1/users/{$user->id}", $body)->assertOk();
    Notification::assertNothingSent();
    signedAs($owner)->putJson("/api/v1/users/{$user->id}", [...$body, 'email' => 'new@alamal.ps'])->assertOk();
    Notification::assertSentTo(stored($user), VerifyEmail::class);
});

it('another company\'s user is 404', function () {
    $companies = TwoCompanies::make();
    $ofA = member($companies->a, 'accountant');
    $before = stored($ofA)->toArray();

    foreach ([['GET', ''], ['PUT', ''], ['POST', '/deactivate'], ['POST', '/activate'], ['DELETE', '/two-factor']] as [$method, $tail]) {
        refusedWith(signedAs($companies->b)->json($method, "/api/v1/users/{$ofA->id}{$tail}", layla($companies->b)), 404, 'not_found');
    }
    expect(stored($ofA)->toArray())->toBe($before)
        ->and(array_column(signedAs($companies->b)->getJson('/api/v1/users')->json('data'), 'id'))->toBe([$companies->b->id]);
});

it('Given two owners where one is the registering owner, when the other is switched off, then it succeeds and that user\'s three sessions are deleted', function () {
    server();
    $owner = TwoCompanies::make()->a;
    $second = member($owner, 'owner');
    $browsers = [phone($second), phone($second), phone($second, remember: true)];
    expect(sessionsOf($second))->toBe(3);

    $desk = desk($owner);
    $desk->send('POST', "/api/v1/users/{$second->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);

    expect(sessionsOf($second))->toBe(0);
    foreach ($browsers as $browser) {
        $browser->send('GET', '/api/v1/me')->assertUnauthorized();
    }
    // Switched back on, the old remember-me cookie signs nobody in: the token was replaced.
    $desk->send('POST', "/api/v1/users/{$second->id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
    $browsers[2]->send('GET', '/api/v1/me')->assertUnauthorized();
    // A second switch-off and switch-on of a user already in that state changes nothing.
    $desk->send('POST', "/api/v1/users/{$second->id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
});

it('Given a user signed in on a phone, when the owner sets them a new password, then the phone\'s session ends on its next call', function () {
    server();
    $owner = TwoCompanies::make()->a;
    $user = member($owner, 'accountant');
    $phone = phone($user);
    $phone->send('GET', '/api/v1/me')->assertOk();

    desk($owner)->send('PUT', "/api/v1/users/{$user->id}", ['name' => $user->name, 'email' => $user->email,
        'role_id' => roleOf($owner, 'accountant'), 'password' => 'New-Pass-2026', 'password_confirmation' => 'New-Pass-2026'])->assertOk();

    $phone->send('GET', '/api/v1/me')->assertUnauthorized();
    expect(sessionsOf($user))->toBe(0);
});

it('a new password also stops the user\'s remember-me cookie', function () {
    server();
    $owner = TwoCompanies::make()->a;
    $user = member($owner, 'accountant');
    $phone = phone($user, remember: true);
    $token = stored($user)->remember_token;

    desk($owner)->send('PUT', "/api/v1/users/{$user->id}", ['name' => $user->name, 'email' => $user->email,
        'role_id' => roleOf($owner, 'accountant'), 'password' => 'New-Pass-2026', 'password_confirmation' => 'New-Pass-2026'])->assertOk();

    // The phone's session is gone; the remember-me cookie alone signs nobody in.
    unset($phone->cookies[config('session.cookie')]);
    $phone->send('GET', '/api/v1/me')->assertUnauthorized();
    expect(stored($user)->remember_token)->not->toBe($token)->and(stored($user)->remember_token)->not->toBeNull();
});

it('an owner who sends their own new password in the user form is refused and every session stays; «حسابي» changes it (decision 62)', function () {
    server();
    $owner = TwoCompanies::make()->a;
    $second = member($owner, 'owner');
    $here = phone($second, remember: true);
    $there = phone($second);
    $hash = stored($second)->password;

    $here->send('PUT', "/api/v1/users/{$second->id}", ['name' => $second->name, 'email' => $second->email,
        'role_id' => roleOf($owner, 'owner'), 'password' => 'New-Pass-2026', 'password_confirmation' => 'New-Pass-2026'])
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonPath('errors.password.0', 'غيّر كلمة مرورك من «حسابي»');

    $here->send('GET', '/api/v1/me')->assertOk();
    $there->send('GET', '/api/v1/me')->assertOk();
    expect(sessionsOf($second))->toBe(2)->and(stored($second)->password)->toBe($hash);
});

it('resets a lost two-factor: the three columns are cleared and the user\'s sessions end', function () {
    server();
    $owner = TwoCompanies::make()->a;
    $user = member($owner, 'accountant');
    app(TenantContext::class)->run((int) $owner->tenant_id, fn () => $user->forceFill(['two_factor_secret' => 'SECRET',
        'two_factor_recovery_codes' => '["a","b"]', 'two_factor_confirmed_at' => now()])->save());

    $lost = phone($user, remember: true);

    $response = desk($owner)->send('DELETE', "/api/v1/users/{$user->id}/two-factor")->assertOk()->assertJsonPath('data.two_factor_enabled', false);

    $row = DB::table('users')->where('id', $user->id)->first(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
    expect((array) $row)->toBe(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])
        ->and($response->getContent())->not->toContain('two_factor_secret')->and($response->getContent())->not->toContain('recovery');
    $lost->send('GET', '/api/v1/me')->assertUnauthorized();
    unset($lost->cookies[config('session.cookie')]);
    $lost->send('GET', '/api/v1/me')->assertUnauthorized(); // the remember-me cookie too
});

it('shows a user with email_verified_at and no secret field', function () {
    $owner = TwoCompanies::make()->a;

    $data = signedAs($owner)->getJson("/api/v1/users/{$owner->id}")->assertOk()->json('data');

    expect(array_keys($data))->toBe(['id', 'name', 'email', 'phone', 'is_active', 'is_owner', 'two_factor_enabled',
        'last_login_at', 'email_verified_at', 'role', 'branch']);
});

it('has no route that deletes a user (screens S1, point 10)', function () {
    $deletes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/users') && in_array('DELETE', $route->methods(), true))
        ->map(fn ($route) => $route->uri())->values()->all();

    expect($deletes)->toBe(['api/v1/users/{user}/two-factor']);
});

it('401 without a session', function () {
    getJson('/api/v1/users')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
});

it('every user write takes the company row before the users (decision 162)', function () {
    $owner = TwoCompanies::make()->a;
    $user = member($owner);
    app(TenantContext::class)->set((int) $owner->tenant_id);
    $users = app(UserService::class);
    $body = ['name' => 'ليلى', 'email' => 'layla@alamal.ps', 'role_id' => $user->role_id];

    foreach ([
        fn () => $users->create([...$body, 'password' => 'Layla-Pass-2026']),
        fn () => $users->update($user, ['name' => 'ليلى حداد', 'password' => 'Layla-Pass-2027']),
        fn () => $users->resetTwoFactor($user),
        fn () => $users->deactivate($user),
        fn () => $users->activate($user),
    ] as $write) {
        Locks::assertCompanyFirst(Locks::during($write), 'users');
    }
});

it('takes the lock on the company\'s users before the owner and plan checks: a second connection waits until the first commits', function () {
    // Committed rows, so two connections see them: written on a connection outside the test's
    // transaction, and removed at the end.
    config(['database.connections.first' => config('database.connections.mysql'), 'database.connections.second' => config('database.connections.mysql')]);
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('first');
    $tenantId = null;

    try {
        $owner = app(RegistrationService::class)->register(['name' => 'شركة القفل', 'legal_name' => null, 'tax_number' => null,
            'base_currency_code' => 'ILS'], ['name' => 'مالك', 'email' => 'lock@owner.test', 'phone' => null, 'password' => 'Lock-Pass-2026']);
        $tenantId = (int) $owner->tenant_id;
        $second = member($owner, 'owner');
        DB::connection('first')->statement('SET SESSION innodb_lock_wait_timeout = 1');

        // The second connection holds the company's users, as another request inside UserService would.
        DB::connection('second')->beginTransaction();
        DB::connection('second')->select('select id from users where tenant_id = ? for update', [$tenantId]);

        app(TenantContext::class)->set($tenantId);
        foreach ([fn (UserService $users) => $users->deactivate($second), fn (UserService $users) => $users->activate($second),
            fn (UserService $users) => $users->create(['name' => 'ن', 'email' => 'n@lock.test', 'role_id' => $second->role_id, 'password' => 'Lock-Pass-2026'])] as $call) {
            expect(fn () => $call(app(UserService::class)))->toThrow(QueryException::class, 'Lock wait timeout');
        }
        expect(stored($second)->is_active)->toBeTrue()->and(User::forSignIn()->where('email', 'n@lock.test')->exists())->toBeFalse();

        DB::connection('second')->commit();
        expect(app(UserService::class)->deactivate($second)->is_active)->toBeFalse();
    } finally {
        if (DB::connection('second')->transactionLevel() > 0) {
            DB::connection('second')->rollBack();
        }
        if ($tenantId !== null) {
            $first = DB::connection('first');
            $first->statement('SET FOREIGN_KEY_CHECKS = 0');
            $tables = array_column($first->select("select TABLE_NAME as name from information_schema.COLUMNS
                where TABLE_SCHEMA = database() and COLUMN_NAME = 'tenant_id'"), 'name');
            $first->table('sessions')->whereIn('user_id', $first->table('users')->where('tenant_id', $tenantId)->select('id'))->delete();
            $first->table('audit_logs')->whereNull('tenant_id')->where('auditable_type', 'subscriptions') // the trial's platform row
                ->whereIn('auditable_id', $first->table('subscriptions')->where('tenant_id', $tenantId)->select('id'))->delete();
            foreach ($tables as $table) {
                $first->table($table)->where('tenant_id', $tenantId)->delete();
            }
            $first->table('tenants')->where('id', $tenantId)->delete();
            $first->statement('SET FOREIGN_KEY_CHECKS = 1');
        }
        DB::setDefaultConnection($default);
        DB::purge('first');
        DB::purge('second');
    }
});
