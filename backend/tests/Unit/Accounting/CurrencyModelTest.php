<?php

namespace Tests\Unit\Accounting;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Core\Models\Tenant;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| The currencies table of database section 4: company-owned (BelongsToTenant), one base currency
| per company through base_marker, a code once per company.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

it('R-08 is scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    asCompany($a, fn () => Currency::factory()->create(['code' => 'ILS']));
    $theirs = asCompany($b, fn () => Currency::factory()->create(['code' => 'JOD']));

    asCompany($a, function () use ($a, $theirs) {
        expect(Currency::pluck('code')->all())->toBe(['ILS'])
            ->and(Currency::find($theirs->id))->toBeNull()
            ->and(Currency::where('code', 'JOD')->exists())->toBeFalse()
            ->and(Currency::create(['code' => 'USD', 'name_ar' => 'USD', 'name_en' => 'US Dollar', 'symbol' => '$'])->tenant_id)
            ->toBe($a->id);
    });

    expect(fn () => Currency::count())->toThrow(MissingTenant::class);
});

it('allows only one base currency per company', function () {
    $tenant = Tenant::factory()->create();

    asCompany($tenant, function () {
        $ils = Currency::factory()->base()->create(['code' => 'ILS']);
        Currency::factory()->create(['code' => 'USD']);
        Currency::factory()->create(['code' => 'JOD', 'decimal_places' => 3]);

        expect(fn () => Currency::factory()->base()->create(['code' => 'EUR']))->toThrow(UniqueConstraintViolationException::class)
            ->and(DB::table('currencies')->whereNotNull('base_marker')->pluck('code')->all())->toBe(['ILS'])
            ->and($ils->refresh()->is_base)->toBeTrue()
            ->and($ils->decimal_places)->toBe(2);

        // The marker follows the flag: switching the base off frees the place for another.
        $ils->update(['is_base' => false]);
        Currency::where('code', 'USD')->firstOrFail()->update(['is_base' => true]);
        expect(DB::table('currencies')->whereNotNull('base_marker')->pluck('code')->all())->toBe(['USD']);
    });
});

it('allows the same code in two companies', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();

    asCompany($a, fn () => Currency::factory()->base()->create(['code' => 'ILS']));
    asCompany($b, fn () => Currency::factory()->base()->create(['code' => 'ILS']));

    expect(DB::table('currencies')->where('code', 'ILS')->where('is_base', true)->count())->toBe(2)
        ->and(fn () => asCompany($a, fn () => Currency::factory()->create(['code' => 'ILS'])))->toThrow(UniqueConstraintViolationException::class);
});

it('refuses to delete a company that has currencies', function () {
    $tenant = Tenant::factory()->create();
    asCompany($tenant, fn () => Currency::factory()->create());

    expect(fn () => $tenant->delete())->toThrow(QueryException::class)
        ->and(Tenant::count())->toBe(1);
});
