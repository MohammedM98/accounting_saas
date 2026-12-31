<?php

namespace Tests\Rules\R11;

use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Support\AuditLogger;
use App\Support\TenantContext;
use Database\Seeders\DemoCompanySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use LogicException;
use RuntimeException;
use Tests\Arch\Scan;
use Tests\Support\RuleCodes;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\seed;
use function Pest\Laravel\withHeaders;

/*
| R-11: every create, change and delete of a company's record writes one audit_logs row through the
| Audited trait and AuditLogger, inside the action's transaction, with the values before and after and
| never a password or a two-factor secret; the log itself never changes and has no write route.
| PK-03-P3-01 has the models of PK-01 to PK-03; each later package adds its actions here. The security
| events (sign-in, password, two-factor) are wired and tested by PK-03-P3-02 (SecurityLogTest).
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/**
 * The audit rows written since row $after, read as stored, the JSON decoded.
 *
 * @return array<int, array<string, mixed>>
 */
function logsAfter(int $after = 0): array
{
    return DB::table('audit_logs')->where('id', '>', $after)->orderBy('id')->get()->map(function ($row) {
        $row = (array) $row;
        $row['old_values'] = json_decode($row['old_values'] ?? 'null', true);
        $row['new_values'] = json_decode($row['new_values'] ?? 'null', true);

        return $row;
    })->all();
}

function lastLogId(): int
{
    return (int) DB::table('audit_logs')->max('id');
}

it('R-11 a created, updated and deleted row each write one row with old and new values', function () {
    $a = Tenant::factory()->create();

    asCompany($a, function () use ($a) {
        $before = lastLogId();
        $branch = Branch::create(['code' => 'RAM', 'name' => 'رام الله', 'address' => 'شارع الإرسال']);
        $created = logsAfter($before);

        expect($created)->toHaveCount(1)
            ->and($created[0])->toMatchArray(['tenant_id' => $a->id, 'user_id' => null, 'event' => 'created',
                'auditable_type' => 'branches', 'auditable_id' => $branch->id, 'old_values' => null,
                'ip_address' => null, 'user_agent' => null])
            ->and($created[0]['new_values'])->toMatchArray(['code' => 'RAM', 'name' => 'رام الله', 'address' => 'شارع الإرسال'])
            ->and($created[0]['new_values'])->not->toHaveKeys(['created_at', 'updated_at']);

        $before = lastLogId();
        $branch->update(['name' => 'فرع رام الله', 'address' => 'شارع الإرسال']);
        expect(logsAfter($before))->toHaveCount(1)
            ->and(logsAfter($before)[0])->toMatchArray(['event' => 'updated', 'auditable_type' => 'branches', 'auditable_id' => $branch->id,
                'old_values' => ['name' => 'رام الله'], 'new_values' => ['name' => 'فرع رام الله']]);

        $before = lastLogId();
        $branch->delete();
        $deleted = logsAfter($before);
        expect($deleted)->toHaveCount(1)
            ->and($deleted[0])->toMatchArray(['event' => 'deleted', 'auditable_type' => 'branches', 'auditable_id' => $branch->id, 'new_values' => null])
            ->and($deleted[0]['old_values'])->toMatchArray(['code' => 'RAM', 'name' => 'فرع رام الله']);

        // A save that changes nothing, or only the time, writes nothing.
        $other = Branch::create(['code' => 'NAB', 'name' => 'نابلس']);
        $before = lastLogId();
        $other->update(['name' => 'نابلس']);
        $other->touch();
        expect(logsAfter($before))->toBe([]);
    });
});

