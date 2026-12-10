<?php

namespace Tests\Feature\Platform\PlatformCompanies;

use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Models\Plan;
use App\Support\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

/*
| The platform owner's companies (docs/packages/PK-10.md PK-10-P3-06; screens S5-05 and S5-06 part 5):
| GET /api/v1/platform/companies lists every company with its owner, current plan, end and counts,
| filtered, sorted and paged, with meta.stats; its export is one Excel file of at most 10,000 rows
| and a platform audit row exported; GET /api/v1/platform/companies/{id} answers the company, its
| owner, usage, subscriptions and its platform events, and nothing of its books (S5 section 1.2).
| Today is 15/06/2026 10:00 UTC.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-06-15 10:00:00'));

afterEach(function () {
    app(TenantContext::class)->clear();
    Carbon::setTestNow();
});

function owner(): User
{
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => bcrypt('password'), 'created_at' => now(), 'updated_at' => now()]);

    return User::forSignIn()->findOrFail($id);
}

function plan(string $code): Plan
{
    return Plan::query()->where('code', $code)->first()
        ?? ($code === 'basic' ? Plan::factory()->basic()->create() : Plan::factory()->pro()->create());
}

/**
 * A company made at $createdAt with one current row ($status on $plan, its end $end) unless $status is
 * null, and its owner user ($ownerEmail).
 *
 * @param  array<string, mixed>  $attributes
 */
