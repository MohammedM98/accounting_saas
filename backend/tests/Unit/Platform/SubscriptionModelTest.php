<?php

namespace Tests\Unit\Platform\SubscriptionModel;

use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Modules\Platform\Enums\BillingCycle;
use App\Modules\Platform\Enums\SubscriptionStatus;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Models\Subscription;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StarterPlan;

/*
| The plans and subscriptions tables of database section 3 (PK-10-P2-01): plans global with a unique
| code; subscriptions company-owned (BelongsToTenant) with Subscription::forPlatform() the one read
| without the company scope, one current row per company through current_marker, every foreign key
| restrict; prices decimal strings; and the migration of decision 96: the registration plan starter
| and a trial for every company that has no subscription row.
*/

uses(RefreshDatabase::class);

afterEach(function () {
    app(TenantContext::class)->clear();
    Carbon::setTestNow();
});

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

it('R-08 a company reads only its own subscriptions', function () {
    $a = Tenant::factory()->withoutSubscription()->create();
    $b = Tenant::factory()->withoutSubscription()->create();
    $plan = Plan::factory()->basic()->create();
    $ours = asCompany($a, fn () => Subscription::factory()->create(['plan_id' => $plan->id, 'notes' => 'حوالة بنكية']));
    $theirs = asCompany($b, fn () => Subscription::factory()->create(['plan_id' => $plan->id]));

    asCompany($a, function () use ($a, $plan, $ours, $theirs) {
        expect(Subscription::pluck('id')->all())->toBe([$ours->id])
            ->and(Subscription::find($theirs->id))->toBeNull()
            ->and($ours->plan->is($plan))->toBeTrue()
            // tenant_id comes from the company, never from input.
            ->and(Subscription::create(['plan_id' => $plan->id, 'starts_at' => now(), 'is_current' => false,
                'tenant_id' => 999])->tenant_id)->toBe($a->id);
    });

    expect(fn () => Subscription::count())->toThrow(MissingTenant::class)
        // The audit row of the company never holds the notes (S5 SB-08).
        ->and($ours->refresh()->notes)->toBe('حوالة بنكية')
        ->and(AuditLog::query()->withoutGlobalScopes()->where('auditable_type', 'subscriptions')->where('auditable_id', $ours->id)
            ->sole()->new_values)->not->toHaveKey('notes')->toHaveKey('status');
});

it('forPlatform reads every company', function () {
    $a = Tenant::factory()->withoutSubscription()->create();
    $b = Tenant::factory()->withoutSubscription()->create();
    $plan = Plan::factory()->basic()->create();
    $ours = asCompany($a, fn () => Subscription::factory()->create(['plan_id' => $plan->id]));
    $theirs = asCompany($b, fn () => Subscription::factory()->create(['plan_id' => $plan->id]));

    // No company context is needed, and none is set by it.
    expect(Subscription::forPlatform()->whereIn('id', [$ours->id, $theirs->id])->orderBy('id')->pluck('tenant_id')->all())
        ->toBe([$a->id, $b->id])
        ->and(app(TenantContext::class)->id(...))->toThrow(MissingTenant::class)
        // Inside a company it still reads them all: it drops only the company scope.
        ->and(asCompany($a, fn () => Subscription::forPlatform()->whereIn('id', [$ours->id, $theirs->id])->count()))->toBe(2);
});

