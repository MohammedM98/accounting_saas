<?php

namespace Tests\Feature\Core\DemoCompanySeeder;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Database\Seeders\DemoCompanySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

use function Pest\Laravel\seed;

/*
| The demo company (docs/packages/PK-01.md section 1, docs/tests.md section 10): `migrate:fresh --seed`
| registers one company through RegistrationService. The owner's password comes from DEMO_PASSWORD,
| never from the file; without it the password is random.
*/

uses(RefreshDatabase::class);

afterEach(fn () => putenv('DEMO_PASSWORD'));

it('registers the demo company with its currencies, its default branch and its owner', function () {
    putenv('DEMO_PASSWORD=Demo-Password-2026');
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
    seed();

    $owner = User::forSignIn()->where('email', DemoCompanySeeder::EMAIL)->sole();
    expect(Hash::check('', $owner->password))->toBeFalse()
        ->and(Hash::check('password', $owner->password))->toBeFalse();
});