function company(string $name, ?Plan $plan, ?string $status, ?string $cycle = null, ?string $end = null,
    string $createdAt = '2026-06-01 09:00:00', array $attributes = [], ?string $ownerEmail = null): Tenant
{
    $tenant = Tenant::factory()->withoutSubscription()->create(['name' => $name] + $attributes);
    DB::table('tenants')->where('id', $tenant->id)->update(['created_at' => $createdAt]);
    if ($status !== null && $plan !== null) {
        DB::table('subscriptions')->insert(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'status' => $status,
            'billing_cycle' => $cycle, 'starts_at' => '2026-05-01 00:00:00',
            'trial_ends_at' => $status === 'trial' ? $end : null,
            'current_period_ends_at' => $status === 'trial' ? null : $end,
            'suspended_at' => $status === 'suspended' ? '2026-06-10 00:00:00' : null,
            'is_current' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
    app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create([
        'name' => "مالك {$name}", 'email' => $ownerEmail ?? 'owner'.$tenant->id.'@company.test', 'is_owner' => true]));

    return $tenant->refresh();
}

/**
 * The users of $tenant besides its owner: each [is_active, last_login_at].
 *
 * @param  list<array{bool, ?string}>  $users
 */
function users(Tenant $tenant, array $users): void
{
    app(TenantContext::class)->run($tenant->id, function () use ($users) {
        foreach ($users as [$active, $login]) {
            User::factory()->create(['is_active' => $active, 'last_login_at' => $login]);
        }
    });
}

/** @return list<string> the names a list answer shows, in order */
function names(string $query): array
{
    return array_column((array) getJson('/api/v1/platform/companies'.$query)->assertOk()->json('data'), 'name');
}

it('lists companies with their owner, plan and end date', function () {
    $starter = plan('starter');
    $pro = plan('pro');
    $a = company('شركة الأمل', $starter, 'trial', end: '2026-06-19 21:00:00', createdAt: '2026-04-10 08:00:00',
        attributes: ['legal_name' => 'شركة الأمل م.خ.م', 'tax_number' => '562233445']);
    $b = company('شركة البناء', $pro, 'active', 'yearly', '2027-05-01 21:00:00', '2026-06-02 08:00:00');
    company('شركة الجبل', null, null, createdAt: '2026-03-01 08:00:00'); // no current row: expired (V-33)
    users($a, [[true, '2026-06-14 07:00:00'], [false, '2026-06-15 09:00:00'], [true, null]]);

    $response = actingAs(owner())->getJson('/api/v1/platform/companies')->assertOk();

    expect(array_column((array) $response->json('data'), 'name'))->toBe(['شركة البناء', 'شركة الأمل', 'شركة الجبل'])
        ->and($response->json('data.1'))->toBe([
            'id' => $a->id,
            'name' => 'شركة الأمل',
            'legal_name' => 'شركة الأمل م.خ.م',
            'tax_number' => '562233445',
            'status' => 'active',
            'created_at' => '2026-04-10T08:00:00Z',
            'owner' => ['id' => User::forSignIn()->where('tenant_id', $a->id)->where('is_owner', true)->value('id'),
                'name' => 'مالك شركة الأمل', 'email' => 'owner'.$a->id.'@company.test'],
            'subscription' => ['id' => DB::table('subscriptions')->where('tenant_id', $a->id)->value('id'), 'status' => 'trial',
                'billing_cycle' => null, 'trial_ends_at' => '2026-06-19T21:00:00Z', 'current_period_ends_at' => null,
                'plan' => ['id' => $starter->id, 'code' => 'starter', 'name_ar' => 'باقة البداية']],
            'ends_at' => '2026-06-19T21:00:00Z',
            'users_count' => 3, // the owner and two active users; the switched-off one is not counted (V-32)
            'last_login_at' => '2026-06-15T09:00:00Z', // the latest of every user of the company
        ])
        ->and($response->json('data.0.subscription.plan.code'))->toBe('pro')
        ->and($response->json('data.0.ends_at'))->toBe('2027-05-01T21:00:00Z')
        ->and($response->json('data.0.users_count'))->toBe(1)
        ->and($response->json('data.0.last_login_at'))->toBeNull()
        ->and($response->json('data.2.subscription'))->toBeNull()
        ->and($response->json('data.2.ends_at'))->toBeNull()
        ->and($response->json('meta'))->toBe(['page' => 1, 'per_page' => 25, 'total' => 3,
            'stats' => ['total' => 3, 'trial_count' => 1, 'active_count' => 1, 'inactive_count' => 1]]);

    // Sorted by name, by the end (no end first), and by the latest sign-in; paged.
    expect(names('?sort=name'))->toBe(['شركة الأمل', 'شركة البناء', 'شركة الجبل'])
        ->and(names('?sort=-ends_at'))->toBe(['شركة البناء', 'شركة الأمل', 'شركة الجبل'])
        ->and(names('?sort=ends_at'))->toBe(['شركة الأمل', 'شركة البناء', 'شركة الجبل']) // no end last, either way
        // A cleared search box or filter sends an empty value: no search, no filter (conventions C4).
        ->and(names('?search=&sort=&filter[status]=&filter[plan_id]=&filter[subscription_status]=&filter[ends_within]='))
        ->toBe(['شركة البناء', 'شركة الأمل', 'شركة الجبل'])
        ->and(names('?sort=-last_login_at'))->toBe(['شركة الأمل', 'شركة البناء', 'شركة الجبل'])
        ->and(names('?per_page=2&page=2'))->toBe(['شركة الجبل']);
    getJson('/api/v1/platform/companies?sort=tax_number')->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    getJson('/api/v1/platform/companies?per_page=101')->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    // A company user is refused (S5-05 part 8).
    $accountant = app(TenantContext::class)->run($a->id, fn () => User::factory()->create());
    app(TenantContext::class)->clear();
    actingAs($accountant)->getJson('/api/v1/platform/companies')->assertStatus(403)->assertJsonPath('code', 'forbidden');
});

it('filters by state, plan and ends_within', function () {
    $starter = plan('starter');
    $basic = plan('basic');
    $pro = plan('pro');
    company('شركة الأمل', $starter, 'trial', end: '2026-06-19 21:00:00', attributes: ['tax_number' => '562233445']);
    company('شركة البناء', $starter, 'trial', end: '2026-06-14 21:00:00'); // past its end: expired before the job runs
    company('شركة الدار', $basic, 'active', 'monthly', '2026-07-10 21:00:00', ownerEmail: 'dar@owner.test');
    company('شركة الهدى', $pro, 'active', 'yearly', '2027-05-01 21:00:00', attributes: ['status' => 'suspended']);
    company('شركة الحرية', $pro, 'suspended', 'monthly', '2026-06-25 21:00:00');
    getJson('/api/v1/platform/companies')->assertStatus(401); // a guest gets no list
    actingAs(owner());

    expect(names('?filter[subscription_status]=trial'))->toBe(['شركة الأمل'])
        ->and(names('?filter[subscription_status]=expired'))->toBe(['شركة البناء'])
        ->and(names('?filter[subscription_status]=active&sort=name'))->toBe(['شركة الدار', 'شركة الهدى'])
        ->and(names('?filter[subscription_status]=suspended'))->toBe(['شركة الحرية'])
        ->and(names("?filter[plan_id]={$pro->id}&sort=name"))->toBe(['شركة الحرية', 'شركة الهدى'])
        ->and(names('?filter[status]=suspended'))->toBe(['شركة الهدى'])
        // ends_at within the next 30 days: after now and on or before 15/07 10:00 (the past trial and next year's period are out).
        ->and(names('?filter[ends_within]=30&sort=ends_at'))->toBe(['شركة الأمل', 'شركة الحرية', 'شركة الدار'])
        ->and(names('?filter[ends_within]=7'))->toBe(['شركة الأمل'])
        ->and(names('?search=562233'))->toBe(['شركة الأمل'])
        ->and(names('?search=dar@owner'))->toBe(['شركة الدار'])
        ->and(names('?search=الهدى'))->toBe(['شركة الهدى'])
        ->and(names('?search=%25'))->toBe([]); // a wildcard is searched as itself

    $ids = Tenant::query()->whereIn('name', ['شركة الدار', 'شركة الأمل'])->pluck('id')->all();
    expect(names('?sort=name&filter[ids][]='.$ids[0].'&filter[ids][]='.$ids[1]))->toBe(['شركة الأمل', 'شركة الدار']);

    // The strip counts over the filters.
    expect(getJson("/api/v1/platform/companies?filter[plan_id]={$pro->id}")->json('meta.stats'))
        ->toBe(['total' => 2, 'trial_count' => 0, 'active_count' => 1, 'inactive_count' => 1]);

    foreach (['filter[subscription_status]=paid', 'filter[plan_id]=99999', 'filter[status]=blocked', 'filter[ends_within]=0',
        'filter[ids][]=x', 'filter[unknown]=1'] as $bad) {
        getJson("/api/v1/platform/companies?{$bad}")->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }
});

it('the counts of a page come from one query', function () {
    $owner = owner();
    $count = function () use ($owner): array {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });
        actingAs($owner)->getJson('/api/v1/platform/companies?sort=-last_login_at')->assertOk();
        DB::flushQueryLog();

        return $queries;
    };
    $make = function (int $n) {
        for ($i = 0; $i < $n; $i++) {
            $tenant = company("شركة {$i}", plan('starter'), 'trial', end: '2026-06-30 21:00:00');
            users($tenant, [[true, '2026-06-10 08:00:00'], [false, null]]);
        }
    };

    $make(2);
    $small = $count();
    app('events')->forget(QueryExecuted::class);
    $make(10);
    $large = $count();

    // The same queries for 2 companies as for 12, at most three (the strip, the page); one reads users.
    expect(count($large))->toBe(count($small))
        ->and(count($large))->toBeLessThanOrEqual(3)
        ->and(array_filter($large, fn (string $sql) => str_contains($sql, '`users`')))->toHaveCount(1);
});