it('R-11 a setting saved again with its keys in another order writes no row', function () {
    $a = Tenant::factory()->create();

    asCompany($a, function () {
        $setting = TenantSetting::create(['key' => 'invoice_footer', 'value' => ['ar' => 'شكرًا لتعاملكم', 'en' => 'Thank you', 'list' => [1, 2]]]);
        $before = lastLogId();

        // MySQL stores JSON objects with sorted keys: read back, the same value in another order looks changed.
        TenantSetting::whereKey($setting->id)->sole()->update(['value' => ['list' => [1, 2], 'en' => 'Thank you', 'ar' => 'شكرًا لتعاملكم']]);
        expect(logsAfter($before))->toBe([]);

        // A list in another order is a change.
        TenantSetting::whereKey($setting->id)->sole()->update(['value' => ['ar' => 'شكرًا لتعاملكم', 'en' => 'Thank you', 'list' => [2, 1]]]);
        expect(logsAfter($before))->toHaveCount(1)
            ->and(logsAfter($before)[0])->toMatchArray(['event' => 'updated', 'auditable_type' => 'tenant_settings',
                'old_values' => ['value' => ['ar' => 'شكرًا لتعاملكم', 'en' => 'Thank you', 'list' => [1, 2]]],
                'new_values' => ['value' => ['ar' => 'شكرًا لتعاملكم', 'en' => 'Thank you', 'list' => [2, 1]]]]);
    });
});

it('R-11 registration writes one created row per row created, 143, with no user, even from a browser signed in to another company', function () {
    $other = Tenant::factory()->create();
    $signedIn = asCompany($other, fn () => User::factory()->create());
    $before = lastLogId();

    actingAs($signedIn, 'web');
    withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0) Firefox/128.0'])
        ->postJson('/api/v1/register', ['company' => ['name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'ILS'],
            'user' => ['name' => 'سامي', 'email' => 'owner@alamal.ps', 'phone' => '0599000000',
                'password' => 'amal2026pass', 'password_confirmation' => 'amal2026pass']])
        ->assertCreated();

    $all = logsAfter($before);
    $tenantId = (int) DB::table('tenants')->where('name', 'شركة الأمل للتجارة')->value('id');
    // The trial's platform row (tenant_id NULL, PK-10) besides the company's own rows.
    $platform = array_values(array_filter($all, fn ($log) => $log['tenant_id'] === null));
    $logs = array_values(array_filter($all, fn ($log) => $log['tenant_id'] !== null));
    $count = fn (string $table) => count(array_filter($logs, fn ($log) => $log['auditable_type'] === $table));

    expect($all)->toHaveCount(144)
        ->and($platform)->toHaveCount(1)
        ->and($platform[0])->toMatchArray(['event' => 'created', 'auditable_type' => 'subscriptions', 'user_id' => null])
        ->and($logs)->toHaveCount(143)
        ->and(array_unique(array_column($logs, 'event')))->toBe(['created'])
        ->and(array_unique(array_column($logs, 'tenant_id')))->toBe([$tenantId])
        ->and(array_unique(array_column($logs, 'user_id')))->toBe([null])
        ->and(array_unique(array_column($logs, 'ip_address')))->toBe(['127.0.0.1'])
        ->and(array_unique(array_column($logs, 'user_agent')))->toBe(['Mozilla/5.0 (Windows NT 10.0) Firefox/128.0'])
        ->and(['tenants' => $count('tenants'), 'currencies' => $count('currencies'), 'branches' => $count('branches'),
            'users' => $count('users'), 'roles' => $count('roles'), 'permissions' => $count('permissions'),
            'tenant_settings' => $count('tenant_settings'), 'accounts' => $count('accounts'), 'taxes' => $count('taxes'), 'subscriptions' => $count('subscriptions')])
        ->toBe(['tenants' => 1, 'currencies' => 3, 'branches' => 1, 'users' => 1, 'roles' => 4, 'permissions' => 74, 'tenant_settings' => 5, 'accounts' => 52, 'taxes' => 1, 'subscriptions' => 1])
        ->and(json_encode(array_column($logs, 'new_values')))->not->toContain('password')
        ->and(json_encode(array_column($logs, 'new_values')))->not->toContain('amal2026pass');
});

