<?php

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| The tenants table of database section 3: a global table (no company scope), with the Palestine
| defaults of the owner's decisions.
*/

uses(RefreshDatabase::class);

it('defaults to PS, ILS, ar, Asia/Hebron and active', function () {
    // No company is set: tenants is the root of isolation and has no company scope.
    $tenant = Tenant::create(['name' => 'Al Amal Trading'])->refresh();

    expect($tenant->country_code)->toBe('PS')
        ->and($tenant->base_currency_code)->toBe('ILS')
        ->and($tenant->locale)->toBe('ar')
        ->and($tenant->timezone)->toBe('Asia/Hebron')
        ->and($tenant->status)->toBe(TenantStatus::Active)
        ->and($tenant->legal_name)->toBeNull()
        ->and($tenant->tax_number)->toBeNull()
        ->and(Tenant::count())->toBe(1);
});

it('never takes its status from input', function () {
    $tenant = Tenant::create(['name' => 'Al Amal Trading', 'status' => 'suspended'])->refresh();

    expect($tenant->status)->toBe(TenantStatus::Active);
});