it('the detail holds no field of the books', function () {
    $basic = plan('basic');
    $tenant = company('شركة الدار', $basic, 'active', 'monthly', '2026-07-01 21:00:00', '2026-04-10 08:00:00',
        ['legal_name' => 'الدار م.خ.م', 'tax_number' => '562233445']);
    DB::table('subscriptions')->insert(['tenant_id' => $tenant->id, 'plan_id' => plan('starter')->id, 'status' => 'expired',
        'billing_cycle' => null, 'starts_at' => '2026-04-10 08:00:00', 'trial_ends_at' => '2026-04-25 21:00:00',
        'is_current' => false, 'created_at' => now(), 'updated_at' => now()]);
    users($tenant, [[true, '2026-06-14 07:00:00'], [false, null]]);
    app(TenantContext::class)->run($tenant->id, function () {
        Branch::factory()->create();
        Branch::factory()->create(['is_active' => false]);
    });
    $owner = User::forSignIn()->where('tenant_id', $tenant->id)->where('is_owner', true)->sole();
    DB::table('users')->where('id', $owner->id)->update(['phone' => '0599000000', 'email_verified_at' => '2026-04-10 08:05:00',
        'last_login_at' => '2026-06-13 08:00:00']);

    $response = actingAs(owner())->getJson("/api/v1/platform/companies/{$tenant->id}")->assertOk();

    $plan = ['id', 'code', 'name_ar', 'max_users', 'max_branches'];
    $subscription = ['id', 'status', 'billing_cycle', 'starts_at', 'trial_ends_at', 'current_period_ends_at', 'suspended_at', 'notes', 'plan'];
    expect(array_keys((array) $response->json('data')))->toBe(['id', 'name', 'legal_name', 'tax_number', 'country_code',
        'base_currency_code', 'timezone', 'status', 'created_at', 'owner', 'usage', 'subscription', 'subscriptions', 'events'])
        ->and($response->json('data.owner'))->toBe(['id' => $owner->id, 'name' => 'مالك شركة الدار', 'email' => $owner->email,
            'phone' => '0599000000', 'email_verified_at' => '2026-04-10T08:05:00Z', 'last_login_at' => '2026-06-13T08:00:00Z'])
        ->and($response->json('data.usage'))->toBe(['users_count' => 2, 'branches_count' => 1]) // active ones only
        ->and(array_keys((array) $response->json('data.subscription')))->toBe($subscription)
        ->and(array_keys((array) $response->json('data.subscription.plan')))->toBe($plan)
        ->and($response->json('data.subscription.status'))->toBe('active')
        ->and($response->json('data.subscription.current_period_ends_at'))->toBe('2026-07-01T21:00:00Z')
        ->and($response->json('data.subscription.plan.code'))->toBe('basic')
        ->and(array_column((array) $response->json('data.subscriptions'), 'status'))->toBe(['active', 'expired']) // newest first
        ->and(array_keys((array) $response->json('data.subscriptions.1')))->toBe($subscription)
        ->and($response->json('data.name'))->toBe('شركة الدار')
        ->and($response->json('data.tax_number'))->toBe('562233445')
        ->and($response->json('data.created_at'))->toBe('2026-04-10T08:00:00Z')
        ->and($response->json('meta.events'))->toBe(['page' => 1, 'per_page' => 25, 'total' => 0]);

    // Nothing of a company's books, nor a count of them, anywhere in the answer (S5 section 1.2).
    $body = (string) $response->getContent();
    foreach (['account', 'journal', 'entr', 'part', 'invoice', 'voucher', 'cheque', 'attachment', 'setting', 'balance', 'amount'] as $word) {
        expect($body)->not->toContain($word);
    }

    getJson('/api/v1/platform/companies/999999')->assertStatus(404)->assertJsonPath('code', 'not_found');
    getJson("/api/v1/platform/companies/{$tenant->id}?events_page=0")->assertStatus(422)->assertJsonPath('code', 'validation_failed');
});

