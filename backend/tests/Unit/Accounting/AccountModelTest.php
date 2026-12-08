<?php

namespace Tests\Unit\Accounting\AccountModel;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\NormalBalance;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Queries\AuditLogQuery;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The accounts table of database section 4 (PK-04): company-owned (BelongsToTenant, Audited), a tree
| through parent_id, the code and the system key each once per company (V-01, conventions C7), a
| system key only on a final account, and the parent and the currency of the account's own company
| through the composite keys. The audit-log label is the code (decision 81).
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/**
 * An account row written straight to the table, as only the database stands in its way.
 *
 * @param  array<string, mixed>  $columns
 */
function insertAccount(int $tenantId, string $code, array $columns = []): int
{
    return DB::table('accounts')->insertGetId([...['tenant_id' => $tenantId, 'code' => $code, 'name_ar' => 'حساب '.$code,
        'type' => 'asset', 'normal_balance' => 'debit'], ...$columns]);
}

/** @return array<int, array{string, string, string, string|null, string|null}> */
function foreignKeys(string $table): array
{
    return collect(Schema::getForeignKeys($table))->map(fn (array $f) => [implode(',', $f['columns']), $f['foreign_table'],
        implode(',', $f['foreign_columns']), $f['on_delete'], $f['on_update']])->sortBy(0)->values()->all();
}

/** @return array<int, string> */
function uniqueKeys(string $table): array
{
    return collect(Schema::getIndexes($table))->where('unique', true)->map(fn (array $i) => implode(',', $i['columns']))->sort()->values()->all();
}

it('R-08 is scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    [$group, $child, $currency] = asCompany($a, function () {
        $currency = Currency::factory()->create();
        $group = Account::factory()->group()->create(['code' => '11']);

        return [$group, Account::factory()->create(['code' => '1101', 'parent_id' => $group->id, 'level' => 2, 'currency_id' => $currency->id]), $currency];
    });
    $theirs = asCompany($b, fn () => Account::factory()->create(['code' => '1101']));

    asCompany($a, function () use ($a, $group, $child, $currency, $theirs) {
        expect(Account::orderBy('id')->pluck('id')->all())->toBe([$group->id, $child->id])
            ->and(Account::find($theirs->id))->toBeNull()
            ->and($child->parent->is($group))->toBeTrue()
            ->and($group->children()->pluck('id')->all())->toBe([$child->id])
            ->and($child->currency->is($currency))->toBeTrue()
            ->and($group->parent)->toBeNull()
            ->and($group->currency)->toBeNull()
            // tenant_id comes from the company, never from input.
            ->and(Account::create(['code' => '12', 'name_ar' => 'حساب', 'type' => 'asset', 'normal_balance' => 'debit', 'tenant_id' => 999])->tenant_id)
            ->toBe($a->id);
    });

    expect(fn () => Account::count())->toThrow(MissingTenant::class);
});

it('V-01 the database refuses a second code in one company and allows it in another', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    insertAccount($a->id, '1100');

    expect(fn () => insertAccount($a->id, '1100', ['name_ar' => 'آخر']))->toThrow(UniqueConstraintViolationException::class)
        ->and(insertAccount($b->id, '1100'))->toBeInt()
        ->and(DB::table('accounts')->where('code', '1100')->count())->toBe(2)
        ->and(uniqueKeys('accounts'))->toBe(['id', 'tenant_id,code', 'tenant_id,id', 'tenant_id,system_key']);
});

it('the database refuses a system key on a group', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();

    expect(fn () => insertAccount($a->id, '11', ['is_group' => 1, 'system_key' => 'receivables']))->toThrow(QueryException::class, 'accounts_system_key_check')
        ->and(insertAccount($a->id, '1120', ['system_key' => 'receivables']))->toBeInt()
        // One account per system key in a company (conventions C7); another company has its own.
        ->and(fn () => insertAccount($a->id, '1121', ['system_key' => 'receivables']))->toThrow(UniqueConstraintViolationException::class)
        ->and(insertAccount($b->id, '1120', ['system_key' => 'receivables']))->toBeInt()
        // A final account with a system key cannot be turned into a group underneath the check either.
        ->and(fn () => DB::table('accounts')->where('tenant_id', $a->id)->where('code', '1120')->update(['is_group' => 1]))
        ->toThrow(QueryException::class, 'accounts_system_key_check')
        // Many accounts have no system key.
        ->and(insertAccount($a->id, '12', ['is_group' => 1]))->toBeInt()
        ->and(insertAccount($a->id, '13', ['is_group' => 1]))->toBeInt()
        ->and(DB::table('accounts')->where('tenant_id', $a->id)->count())->toBe(3);
});

it('a parent of another company is refused by the composite key', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $theirGroup = insertAccount($b->id, '11', ['is_group' => 1]);
    $ourGroup = insertAccount($a->id, '11', ['is_group' => 1]);
    $theirCurrency = asCompany($b, fn () => Currency::factory()->create());

    expect(fn () => insertAccount($a->id, '1101', ['parent_id' => $theirGroup]))->toThrow(QueryException::class, 'foreign key constraint')
        // Nor be limited to another company's currency.
        ->and(fn () => insertAccount($a->id, '1102', ['currency_id' => $theirCurrency->id]))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(DB::table('accounts')->where('tenant_id', $a->id)->count())->toBe(1)
        ->and(foreignKeys('accounts'))->toBe([
            ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
            ['tenant_id,currency_id', 'currencies', 'tenant_id,id', 'restrict', 'restrict'],
            ['tenant_id,parent_id', 'accounts', 'tenant_id,id', 'restrict', 'restrict'],
        ]);

    // A group with children cannot be deleted under them.
    insertAccount($a->id, '1101', ['parent_id' => $ourGroup]);
    expect(fn () => DB::table('accounts')->where('id', $ourGroup)->delete())->toThrow(QueryException::class, 'foreign key constraint');
});

it('the audit label of an account is its code', function () {
    $tenant = Tenant::factory()->create();

    asCompany($tenant, function () {
        $account = Account::factory()->create(['code' => '1101', 'name_ar' => 'الصندوق']);
        $rows = app(AuditLogQuery::class)->list(['from' => CarbonImmutable::now()->subDay(), 'to' => CarbonImmutable::now()->addDay()]);
        $labels = collect($rows->items())->map->only('auditable_type', 'event', 'label')->all();

        expect(AuditLogQuery::LABELS['accounts'])->toBe([Account::class, ['code']])
            ->and($labels)->toContain(['auditable_type' => 'accounts', 'event' => 'created', 'label' => '1101'])
            // The enums are logged as their values; a new model reads the database's defaults.
            ->and(AuditLog::where('auditable_type', 'accounts')->sole()->new_values)
            ->toMatchArray(['code' => '1101', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'level' => 1, 'is_active' => true]);

        $fresh = $account->refresh();
        expect($fresh->type)->toBe(AccountType::Asset)
            ->and($fresh->normal_balance)->toBe(NormalBalance::Debit)
            ->and($fresh->is_group)->toBeFalse()
            ->and($fresh->is_active)->toBeTrue()
            ->and($fresh->level)->toBe(1)
            ->and($fresh->system_key)->toBeNull()
            ->and(AccountType::cases())->toBe([AccountType::Asset, AccountType::Liability, AccountType::Equity, AccountType::Revenue, AccountType::Expense])
            ->and(NormalBalance::cases())->toBe([NormalBalance::Debit, NormalBalance::Credit]);
    });
});
