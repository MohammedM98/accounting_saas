<?php

namespace Tests\Unit\Support;

use App\Support\BelongsToTenant;
use App\Support\Jobs\Middleware\WithTenant;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;

/*
| R-08 below the API: TenantContext, BelongsToTenant and WithTenant on a table made inside the test
| (a temporary table, so PK-00 adds no table and leaves nothing behind).
*/

/**
 * @property int $id
 * @property int|null $tenant_id
 * @property string $name
 */
class TenancyRow extends Model
{
    use BelongsToTenant;

    protected $table = 'tenancy_rows';

    /** tenant_id is listed on purpose: the trait must take it out (tenant_id is never fillable). */
    protected $fillable = ['name', 'tenant_id'];
}

/** The same table with soft deletes, for forceDelete. */
class SoftTenancyRow extends TenancyRow
{
    use SoftDeletes;
}

class TenancyJob implements ShouldQueue
{
    use Queueable;

    /** @var list<int|null> */
    public static array $seen = [];

    public function __construct(public int $tenantId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [new WithTenant];
    }

    public function handle(TenantContext $context): void
    {
        self::$seen[] = $context->id();
        TenancyRow::create(['name' => 'from job']);
    }
}

function tenancy(): TenantContext
{
    return app(TenantContext::class);
}

beforeEach(function () {
    Schema::create('tenancy_rows', function (Blueprint $table) {
        $table->temporary();
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->string('name');
        $table->unsignedInteger('counter')->default(0);
        $table->timestamps();
        $table->softDeletes();
    });
});

afterEach(function () {
    tenancy()->clear();
    DB::statement('drop temporary table if exists tenancy_rows');
});

it('R-08 scopes every query to the current company', function () {
    $other = tenancy()->run(9, fn () => TenancyRow::create(['name' => 'B']));
    tenancy()->run(7, fn () => TenancyRow::create(['name' => 'A']));

    tenancy()->set(7);

    expect(TenancyRow::pluck('name')->all())->toBe(['A'])
        ->and(TenancyRow::count())->toBe(1)
        ->and(TenancyRow::find($other->id))->toBeNull()
        ->and(TenancyRow::where('name', 'B')->exists())->toBeFalse()
        ->and(TenancyRow::query()->update(['name' => 'changed']))->toBe(1)
        ->and(DB::table('tenancy_rows')->where('tenant_id', 9)->value('name'))->toBe('B');
});

it('fills tenant_id on create and ignores it in input', function () {
    tenancy()->set(7);

    $row = TenancyRow::create(['name' => 'A', 'tenant_id' => 9]);
    $filled = (new TenancyRow)->fill(['name' => 'B', 'tenant_id' => 9]);

    expect($row->isFillable('tenant_id'))->toBeFalse()
        ->and(DB::table('tenancy_rows')->where('id', $row->id)->value('tenant_id'))->toBe(7)
        ->and($filled->tenant_id)->toBeNull();
});

it('refuses to save a row of another company', function () {
    $theirs = tenancy()->run(9, fn () => TenancyRow::create(['name' => 'B']));
    tenancy()->set(7);
    $mine = TenancyRow::create(['name' => 'A']);

    $new = new TenancyRow(['name' => 'C']);
    $new->tenant_id = 9;
    expect(fn () => $new->save())->toThrow(LogicException::class);

    $mine->tenant_id = 9;
    expect(fn () => $mine->save())->toThrow(LogicException::class);

    // A row of company 9 that reached company 7's code by another road is refused too.
    $loaded = TenancyRow::withoutGlobalScope('tenant')->findOrFail($theirs->id);
    $loaded->name = 'changed';
    expect(fn () => $loaded->save())->toThrow(LogicException::class)
        ->and(fn () => $loaded->saveQuietly())->toThrow(LogicException::class)
        ->and(fn () => $loaded->delete())->toThrow(LogicException::class)
        ->and(fn () => $loaded->deleteQuietly())->toThrow(LogicException::class);

    // A counter on that row is not moved either: increment and decrement skip save().
    expect(fn () => $loaded->increment('counter'))->toThrow(LogicException::class)
        ->and(fn () => $loaded->decrementQuietly('counter'))->toThrow(LogicException::class)
        ->and(fn () => $loaded->incrementEach(['counter' => 1]))->toThrow(LogicException::class)
        ->and(DB::table('tenancy_rows')->where('id', $theirs->id)->value('counter'))->toBe(0);

    // Saved without events, or loaded without its tenant_id, it is still refused.
    $mine->refresh()->tenant_id = 9;
    expect(fn () => $mine->saveQuietly())->toThrow(LogicException::class);
    $blind = TenancyRow::withoutGlobalScope('tenant')->select('id', 'name')->findOrFail($theirs->id);
    $blind->name = 'changed';
    expect(fn () => $blind->save())->toThrow(LogicException::class);

    // Bulk writes: no update moves a row, no insert or upsert writes another company's row.
    expect(fn () => TenancyRow::query()->update(['tenant_id' => 9]))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::insert([['name' => 'D', 'tenant_id' => 9]]))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->insertGetId(['name' => 'D', 'tenant_id' => 9]))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->upsert([['id' => $theirs->id, 'name' => 'D']], ['id']))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->updateOrInsert(['id' => $theirs->id], ['name' => 'D']))->toThrow(LogicException::class)
        ->and(DB::table('tenancy_rows')->orderBy('id')->pluck('tenant_id', 'name')->all())->toBe(['B' => 9, 'A' => 7]);

    (new TenancyRow(['name' => 'quiet']))->saveQuietly();
    TenancyRow::insert([['name' => 'bulk']]);
    TenancyRow::query()->insertOrIgnore(['name' => 'ignored']);
    expect(DB::table('tenancy_rows')->whereIn('name', ['quiet', 'bulk', 'ignored'])->pluck('tenant_id')->all())->toBe([7, 7, 7]);
});