it('R-11 a write on a signed-in route names its user, the IP and the user agent', function () {
    $owner = TwoCompanies::make()->a;
    [$role, $branch] = asCompany(Tenant::findOrFail($owner->tenant_id), fn () => [Role::where('key', 'accountant')->value('id'), $owner->branch_id]);
    $before = lastLogId();

    Auth::forgetGuards();
    actingAs($owner, 'web');
    withHeaders(['User-Agent' => 'Mozilla/5.0 Firefox/128.0'])->postJson('/api/v1/users', ['name' => 'ليلى حداد',
        'email' => 'layla@alamal.ps', 'phone' => '0599111222', 'role_id' => $role, 'branch_id' => $branch,
        'password' => 'Layla-Pass-2026', 'password_confirmation' => 'Layla-Pass-2026'])->assertCreated();

    $logs = logsAfter($before);
    expect($logs)->toHaveCount(1)
        ->and($logs[0])->toMatchArray(['tenant_id' => $owner->tenant_id, 'user_id' => $owner->id, 'event' => 'created',
            'auditable_type' => 'users', 'ip_address' => '127.0.0.1', 'user_agent' => 'Mozilla/5.0 Firefox/128.0'])
        ->and($logs[0]['new_values'])->toMatchArray(['name' => 'ليلى حداد', 'email' => 'layla@alamal.ps', 'role_id' => $role])
        ->and($logs[0]['new_values'])->not->toHaveKey('password');
});

it('R-11 a row names its user only when the user is of the row\'s company, and a platform owner\'s event has no company (decision 66)', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $branch = asCompany($a, fn () => Branch::create(['code' => 'RAM', 'name' => 'رام الله']));
    $rami = asCompany($b, fn () => User::factory()->create());
    DB::table('users')->insert(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner', 'email' => 'owner@platform.test', 'password' => 'x']);
    $owner = User::forSignIn()->where('email', 'owner@platform.test')->sole();
    $before = lastLogId();

    // A user of company B, and then the platform owner, signed in while a row of company A is written: no user, the row still written.
    foreach ([$rami, $owner] as $user) {
        Auth::guard('sanctum')->setUser($user);
        asCompany($a, fn () => app(AuditLogger::class)->log('updated', $branch, ['name' => 'رام الله'], ['name' => 'فرع رام الله']));
    }
    // The platform owner's own event inside company A's context: a row with no company, and the context is put back.
    asCompany($a, function () use ($owner, $a) {
        app(AuditLogger::class)->securityEvent('updated', $owner, ['action' => 'password_changed']);
        expect(app(TenantContext::class)->id())->toBe($a->id);
    });

    $logs = logsAfter($before);
    expect($logs)->toHaveCount(3)
        ->and(array_column($logs, 'tenant_id'))->toBe([$a->id, $a->id, null])
        ->and(array_column($logs, 'user_id'))->toBe([null, null, $owner->id])
        ->and($logs[2])->toMatchArray(['event' => 'updated', 'auditable_type' => 'users', 'auditable_id' => $owner->id,
            'new_values' => ['action' => 'password_changed']]);
});

it('R-11 a role change writes role_id old and new and no other column', function () {
    $a = Tenant::factory()->create();

    asCompany($a, function () {
        $accountant = Role::factory()->create(['key' => 'accountant']);
        $viewer = Role::factory()->create(['key' => 'viewer']);
        $user = User::factory()->create(['role_id' => $accountant->id]);
        $before = lastLogId();

        $user->update(['role_id' => $viewer->id]);

        expect(logsAfter($before))->toHaveCount(1)
            ->and(logsAfter($before)[0])->toMatchArray(['event' => 'updated', 'auditable_type' => 'users', 'auditable_id' => $user->id,
                'old_values' => ['role_id' => $accountant->id], 'new_values' => ['role_id' => $viewer->id]]);
    });
});