it('the database allows one current row per company', function () {
    $a = Tenant::factory()->withoutSubscription()->create();
    $b = Tenant::factory()->withoutSubscription()->create();
    $plan = Plan::factory()->basic()->create();

    asCompany($a, function () use ($plan) {
        $first = Subscription::factory()->create(['plan_id' => $plan->id]);

        expect(fn () => Subscription::factory()->create(['plan_id' => $plan->id]))->toThrow(UniqueConstraintViolationException::class);

        // Old rows are kept switched off; the marker follows the flag.
        $first->update(['is_current' => false]);
        $second = Subscription::factory()->active(BillingCycle::Monthly)->create(['plan_id' => $plan->id]);
        Subscription::factory()->create(['plan_id' => $plan->id, 'is_current' => false]);

        expect(DB::table('subscriptions')->whereNotNull('current_marker')->pluck('id')->all())->toBe([$second->id])
            ->and(Subscription::where('is_current', true)->sole()->is($second))->toBeTrue();
    });
    // Another company has its own current row.
    asCompany($b, fn () => Subscription::factory()->create(['plan_id' => $plan->id]));

    expect(collect(Schema::getIndexes('subscriptions'))->where('unique', true)->map(fn (array $i) => implode(',', $i['columns']))->sort()->values()->all())
        ->toBe(['id', 'tenant_id,current_marker', 'tenant_id,id'])
        ->and(collect(Schema::getIndexes('subscriptions'))->where('unique', false)->map(fn (array $i) => implode(',', $i['columns']))->sort()->values()->all())
        ->toContain('tenant_id,status')
        ->and(collect(Schema::getForeignKeys('subscriptions'))->map(fn (array $f) => [implode(',', $f['columns']), $f['foreign_table'],
            implode(',', $f['foreign_columns']), $f['on_delete'], $f['on_update']])->sortBy(0)->values()->all())->toBe([
                ['plan_id', 'plans', 'id', 'restrict', 'restrict'],
                ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
            ])
        // Restrict: a plan or a company with a subscription is never deleted.
        ->and(fn () => DB::table('plans')->where('id', $plan->id)->delete())->toThrow(QueryException::class, 'foreign key constraint')
        ->and(fn () => DB::table('tenants')->where('id', $a->id)->delete())->toThrow(QueryException::class, 'foreign key constraint');
});

it('plans are global and their code unique', function () {
    $a = Tenant::factory()->withoutSubscription()->create();
    $basic = Plan::factory()->basic()->create();
    $pro = Plan::factory()->pro()->create();

    // No company context is needed to read a plan, and every company reads the same rows.
    expect(Plan::whereIn('code', ['basic', 'pro'])->orderBy('id')->pluck('code')->all())->toBe(['basic', 'pro'])
        ->and(asCompany($a, fn () => Plan::whereIn('code', ['basic', 'pro'])->count()))->toBe(2)
        ->and(Schema::hasColumn('plans', 'tenant_id'))->toBeFalse()
        ->and(fn () => Plan::factory()->basic()->create())->toThrow(UniqueConstraintViolationException::class)
        ->and(collect(Schema::getIndexes('plans'))->where('unique', true)->map(fn (array $i) => implode(',', $i['columns']))->sort()->values()->all())
        ->toBe(['code', 'id'])
        ->and($basic->only('code', 'max_users', 'max_branches', 'trial_days', 'currency_code', 'is_active'))
        ->toBe(['code' => 'basic', 'max_users' => 2, 'max_branches' => 1, 'trial_days' => 14, 'currency_code' => 'USD', 'is_active' => true])
        ->and($pro->only('code', 'max_users', 'max_branches'))->toBe(['code' => 'pro', 'max_users' => 10, 'max_branches' => 5])
        // A plan's audit rows are the platform's (tenant_id NULL), never a company's.
        ->and(AuditLog::query()->withoutGlobalScopes()->where('auditable_type', 'plans')->pluck('tenant_id')->all())->toBe([null, null]);

    // Even a plan written inside a company's context logs as the platform.
    asCompany($a, fn () => $pro->update(['name_ar' => 'المتقدمة']));
    expect(AuditLog::query()->withoutGlobalScopes()->where('auditable_type', 'plans')->where('event', 'updated')->sole()->tenant_id)->toBeNull();

    $unlimited = Plan::factory()->create(['code' => 'big', 'max_users' => null, 'max_branches' => null, 'features' => ['import' => true]]);
    expect($unlimited->refresh()->only('max_users', 'max_branches', 'features'))
        ->toBe(['max_users' => null, 'max_branches' => null, 'features' => ['import' => true]]);
});

