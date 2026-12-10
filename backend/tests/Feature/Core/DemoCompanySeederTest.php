<?php

namespace Tests\Feature\Core\DemoCompanySeeder;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Enums\BillingCycle;
use App\Modules\Platform\Enums\SubscriptionStatus;
use App\Modules\Platform\Models\Subscription;
use App\Support\TenantContext;
use Database\Seeders\DemoCompanySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

use function Pest\Laravel\seed;

/*
| The demo company (docs/packages/PK-01.md section 1, docs/tests.md section 10): `migrate:fresh --seed`
| registers one company through RegistrationService. The owner's password comes from DEMO_PASSWORD,
| never from the file; without it the password is random.
*/

uses(RefreshDatabase::class);

// Env reads $_SERVER and $_ENV before getenv(), and a DEMO_PASSWORD in backend/.env lands there.
function demoPassword(?string $value): void
{
    unset($_SERVER['DEMO_PASSWORD'], $_ENV['DEMO_PASSWORD']);
    putenv('DEMO_PASSWORD');
    if ($value !== null) {
        $_SERVER['DEMO_PASSWORD'] = $value;
    }
}

afterEach(fn () => demoPassword(null));

it('registers the demo company with its currencies, its default branch and its owner', function () {
    demoPassword('Demo-Password-2026');
    seed();

    $tenant = Tenant::sole();
    expect($tenant->base_currency_code)->toBe('ILS');

    app(TenantContext::class)->run($tenant->id, function () {
        expect(Currency::orderBy('code')->get(['code', 'is_base', 'decimal_places'])->toArray())->toBe([
            ['code' => 'ILS', 'is_base' => true, 'decimal_places' => 2],
            ['code' => 'JOD', 'is_base' => false, 'decimal_places' => 3],
            ['code' => 'USD', 'is_base' => false, 'decimal_places' => 2],
        ]);
        expect(Branch::sole()->is_default)->toBeTrue();
    });

    $owner = User::forSignIn()->where('email', DemoCompanySeeder::EMAIL)->sole();
    expect($owner->tenant_id)->toBe($tenant->id)
        ->and($owner->is_owner)->toBeTrue()
        ->and(Hash::check('Demo-Password-2026', $owner->password))->toBeTrue();
});

it('gives the owner a random password when DEMO_PASSWORD is not set', function () {
    demoPassword(null);
    seed();

    $owner = User::forSignIn()->where('email', DemoCompanySeeder::EMAIL)->sole();
    expect(Hash::check('', $owner->password))->toBeFalse()
        ->and(Hash::check('password', $owner->password))->toBeFalse();
});

it('gives the owner a random password when DEMO_PASSWORD is weaker than the password rule allows', function () {
    demoPassword('demo');
    seed();

    $owner = User::forSignIn()->where('email', DemoCompanySeeder::EMAIL)->sole();
    expect(Hash::check('demo', $owner->password))->toBeFalse();
});

it('can run again: a second seed adds no company', function () {
    seed();
    seed();

    expect(Tenant::count())->toBe(1);
});

it('adds no demo company in production', function () {
    app()->detectEnvironment(fn () => 'production');
    // Called directly: db:seed itself would stop at its production prompt before the seeder runs.
    app(DemoCompanySeeder::class)->setContainer(app())->__invoke();

    expect(Tenant::count())->toBe(0);
});

it('records a yearly paid period on starter for the demo company (decision 96)', function () {
    Carbon::setTestNow('2026-06-15 09:00:00');
    seed();

    $tenant = Tenant::sole();
    app(TenantContext::class)->run($tenant->id, function () {
        $current = Subscription::with('plan')->where('is_current', true)->sole();
        expect($current->status)->toBe(SubscriptionStatus::Active)
            ->and($current->billing_cycle)->toBe(BillingCycle::Yearly)
            ->and($current->plan->code)->toBe('starter')
            // The last covered day is 14/06/2027 in Hebron.
            ->and($current->current_period_ends_at?->utc()->toDateTimeString())->toBe('2027-06-14 21:00:00');
    });
    app(TenantContext::class)->clear();
    Carbon::setTestNow();
});