it('R-11 no password or two-factor secret is ever written', function () {
    $a = Tenant::factory()->create();

    asCompany($a, function () use ($a) {
        $role = Role::factory()->create();
        $before = lastLogId();
        $user = User::factory()->create(['role_id' => $role->id, 'password' => 'amal2026pass']);
        $hash = $user->password;
        $secret = str_repeat('A2', 8); // a base32 two-factor secret, low entropy so the secret scan does not take it for a key

        // The password, the two-factor columns, the remember token and the sign-in counters: no row at all.
        $user->forceFill(['password' => 'nour2026pass', 'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => json_encode(['aaaa-bbbb']), 'two_factor_confirmed_at' => now(),
            'remember_token' => 'remember-me-token', 'last_login_at' => now(), 'failed_login_count' => 3,
            'locked_until' => now()->addMinutes(15)])->save();
        $afterSecrets = logsAfter($before);

        // AuditLogger removes them from values passed to it too.
        app(AuditLogger::class)->log('updated', $user, ['password' => $hash, 'name' => 'قديم'],
            ['password' => 'x', 'two_factor_secret' => 'y', 'two_factor_recovery_codes' => 'z', 'remember_token' => 't', 'name' => 'جديد']);
        $logs = logsAfter($before);
        $stored = json_encode($logs);

        expect($afterSecrets)->toHaveCount(1) // the created row only
            ->and($afterSecrets[0]['event'])->toBe('created')
            ->and($afterSecrets[0]['new_values'])->not->toHaveKeys(['password', 'two_factor_secret', 'two_factor_recovery_codes',
                'two_factor_confirmed_at', 'remember_token', 'last_login_at', 'failed_login_count', 'locked_until'])
            ->and($logs[1])->toMatchArray(['tenant_id' => $a->id, 'old_values' => ['name' => 'قديم'], 'new_values' => ['name' => 'جديد']])
            ->and($stored)->not->toContain('password')
            ->and($stored)->not->toContain('two_factor')
            ->and($stored)->not->toContain('remember')
            ->and($stored)->not->toContain(json_encode($hash))
            ->and($stored)->not->toContain('amal2026pass')
            ->and($stored)->not->toContain($secret);
    });
});

it('R-11 a user agent longer than 255 characters is cut', function () {
    $agent = 'Mozilla/5.0 '.str_repeat('عربي', 100);
    $before = lastLogId();

    withHeaders(['User-Agent' => $agent])->postJson('/api/v1/register', [
        'company' => ['name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'USD'],
        'user' => ['name' => 'سامي', 'email' => 'owner@alamal.ps', 'phone' => '0599000000',
            'password' => 'amal2026pass', 'password_confirmation' => 'amal2026pass'],
    ])->assertCreated();

    $agents = array_unique(array_column(logsAfter($before), 'user_agent'));
    expect($agents)->toBe([mb_substr($agent, 0, 255)])
        ->and(mb_strlen($agents[0]))->toBe(255);
});

it('R-11 a rolled-back action leaves no row', function () {
    $a = Tenant::factory()->create();
    $before = lastLogId();

    asCompany($a, function () {
        expect(fn () => DB::transaction(function () {
            Branch::create(['code' => 'RAM', 'name' => 'رام الله']);
            throw new RuntimeException('the action fails after its write');
        }))->toThrow(RuntimeException::class);
    });

    expect(logsAfter($before))->toBe([])
        ->and(asCompany($a, fn () => Branch::where('code', 'RAM')->exists()))->toBeFalse();
});

it('R-11 update and delete of a log row throw', function () {
    $a = Tenant::factory()->create();
    $branch = asCompany($a, fn () => Branch::create(['code' => 'RAM', 'name' => 'رام الله']));
    $before = logsAfter();

    asCompany($a, function () use ($branch) {
        $log = AuditLog::where('auditable_type', 'branches')->where('auditable_id', $branch->id)->sole();
        expect(fn () => $log->update(['event' => 'deleted']))->toThrow(LogicException::class)
            ->and(fn () => $log->delete())->toThrow(LogicException::class)
            ->and(fn () => AuditLog::query()->update(['event' => 'deleted']))->toThrow(LogicException::class)
            ->and(fn () => AuditLog::query()->delete())->toThrow(LogicException::class);
    });

    expect(logsAfter())->toBe($before);
});

it('R-11 no PUT, PATCH or DELETE route exists for the log or the numbering (screens S1, point 14)', function () {
    $writes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (preg_match('/audit|document-sequences/', $route->uri()) === 1 && array_diff($route->methods(), ['GET', 'HEAD']) !== []) {
            $writes[] = implode('|', $route->methods()).' '.$route->uri();
        }
    }

    expect($writes)->toBe([]);
});

