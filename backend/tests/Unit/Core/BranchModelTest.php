<?php

namespace Tests\Unit\Core\BranchModel;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| The branches table of database section 3: company-owned (BelongsToTenant), one default branch per
| company through default_marker, and the composite key (tenant_id, branch_id) of users.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

it('allows one default branch per company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();

    asCompany($a, function () {
        $main = Branch::factory()->default()->create(['code' => 'MAIN']);
        Branch::factory()->create(['code' => 'NBL']);

        expect(fn () => Branch::factory()->default()->create(['code' => 'HEB']))->toThrow(UniqueConstraintViolationException::class)
            ->and(DB::table('branches')->whereNotNull('default_marker')->pluck('code')->all())->toBe(['MAIN'])
            ->and($main->refresh()->is_default)->toBeTrue();

        // The marker follows the flag: switching the default off frees the place for another.
        $main->update(['is_default' => false]);
        Branch::where('code', 'NBL')->firstOrFail()->update(['is_default' => true]);
        expect(DB::table('branches')->whereNotNull('default_marker')->pluck('code')->all())->toBe(['NBL']);
    });

    asCompany($b, fn () => Branch::factory()->default()->create(['code' => 'MAIN']));
    expect(DB::table('branches')->where('code', 'MAIN')->count())->toBe(2)
        ->and(fn () => asCompany($b, fn () => Branch::factory()->create(['code' => 'MAIN'])))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('refuses a user pointing at another company\'s branch', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $ours = asCompany($a, fn () => Branch::factory()->create());
    $theirs = asCompany($b, fn () => Branch::factory()->create());

    asCompany($a, function () use ($ours, $theirs) {
        expect(User::factory()->create(['branch_id' => $ours->id])->branch_id)->toBe($ours->id)
            ->and(fn () => User::factory()->create(['branch_id' => $theirs->id]))->toThrow(QueryException::class, 'foreign key constraint fails')
            ->and(User::count())->toBe(1);
    });
});

it('refuses to delete a branch a user points at', function () {
    $tenant = Tenant::factory()->create();

    asCompany($tenant, function () {
        $used = Branch::factory()->create();
        $unused = Branch::factory()->create();
        User::factory()->create(['branch_id' => $used->id]);

        expect(fn () => $used->delete())->toThrow(QueryException::class, 'foreign key constraint fails')
            ->and($unused->delete())->toBeTrue()
            ->and(Branch::pluck('id')->all())->toBe([$used->id]);
    });
});