it('prices are decimal strings', function () {
    $tenant = Tenant::factory()->withoutSubscription()->create();
    $basic = Plan::factory()->basic()->create();
    $pro = Plan::factory()->pro()->create();

    expect($basic->refresh()->only('price_monthly', 'price_yearly'))->toBe(['price_monthly' => '20.0000', 'price_yearly' => '200.0000'])
        ->and($pro->refresh()->only('price_monthly', 'price_yearly'))->toBe(['price_monthly' => '50.0000', 'price_yearly' => '500.0000'])
        ->and(DB::table('plans')->where('id', $basic->id)->value('price_monthly'))->toBe('20.0000')
        ->and($basic->toArray())->toMatchArray(['price_monthly' => '20.0000', 'price_yearly' => '200.0000'])
        ->and(Plan::factory()->create(['code' => 'max', 'price_yearly' => '99999999999999.9999'])->refresh()->price_yearly)
        ->toBe('99999999999999.9999');

    $row = asCompany($tenant, fn () => Subscription::factory()->active(BillingCycle::Yearly)->create(['plan_id' => $pro->id, 'notes' => 'حوالة بنكية'])->refresh());
    expect($row->status)->toBe(SubscriptionStatus::Active)
        ->and($row->billing_cycle)->toBe(BillingCycle::Yearly)
        ->and($row->is_current)->toBeTrue()
        ->and($row->starts_at)->toBeInstanceOf(Carbon::class)
        ->and($row->current_period_ends_at)->toBeInstanceOf(Carbon::class)
        ->and($row->trial_ends_at)->toBeNull()
        ->and(array_map(fn (SubscriptionStatus $s) => $s->value, SubscriptionStatus::cases()))->toBe(['trial', 'active', 'expired', 'suspended'])
        ->and(array_map(fn (BillingCycle $c) => $c->value, BillingCycle::cases()))->toBe(['monthly', 'yearly']);
});

it('a fresh database has the registration plan and every company a current row (decision 96)', function () {
    // The migration ran with RefreshDatabase: the registration plan is there, and config names it.
    $starter = Plan::where('code', 'starter')->sole();
    expect(config('platform.default_plan'))->toBe('starter')
        ->and(config('platform.billing_currencies'))->toBe(['USD'])
        ->and($starter->only('name_ar', 'max_users', 'max_branches', 'price_monthly', 'price_yearly', 'currency_code', 'trial_days', 'is_active'))
        ->toBe(['name_ar' => 'باقة البداية', 'max_users' => 5, 'max_branches' => 3, 'price_monthly' => '20.0000',
            'price_yearly' => '200.0000', 'currency_code' => 'USD', 'trial_days' => 14, 'is_active' => true]);

    // Companies that existed before PK-10: one with a row already, one without.
    $paying = Tenant::factory()->withoutSubscription()->create();
    $old = Tenant::factory()->withoutSubscription()->create(['timezone' => 'Asia/Hebron']);
    $others = Tenant::factory()->withoutSubscription()->count(3)->create();
    $basic = Plan::factory()->basic()->create();
    $kept = asCompany($paying, fn () => Subscription::factory()->active(BillingCycle::Monthly)->create(['plan_id' => $basic->id]));
    $auditRows = AuditLog::query()->withoutGlobalScopes()->count();

    Carbon::setTestNow('2026-06-15 10:00:00'); // 13:00 on 15/06 in Hebron (UTC+3)
    StarterPlan::restore(batch: 2); // several batches: no company is skipped

    $trial = DB::table('subscriptions')->where('tenant_id', $old->id)->get();
    expect($trial)->toHaveCount(1)
        ->and((array) $trial[0])->toMatchArray(['plan_id' => $starter->id, 'status' => 'trial', 'billing_cycle' => null,
            'starts_at' => '2026-06-15 10:00:00', 'current_period_ends_at' => null, 'is_current' => 1, 'current_marker' => 1,
            // 14 days: the last covered day is 29/06, so the trial ends at Hebron's midnight that starts 30/06.
            'trial_ends_at' => '2026-06-29 21:00:00'])
        // The company that had a row keeps it alone; the plan is not inserted twice; no audit row is written.
        ->and(DB::table('subscriptions')->where('tenant_id', $paying->id)->pluck('id')->all())->toBe([$kept->id])
        ->and(DB::table('subscriptions')->whereIn('tenant_id', $others->modelKeys())->where('is_current', true)->count())->toBe(3)
        ->and(Plan::where('code', 'starter')->count())->toBe(1)
        ->and(AuditLog::query()->withoutGlobalScopes()->count())->toBe($auditRows);
});
