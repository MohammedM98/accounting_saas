<?php

namespace Tests\Unit\Core\AuditLogModel;

use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/*
| The audit_logs table of database section 3 (PK-03): append-only (R-11: the model and its queries
| refuse every change and delete), company-owned for reads (R-08), and a platform event or a failed
| sign-in of an unknown email written with no company through AuditLog::writeWithoutCompany(), the
| one write without a company (R-08 allow-list).
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

it('R-11 update and delete throw', function () {
    $a = Tenant::factory()->create();
    $log = asCompany($a, fn () => AuditLog::factory()->create(['event' => 'created', 'new_values' => ['name' => 'الفرع الرئيسي']]));
    $platform = AuditLog::writeWithoutCompany(['event' => 'updated', 'auditable_type' => 'tenants', 'auditable_id' => $a->id,
        'old_values' => ['status' => 'active'], 'new_values' => ['status' => 'suspended']]);
    $stored = fn () => DB::table('audit_logs')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $before = $stored();

    asCompany($a, function () use ($log) {
        $fresh = AuditLog::whereKey($log->id)->sole();
        $writes = [
            'update' => fn () => $fresh->update(['event' => 'deleted']),
            'save' => fn () => $fresh->forceFill(['new_values' => ['name' => 'x']])->save(),
            'saveQuietly' => fn () => $fresh->saveQuietly(),
            'touch' => fn () => $fresh->touch(),
            'increment' => fn () => $fresh->increment('auditable_id'),
            'delete' => fn () => $fresh->delete(),
            'deleteQuietly' => fn () => $fresh->deleteQuietly(),
            'forceDelete' => fn () => $fresh->forceDelete(),
            'destroy' => fn () => AuditLog::destroy($fresh->id),
            'query update' => fn () => AuditLog::whereKey($fresh->id)->update(['event' => 'deleted']),
            'query increment' => fn () => AuditLog::query()->increment('auditable_id'),
            'query delete' => fn () => AuditLog::whereKey($fresh->id)->delete(),
            'query forceDelete' => fn () => AuditLog::query()->forceDelete(),
            'truncate' => fn () => AuditLog::truncate(),
            'upsert' => fn () => AuditLog::query()->upsert([['id' => $fresh->id, 'event' => 'deleted']], ['id']),
        ];
        foreach ($writes as $name => $write) {
            expect($write)->toThrow(LogicException::class, null, $name);
        }
    });

    // A row with no company is refused too, with or without a company set.
    expect(fn () => $platform->delete())->toThrow(LogicException::class)
        ->and(fn () => $platform->update(['event' => 'deleted']))->toThrow(LogicException::class)
        ->and($stored())->toBe($before)
        // Append-only: created_at only, set when the row is written.
        ->and(Schema::hasColumn('audit_logs', 'updated_at'))->toBeFalse()
        ->and($log->created_at)->not->toBeNull()
        ->and($log->getAttributes())->not->toHaveKey('updated_at');
});

it('R-08 a company reads only its rows', function () {
    // Made without model events: the rows Audited would write are not this test's.
    [$a, $b, $sami, $rami] = Model::withoutEvents(function () {
        $a = Tenant::factory()->create();
        $b = Tenant::factory()->create();

        return [$a, $b, asCompany($a, fn () => User::factory()->create()), asCompany($b, fn () => User::factory()->create())];
    });
    $ours = asCompany($a, fn () => AuditLog::factory()->create(['user_id' => $sami->id]));
    $theirs = asCompany($b, fn () => AuditLog::factory()->create(['user_id' => $rami->id]));
    $platform = AuditLog::writeWithoutCompany(['event' => 'login_failed', 'new_values' => ['email' => 'nobody@example.com']]);

    asCompany($a, function () use ($a, $ours, $theirs, $platform) {
        expect(AuditLog::pluck('id')->all())->toBe([$ours->id])
            ->and(AuditLog::find($theirs->id))->toBeNull()
            ->and(AuditLog::find($platform->id))->toBeNull()
            // tenant_id comes from the company, never from input.
            ->and(AuditLog::create(['event' => 'created', 'tenant_id' => 999])->tenant_id)->toBe($a->id);
    });

    // The database refuses a row of company A that names company B's user (composite key).
    expect(fn () => asCompany($a, fn () => AuditLog::factory()->create(['user_id' => $rami->id])))->toThrow(QueryException::class)
        ->and(fn () => AuditLog::count())->toThrow(MissingTenant::class)
        ->and(DB::table('audit_logs')->count())->toBe(4);
});

it('a platform event has no company', function () {
    // Made without model events: the rows Audited would write are not this test's.
    [$a, $sami] = Model::withoutEvents(function () {
        $a = Tenant::factory()->create();

        return [$a, asCompany($a, fn () => User::factory()->create())];
    });
    DB::table('users')->insert(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner', 'email' => 'owner@platform.test', 'password' => 'x']);
    $owner = (int) DB::table('users')->where('email', 'owner@platform.test')->value('id');

    // A platform event of the platform owner, who has no company: the user key is not checked with no company.
    $suspended = AuditLog::writeWithoutCompany(['user_id' => $owner, 'event' => 'updated', 'auditable_type' => 'tenants', 'auditable_id' => $a->id,
        'old_values' => ['status' => 'active'], 'new_values' => ['status' => 'suspended'], 'ip_address' => '10.0.0.1', 'user_agent' => 'Firefox']);
    // A failed sign-in of an unknown email names nobody.
    $unknown = AuditLog::writeWithoutCompany(['event' => 'login_failed', 'new_values' => ['email' => 'nobody@example.com']]);

    expect($suspended->exists)->toBeTrue()
        ->and($suspended->only('tenant_id', 'user_id', 'event', 'auditable_type', 'auditable_id', 'old_values', 'new_values'))->toBe([
            'tenant_id' => null, 'user_id' => $owner, 'event' => 'updated', 'auditable_type' => 'tenants', 'auditable_id' => $a->id,
            'old_values' => ['status' => 'active'], 'new_values' => ['status' => 'suspended'],
        ])
        ->and($suspended->created_at)->not->toBeNull()
        ->and((array) DB::table('audit_logs')->where('id', $unknown->id)->first(['tenant_id', 'user_id', 'event', 'new_values']))
        ->toBe(['tenant_id' => null, 'user_id' => null, 'event' => 'login_failed', 'new_values' => '{"email": "nobody@example.com"}'])
        // writeWithoutCompany never takes a company: a company row goes through the model.
        ->and(fn () => AuditLog::writeWithoutCompany(['tenant_id' => $a->id, 'event' => 'created']))->toThrow(LogicException::class)
        ->and(fn () => asCompany($a, fn () => AuditLog::writeWithoutCompany(['event' => 'created'])))->toThrow(LogicException::class)
        // It names only a platform user (no key checks it), and loses no misspelled column.
        ->and(fn () => AuditLog::writeWithoutCompany(['event' => 'updated', 'user_id' => $sami->id]))->toThrow(LogicException::class)
        ->and(fn () => AuditLog::writeWithoutCompany(['event' => 'updated', 'user_id' => $owner + 1000]))->toThrow(LogicException::class)
        ->and(fn () => AuditLog::writeWithoutCompany(['event' => 'updated', 'old_value' => ['status' => 'active']]))->toThrow(LogicException::class)
        // A NULL company, as AuditLogger works it out, is accepted.
        ->and(AuditLog::writeWithoutCompany(['tenant_id' => null, 'event' => 'login_failed'])->tenant_id)->toBeNull()
        ->and(DB::table('audit_logs')->count())->toBe(3)
        // A company row still checks its user against the company.
        ->and(fn () => DB::table('audit_logs')->insert(['tenant_id' => $a->id, 'user_id' => $owner, 'event' => 'created']))->toThrow(QueryException::class);

    // The table of database.md: created_at defaults to CURRENT_TIMESTAMP, the three indexes, the two foreign keys.
    $id = DB::table('audit_logs')->insertGetId(['event' => 'created']);
    expect(DB::table('audit_logs')->where('id', $id)->value('created_at'))->not->toBeNull()
        ->and(Schema::getColumnListing('audit_logs'))->toBe(['id', 'tenant_id', 'user_id', 'event', 'auditable_type', 'auditable_id',
            'old_values', 'new_values', 'ip_address', 'user_agent', 'created_at'])
        ->and(collect(Schema::getIndexes('audit_logs'))->map(fn (array $i) => ($i['unique'] ? 'unique ' : '').implode(',', $i['columns']))->sort()->values()->all())
        ->toBe(['tenant_id,auditable_type,auditable_id', 'tenant_id,created_at', 'tenant_id,user_id', 'unique id'])
        ->and(collect(Schema::getForeignKeys('audit_logs'))->map(fn (array $f) => [$f['columns'], $f['foreign_table'], $f['foreign_columns'], $f['on_delete'], $f['on_update']])->sortBy(fn ($f) => count($f[0]))->values()->all())
        ->toBe([
            [['tenant_id'], 'tenants', ['id'], 'restrict', 'restrict'],
            [['tenant_id', 'user_id'], 'users', ['tenant_id', 'id'], 'restrict', 'restrict'],
        ]);
});