it('events show only the company\'s platform rows', function () {
    $platformOwner = owner();
    $tenant = company('شركة الدار', plan('starter'), 'trial', end: '2026-06-30 21:00:00');
    $other = company('شركة الهدى', plan('starter'), 'trial', end: '2026-06-30 21:00:00');
    $subscription = (int) DB::table('subscriptions')->where('tenant_id', $tenant->id)->value('id');
    $otherSubscription = (int) DB::table('subscriptions')->where('tenant_id', $other->id)->value('id');
    $row = fn (string $type, int $id, string $minute, ?int $user = null) => AuditLog::writeWithoutCompany(['user_id' => $user,
        'event' => 'updated', 'auditable_type' => $type, 'auditable_id' => $id, 'new_values' => ['minute' => $minute]]);

    Carbon::setTestNow('2026-06-15 09:00:00');
    $first = $row('subscriptions', $subscription, '09:00');
    Carbon::setTestNow('2026-06-15 09:30:00');
    $second = $row('tenants', $tenant->id, '09:30', $platformOwner->id);
    $row('tenants', $other->id, 'other company');
    $row('subscriptions', $otherSubscription, 'other subscription');
    $row('plans', plan('starter')->id, 'a plan');
    $row('users', $platformOwner->id, 'the platform owner');
    // The company's own row about its subscription (tenant_id set) is not a platform event.
    app(TenantContext::class)->run($tenant->id, fn () => AuditLog::query()->create(['event' => 'updated',
        'auditable_type' => 'subscriptions', 'auditable_id' => $subscription, 'new_values' => ['minute' => 'company row']]));
    app(TenantContext::class)->clear();
    Carbon::setTestNow('2026-06-15 10:00:00');

    $response = actingAs($platformOwner)->getJson("/api/v1/platform/companies/{$tenant->id}")->assertOk();

    expect($response->json('data.events'))->toBe([
        ['id' => $second->id, 'event' => 'updated', 'created_at' => '2026-06-15T09:30:00Z',
            'user' => ['id' => $platformOwner->id, 'name' => 'Owner'], 'new_values' => ['minute' => '09:30']],
        ['id' => $first->id, 'event' => 'updated', 'created_at' => '2026-06-15T09:00:00Z',
            'user' => null, 'new_values' => ['minute' => '09:00']],
    ]);

    // 25 a page, the latest first; events_page reads the older ones.
    for ($i = 0; $i < 24; $i++) {
        $row('tenants', $tenant->id, "later {$i}");
    }
    $page1 = getJson("/api/v1/platform/companies/{$tenant->id}")->assertOk();
    $page2 = getJson("/api/v1/platform/companies/{$tenant->id}?events_page=2")->assertOk();
    expect($page1->json('data.events'))->toHaveCount(25)
        ->and($page1->json('meta.events'))->toBe(['page' => 1, 'per_page' => 25, 'total' => 26])
        ->and(array_column((array) $page2->json('data.events'), 'id'))->toBe([$first->id]);

    // The current row's state is V-33's, as the list shows it: a trial past its end is expired before the job runs.
    DB::table('subscriptions')->where('id', $subscription)->update(['trial_ends_at' => '2026-06-15 09:00:00']);
    expect(getJson("/api/v1/platform/companies/{$tenant->id}")->json('data.subscription.status'))->toBe('expired')
        ->and(names("?filter[ids][]={$tenant->id}&filter[subscription_status]=expired"))->toBe(['شركة الدار']);
});

