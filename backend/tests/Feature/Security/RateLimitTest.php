<?php

namespace Tests\Feature\Security\RateLimit;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Support\TestRoutes;

use function Pest\Laravel\actingAs;

/*
| SB-05: the named limiters of App\Providers\RateLimitServiceProvider. PK-01-P3-01 builds the api
| limiter (120 a minute per user); PK-01-P3-02 and P3-03 add registration, sign-in and verification.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => TestRoutes::company());
afterEach(fn () => app(TenantContext::class)->clear());

it('SB-05 limits API calls to 120 a minute per user', function () {
    $tenant = Tenant::factory()->create();
    [$sami, $lina] = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->count(2)->create()->all());

    for ($i = 0; $i < 120; $i++) {
        actingAs($sami, 'web')->getJson('/api/v1/test/context')->assertOk();
    }
    actingAs($sami, 'web')->getJson('/api/v1/test/context')
        ->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertHeader('Retry-After');

    // Per user: another user of the same company is not held back.
    Auth::forgetGuards();
    actingAs($lina, 'web')->getJson('/api/v1/test/context')->assertOk();
});
