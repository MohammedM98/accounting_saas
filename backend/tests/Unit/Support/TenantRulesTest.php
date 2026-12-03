<?php

namespace Tests\Unit\Support\TenantRules;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Support\MissingTenant;
use App\Support\Rules\TenantRules;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;

/*
| SB-03: an exists or unique rule of a Form Request sees only the current company's rows, so an id
| of another company is "not found" and a code another company uses is free.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/** @param  array<string, mixed>  $data */
function passes(array $data, string $field, mixed $rule): bool
{
    return Validator::make($data, [$field => [$rule]])->passes();
}

it('SB-03 exists and unique see only the current company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $ours = asCompany($a, fn () => Branch::factory()->create(['code' => 'B001']));
    $theirs = asCompany($b, fn () => Branch::factory()->create(['code' => 'B002']));

    asCompany($a, function () use ($ours, $theirs) {
        expect(passes(['branch_id' => $ours->id], 'branch_id', TenantRules::exists('branches')))->toBeTrue()
            ->and(passes(['branch_id' => $theirs->id], 'branch_id', TenantRules::exists('branches')))->toBeFalse()
            ->and(passes(['code' => 'B002'], 'code', TenantRules::unique('branches')))->toBeTrue()
            ->and(passes(['code' => 'B001'], 'code', TenantRules::unique('branches')))->toBeFalse()
            // Editing the row that holds the code.
            ->and(passes(['code' => 'B001'], 'code', TenantRules::unique('branches', $ours->id)))->toBeTrue();
    });

    expect(fn () => TenantRules::exists('branches'))->toThrow(MissingTenant::class)
        ->and(fn () => TenantRules::unique('branches'))->toThrow(MissingTenant::class);
});