it('R-08 refuses the bulk writes that bypass the company filter', function () {
    tenancy()->run(9, fn () => TenancyRow::create(['name' => 'B']));
    tenancy()->set(7);
    TenancyRow::create(['name' => 'A']);

    // No bulk write puts another company into tenant_id, however the column is written.
    expect(fn () => TenancyRow::query()->increment('id', 0, ['tenant_id' => 9]))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->decrement('id', 0, ['tenancy_rows.tenant_id' => 9]))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->increment('tenant_id', 2))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->incrementEach(['tenant_id' => 2]))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->decrementEach(['id' => 0], ['tenant_id' => 9]))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->update(['tenancy_rows.tenant_id' => 9]))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->update(['`tenancy_rows`.`TENANT_ID`' => 9]))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->touch('tenant_id'))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->truncate())->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->update(['name' => DB::raw("'x', tenant_id = 9")]))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->increment('id', 0, ['name' => DB::raw("'x', tenant_id = 9")]))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::query()->join('tenancy_rows as other', 'other.name', '=', 'tenancy_rows.name')
            ->update(['other.name' => 'joined']))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::insert(['name' => 'D', 'TENANT_ID' => 9]))->toThrow(LogicException::class)
        ->and(fn () => TenancyRow::insert(['name' => DB::raw("'D'), (9, 'E'")]))->toThrow(LogicException::class)
        ->and(DB::table('tenancy_rows')->orderBy('id')->pluck('tenant_id', 'name')->all())->toBe(['B' => 9, 'A' => 7]);

    // The same writes without tenant_id still work, on company 7's row only.
    expect(TenancyRow::query()->increment('id', 0, ['name' => 'A2']))->toBe(1)
        ->and(TenancyRow::query()->update(['tenancy_rows.name' => 'A3']))->toBe(1)
        ->and(DB::table('tenancy_rows')->orderBy('id')->pluck('name')->all())->toBe(['B', 'A3']);

    // An empty insert writes nothing.
    expect(TenancyRow::insert([]))->toBeTrue()
        ->and(TenancyRow::query()->insertOrIgnore([]))->toBe(0)
        ->and(DB::table('tenancy_rows')->count())->toBe(2);

    // forceDelete keeps the company filter and still reaches the soft-deleted rows.
    tenancy()->run(9, fn () => SoftTenancyRow::query()->delete());
    SoftTenancyRow::query()->delete();
    expect(SoftTenancyRow::query()->forceDelete())->toBe(1)
        ->and(DB::table('tenancy_rows')->pluck('tenant_id')->all())->toBe([9])
        ->and(TenancyRow::query()->forceDelete())->toBe(0);
});

it('throws when no company is set', function () {
    tenancy()->run(7, fn () => TenancyRow::create(['name' => 'A']));

    expect(tenancy()->has())->toBeFalse()
        ->and(fn () => tenancy()->id())->toThrow(MissingTenant::class)
        ->and(fn () => TenancyRow::query()->get())->toThrow(MissingTenant::class)
        ->and(fn () => TenancyRow::count())->toThrow(MissingTenant::class)
        ->and(fn () => TenancyRow::create(['name' => 'B']))->toThrow(MissingTenant::class)
        ->and(DB::table('tenancy_rows')->count())->toBe(1);
});

it('a queued job runs inside its company and clears it after', function () {
    TenancyJob::$seen = [];

    dispatch(new TenancyJob(7));
    expect(TenancyJob::$seen)->toBe([7])
        ->and(tenancy()->has())->toBeFalse();

    // Inside a request of company 9 the job still runs as its own company, and 9 comes back after.
    tenancy()->set(9);
    dispatch(new TenancyJob(7));
    expect(TenancyJob::$seen)->toBe([7, 7])
        ->and(tenancy()->id())->toBe(9)
        ->and(DB::table('tenancy_rows')->pluck('tenant_id')->all())->toBe([7, 7]);

    // A job without a public int tenantId is refused before it runs.
    expect(fn () => (new WithTenant)->handle(new class
    {
        public function __construct(protected int $tenantId = 7) {}
    }, fn () => null))->toThrow(MissingTenant::class);

    // The company comes back even when the code inside run() throws.
    expect(fn () => tenancy()->run(7, fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class)
        ->and(tenancy()->id())->toBe(9);
});