it('the export refuses 10,001 rows and writes an exported audit row', function () {
    $platformOwner = owner();
    $kept = company('شركة الدار', plan('starter'), 'trial', end: '2026-06-30 21:00:00', attributes: ['tax_number' => '562233445']);
    $rows = [];
    for ($i = 0; $i < 10000; $i++) {
        $rows[] = ['name' => "شركة {$i}", 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'];
    }
    foreach (array_chunk($rows, 1000) as $chunk) {
        DB::table('tenants')->insert($chunk);
    }

    actingAs($platformOwner)->getJson('/api/v1/platform/companies/export?format=xlsx')
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    getJson('/api/v1/platform/companies/export')->assertStatus(422)->assertJsonPath('code', 'validation_failed'); // format is required
    expect(DB::table('audit_logs')->where('event', 'exported')->exists())->toBeFalse();

    $response = get("/api/v1/platform/companies/export?format=xlsx&filter[ids][]={$kept->id}")->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and((string) $response->headers->get('Content-Disposition'))->toContain('2026-06-15.xlsx');

    $file = tempnam(sys_get_temp_dir(), 'companies');
    file_put_contents($file, $response->streamedContent());
    $reader = new Reader;
    $reader->open($file);
    $cells = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $line) {
            $cells[] = $line->toArray();
        }
    }
    $reader->close();
    unlink($file);
    expect($cells)->toBe([
        ['الشركة', 'الاسم القانوني', 'الرقم الضريبي', 'المالك', 'بريد المالك', 'تاريخ التسجيل', 'الباقة', 'حالة الاشتراك',
            'تنتهي في', 'حالة الشركة', 'المستخدمون', 'آخر دخول'],
        ['شركة الدار', '', '562233445', 'مالك شركة الدار', 'owner'.$kept->id.'@company.test', '2026-06-01', 'باقة البداية', 'تجربة',
            '2026-06-30', 'نشطة', '1', ''],
    ]);

    $audit = DB::table('audit_logs')->where('event', 'exported')->sole();
    $values = (array) json_decode((string) $audit->new_values, true);
    ksort($values); // a JSON column keeps its keys in its own order
    expect($audit->tenant_id)->toBeNull()
        ->and($audit->user_id)->toBe($platformOwner->id)
        ->and($values)->toBe(['export' => 'platform_companies', 'format' => 'xlsx', 'rows' => 1]);
});
