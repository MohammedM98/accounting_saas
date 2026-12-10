<?php

namespace Tests\Unit\Accounting\CostCenterModel;

use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The cost_centers table of database section 4 (PK-05): company-owned (BelongsToTenant, Audited),
| a tree through parent_id, the code once per company, and the parent of the center's own company
| through the composite key.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/**
 * A cost center row written straight to the table, as only the database stands in its way.
 *
 * @param  array<string, mixed>  $columns
 */
function insertCenter(int $tenantId, string $code, array $columns = []): int
{
    return DB::table('cost_centers')->insertGetId([...['tenant_id' => $tenantId, 'code' => $code, 'name' => 'مركز '.$code], ...$columns]);
}

it('R-08 is scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    [$group, $child] = asCompany($a, function () {
        $group = CostCenter::factory()->group()->create(['code' => '10', 'name' => 'الإدارة']);

        return [$group, CostCenter::factory()->create(['code' => '11', 'name' => 'فرع رام الله', 'parent_id' => $group->id])];
    });
    $theirs = asCompany($b, fn () => CostCenter::factory()->create(['code' => '11']));

    asCompany($a, function () use ($a, $group, $child, $theirs) {
        expect(CostCenter::orderBy('id')->pluck('id')->all())->toBe([$group->id, $child->id])
            ->and(CostCenter::find($theirs->id))->toBeNull()
            ->and($child->parent->is($group))->toBeTrue()
            ->and($group->children()->pluck('id')->all())->toBe([$child->id])
            ->and($group->parent)->toBeNull()
            // tenant_id comes from the company, never from input.
            ->and(CostCenter::create(['code' => '12', 'name' => 'مركز', 'tenant_id' => 999])->tenant_id)->toBe($a->id);

        // Audited, with the database's defaults on a new model.
        expect(AuditLog::where('auditable_type', 'cost_centers')->where('auditable_id', $child->id)->sole()->new_values)
            ->toMatchArray(['code' => '11', 'name' => 'فرع رام الله', 'parent_id' => $group->id, 'is_group' => false, 'is_active' => true]);
        $fresh = $child->refresh();
        expect($fresh->is_group)->toBeFalse()->and($fresh->is_active)->toBeTrue()->and($group->refresh()->is_group)->toBeTrue();
    });

    expect(fn () => CostCenter::count())->toThrow(MissingTenant::class);
});

it('one code per company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    insertCenter($a->id, '10');

    expect(fn () => insertCenter($a->id, '10', ['name' => 'آخر']))->toThrow(UniqueConstraintViolationException::class)
        ->and(insertCenter($b->id, '10'))->toBeInt()
        ->and(DB::table('cost_centers')->where('code', '10')->count())->toBe(2)
        ->and(collect(Schema::getIndexes('cost_centers'))->where('unique', true)->map(fn (array $i) => implode(',', $i['columns']))->sort()->values()->all())
        ->toBe(['id', 'tenant_id,code', 'tenant_id,id']);
});

it('a parent of another company is refused by the composite key', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $theirGroup = insertCenter($b->id, '10', ['is_group' => 1]);
    $ourGroup = insertCenter($a->id, '10', ['is_group' => 1]);

    expect(fn () => insertCenter($a->id, '11', ['parent_id' => $theirGroup]))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(DB::table('cost_centers')->where('tenant_id', $a->id)->count())->toBe(1)
        ->and(collect(Schema::getForeignKeys('cost_centers'))->map(fn (array $f) => [implode(',', $f['columns']), $f['foreign_table'],
            implode(',', $f['foreign_columns']), $f['on_delete'], $f['on_update']])->sortBy(0)->values()->all())->toBe([
                ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
                ['tenant_id,parent_id', 'cost_centers', 'tenant_id,id', 'restrict', 'restrict'],
            ]);

    // A group with children cannot be deleted under them.
    insertCenter($a->id, '11', ['parent_id' => $ourGroup]);
    expect(fn () => DB::table('cost_centers')->where('id', $ourGroup)->delete())->toThrow(QueryException::class, 'foreign key constraint');
});