it('R-11 every row of every audited model of PK-01 to PK-03 has its created row once the demo company is seeded', function () {
    seed(DemoCompanySeeder::class);

    // Every model using Audited, found in app/, so a model added later is walked without a line here.
    $rows = [];
    foreach (Scan::auditedModels(app_path()) as $class) {
        $table = (new $class)->getTable();
        $rows[$table] = DB::table($table)->orderBy('id')->pluck('id')->all();
    }
    ksort($rows);

    // The models of section 1 of docs/packages/PK-03.md and the demo company's rows of each; the
    // numbering rows come with the first fiscal year (PK-04), and the demo company stores no exchange
    // rate and no fiscal year; its 52 accounts are the seeded chart (PK-04-P3-01), and it has no cost center or journal entry yet (PK-05); its one tax is the seeded VAT16 and it has no partner or cash account yet (PK-06), no invoice or attachment (PK-07) and no voucher (PK-08). A later package adds its models here.
    expect(array_map('count', $rows))->toBe(['accounts' => 52, 'attachments' => 0, 'branches' => 1, 'cash_accounts' => 0, 'cost_centers' => 0, 'currencies' => 3, 'document_sequences' => 0, 'exchange_rates' => 0, 'fiscal_years' => 0, 'invoice_items' => 0, 'invoices' => 0, 'journal_entries' => 0, 'journal_lines' => 0, 'partners' => 0, 'periods' => 0, 'permissions' => 74,
        'plans' => 1, 'roles' => 4, 'subscriptions' => 2, 'taxes' => 1, 'tenant_settings' => 5, 'tenants' => 1, 'users' => 1, 'voucher_allocations' => 0, 'vouchers' => 0]);
    // The one row written by a migration, not by a model: starter, with no audit row (decision 96).
    expect(DB::table('plans')->pluck('code')->all())->toBe(['starter']);
    $rows['plans'] = [];
    foreach ($rows as $table => $ids) {
        // The company's own rows; a subscription also has its platform row (tenant_id NULL), checked below.
        $logged = DB::table('audit_logs')->where('event', 'created')->where('auditable_type', $table)->whereNotNull('tenant_id')->orderBy('auditable_id')->pluck('auditable_id')->all();
        expect($logged)->toBe($ids, "{$table}: a row with no created row, or a row logged twice");
    }
    // The demo company's trial and paid period (PK-10-P3-01), each with one platform created row.
    expect(DB::table('audit_logs')->where('event', 'created')->where('auditable_type', 'subscriptions')->whereNull('tenant_id')
        ->orderBy('auditable_id')->pluck('auditable_id')->all())->toBe($rows['subscriptions']);
});

it('R-11 the rule tests of PK-03 carry their rule code in their names', function () {
    expect(RuleCodes::misnamed([
        'tests/Rules/R07Test.php' => 'R-07',
        'tests/Rules/R11Test.php' => 'R-11',
        'tests/Feature/Security/SecurityLogTest.php' => 'SB-11',
    ]))->toBe([]);
});
