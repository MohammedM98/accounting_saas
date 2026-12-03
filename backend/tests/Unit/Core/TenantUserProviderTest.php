<?php

namespace Tests\Unit\Core\TenantUserProvider;

use App\Modules\Core\Auth\TenantUserProvider;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

/*
| The users provider of the session guard reads and writes a user before the company is known, so
| every read and write goes through User::forSignIn() (R-08 allow-list), never the company scope.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

it('is the users provider of the web guard', function () {
    expect(Auth::guard('web')->getProvider())->toBeInstanceOf(TenantUserProvider::class);
});

it('reads and writes a user with no company set', function () {
    $tenant = Tenant::factory()->create();
    $user = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create(['email' => 'sami@alamal.ps']));
    /** @var TenantUserProvider $provider */
    $provider = Auth::guard('web')->getProvider();

    expect(app(TenantContext::class)->has())->toBeFalse()
        ->and($provider->retrieveById($user->id)?->is($user))->toBeTrue()
        ->and($provider->retrieveByCredentials(['email' => 'sami@alamal.ps', 'password' => 'password'])?->is($user))->toBeTrue()
        ->and($provider->retrieveByCredentials(['email' => 'nobody@alamal.ps']))->toBeNull();

    $provider->updateRememberToken($user, 'token-1');
    expect($provider->retrieveByToken($user->id, 'token-1')?->is($user))->toBeTrue()
        ->and($provider->retrieveByToken($user->id, 'token-2'))->toBeNull();

    // A rehash on sign-in (forced here: the test hasher's rounds are fixed) writes the user's own row.
    $before = User::forSignIn()->whereKey($user->id)->value('password');
    $provider->rehashPasswordIfRequired($fresh = User::forSignIn()->findOrFail($user->id), ['password' => 'password'], force: true);

    $after = User::forSignIn()->whereKey($user->id)->value('password');
    expect($after)->not->toBe($before)
        ->and(Hash::check('password', $after))->toBeTrue()
        ->and($fresh->isDirty())->toBeFalse();
});

it('reads no switched-off user, so a session or a remember-me cookie of one signs nobody in', function () {
    $tenant = Tenant::factory()->create();
    $user = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create(['email' => 'sami@alamal.ps']));
    /** @var TenantUserProvider $provider */
    $provider = Auth::guard('web')->getProvider();
    $provider->updateRememberToken($user, 'token-1');
    User::forSignIn()->whereKey($user->id)->update(['is_active' => false]);

    expect($provider->retrieveById($user->id))->toBeNull()
        ->and($provider->retrieveByToken($user->id, 'token-1'))->toBeNull();
});

it('applies a closure credential to the query', function () {
    $tenant = Tenant::factory()->create();
    $user = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create(['email' => 'sami@alamal.ps']));
    /** @var TenantUserProvider $provider */
    $provider = Auth::guard('web')->getProvider();

    expect($provider->retrieveByCredentials(['email' => 'sami@alamal.ps', fn ($q) => $q->where('name', $user->name)])?->is($user))->toBeTrue()
        ->and($provider->retrieveByCredentials(['email' => 'sami@alamal.ps', fn ($q) => $q->where('name', 'nobody')]))->toBeNull();
});
