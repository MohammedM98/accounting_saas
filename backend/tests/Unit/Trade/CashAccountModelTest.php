<?php

namespace Tests\Unit\Trade\CashAccountModel;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Trade\Enums\CashAccountType;
use App\Modules\Trade\Models\CashAccount;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The cash_accounts table of database section 5 (PK-06-P2-03): company-owned (BelongsToTenant,
| Audited), one cash account per ledger account in a company, the composite keys to branches,
| accounts and currencies, and its type as a backed enum.
*/

uses(RefreshDatabase::class);

afterEach(function () {
    app(TenantContext::class)->clear();
    Auth::forgetGuards();
});

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/** A final asset account of $tenantId, written straight to the table. */
function rawAccount(int $tenantId): int
{
    return DB::table('accounts')->insertGetId(['tenant_id' => $tenantId, 'code' => (string) fake()->unique()->numberBetween(100000000, 999999999),
        'name_ar' => 'حساب', 'type' => 'asset', 'normal_balance' => 'debit', 'level' => 1]);
}

/** A currency of $tenantId, written straight to the table. */
function rawCurrency(int $tenantId): int
{
    $code = 'X'.strtoupper(fake()->unique()->lexify('??'));

    return DB::table('currencies')->insertGetId(['tenant_id' => $tenantId, 'code' => $code, 'name_ar' => $code, 'name_en' => $code,
        'symbol' => $code, 'decimal_places' => 2]);
}

/**
 * A cash box row written straight to the table, as only the database stands in its way.
 *
 * @param  array<string, mixed>  $columns
 */
function insertCashAccount(int $tenantId, array $columns = []): int
{
    return DB::table('cash_accounts')->insertGetId([...['tenant_id' => $tenantId, 'type' => 'cash', 'name' => 'الصندوق',
        'account_id' => rawAccount($tenantId), 'currency_id' => rawCurrency($tenantId)], ...$columns]);
}

it('R-08 is scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    [$box, $account, $currency, $branch] = asCompany($a, function () {
        $currency = Currency::factory()->create();
        $account = Account::factory()->create(['currency_id' => $currency->id]);
        $branch = Branch::factory()->create();

        return [CashAccount::create(['type' => CashAccountType::Bank, 'name' => 'بنك فلسطين', 'branch_id' => $branch->id,
            'account_id' => $account->id, 'currency_id' => $currency->id, 'bank_name' => 'بنك فلسطين', 'bank_branch' => 'رام الله',
            'account_number' => '123456', 'iban' => 'PS92PALS000000000400123456702']), $account, $currency, $branch];
    });
    $theirs = asCompany($b, fn () => CashAccount::factory()->create());

    asCompany($a, function () use ($a, $box, $account, $currency, $branch, $theirs) {
        expect(CashAccount::orderBy('id')->pluck('id')->all())->toBe([$box->id])
            ->and(CashAccount::find($theirs->id))->toBeNull()
            ->and($box->account->is($account))->toBeTrue()
            ->and($box->currency->is($currency))->toBeTrue()
            ->and($box->branch->is($branch))->toBeTrue()
            // tenant_id comes from the company, never from input; is_active is never filled.
            ->and(CashAccount::create(['type' => 'cash', 'name' => 'الصندوق', 'account_id' => Account::factory()->create(['currency_id' => $currency->id])->id,
                'currency_id' => $currency->id, 'tenant_id' => 999, 'is_active' => false])->only(['tenant_id', 'is_active']))
            ->toBe(['tenant_id' => $a->id, 'is_active' => true]);

        // A new model reads the database's defaults; a box with no branch has none.
        $fresh = $box->refresh();
        expect($fresh->is_active)->toBeTrue()->and($fresh->iban)->toBe('PS92PALS000000000400123456702')
            ->and(CashAccount::factory()->create()->branch)->toBeNull();

        // Audited.
        expect(AuditLog::where('auditable_type', 'cash_accounts')->where('auditable_id', $box->id)->sole()->new_values)
            ->toMatchArray(['type' => 'bank', 'name' => 'بنك فلسطين', 'account_id' => $account->id, 'currency_id' => $currency->id, 'is_active' => true]);
    });

    expect(fn () => CashAccount::count())->toThrow(MissingTenant::class);
});

it('V-19 the database refuses a second cash account on one ledger account', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $account = rawAccount($a->id);
    insertCashAccount($a->id, ['account_id' => $account]);

    expect(fn () => insertCashAccount($a->id, ['account_id' => $account, 'type' => 'bank', 'name' => 'بنك']))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(insertCashAccount($b->id))->toBeInt()
        ->and(DB::table('cash_accounts')->where('tenant_id', $a->id)->count())->toBe(1)
        ->and(collect(Schema::getIndexes('cash_accounts'))->map(fn (array $i) => [implode(',', $i['columns']), $i['unique']])->sortBy(0)->values()->all())
        ->toBe([
            ['id', true], ['tenant_id,account_id', true], ['tenant_id,branch_id', false], ['tenant_id,currency_id', false], ['tenant_id,id', true],
        ])
        ->and(collect(Schema::getColumns('cash_accounts'))->map(fn (array $c) => [$c['type'], $c['nullable'], $c['default']])->all())
        ->toBe(collect([
            'id' => ['bigint unsigned', false, null], 'tenant_id' => ['bigint unsigned', false, null], 'branch_id' => ['bigint unsigned', true, null],
            'type' => ['varchar(20)', false, null], 'name' => ['varchar(150)', false, null], 'account_id' => ['bigint unsigned', false, null],
            'currency_id' => ['bigint unsigned', false, null], 'bank_name' => ['varchar(100)', true, null], 'bank_branch' => ['varchar(100)', true, null],
            'account_number' => ['varchar(50)', true, null], 'iban' => ['varchar(34)', true, null], 'is_active' => ['tinyint(1)', false, '1'],
            'created_at' => ['timestamp', true, null], 'updated_at' => ['timestamp', true, null],
        ])->values()->all());
});

it('V-19 a ledger account of another company is refused by the composite key', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $theirBranch = DB::table('branches')->insertGetId(['tenant_id' => $b->id, 'code' => 'B9', 'name' => 'فرع']);

    expect(fn () => insertCashAccount($a->id, ['account_id' => rawAccount($b->id)]))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(fn () => insertCashAccount($a->id, ['currency_id' => rawCurrency($b->id)]))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(fn () => insertCashAccount($a->id, ['branch_id' => $theirBranch]))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(DB::table('cash_accounts')->count())->toBe(0)
        ->and(collect(Schema::getForeignKeys('cash_accounts'))->map(fn (array $f) => [implode(',', $f['columns']), $f['foreign_table'],
            implode(',', $f['foreign_columns']), $f['on_delete'], $f['on_update']])->sortBy(0)->values()->all())->toBe([
                ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
                ['tenant_id,account_id', 'accounts', 'tenant_id,id', 'restrict', 'restrict'],
                ['tenant_id,branch_id', 'branches', 'tenant_id,id', 'restrict', 'restrict'],
                ['tenant_id,currency_id', 'currencies', 'tenant_id,id', 'restrict', 'restrict'],
            ]);

    // The ledger account a cash account names cannot be deleted under it.
    $account = rawAccount($a->id);
    insertCashAccount($a->id, ['account_id' => $account]);
    expect(fn () => DB::table('accounts')->where('id', $account)->delete())->toThrow(QueryException::class, 'foreign key constraint');
});

it('type is a backed enum', function () {
    $a = Tenant::factory()->create();

    expect(array_map(fn (CashAccountType $t) => $t->value, CashAccountType::cases()))->toBe(['cash', 'bank']);

    asCompany($a, function () {
        $box = CashAccount::factory()->create();
        $bank = CashAccount::factory()->bank()->create();
        expect($box->refresh()->type)->toBe(CashAccountType::Cash)
            ->and($bank->refresh()->type)->toBe(CashAccountType::Bank)
            ->and(DB::table('cash_accounts')->orderBy('id')->pluck('type')->all())->toBe(['cash', 'bank'])
            // The factory's box has no bank fields; its bank has them; both sit on a ledger in their own currency.
            ->and($box->only(['bank_name', 'bank_branch', 'account_number', 'iban']))->toBe(['bank_name' => null, 'bank_branch' => null, 'account_number' => null, 'iban' => null])
            ->and($bank->bank_name)->not->toBeNull()
            ->and($box->account->currency_id)->toBe($box->currency_id)
            ->and($bank->account->currency_id)->toBe($bank->currency_id)
            ->and($box->account->type->value)->toBe('asset')
            ->and($box->account->is_group)->toBeFalse()
            ->and($bank->name)->toStartWith('بنك ')
            ->and(fn () => CashAccount::factory()->create(['type' => 'safe']))->toThrow(\ValueError::class);

        // Given only a ledger, the factory takes the ledger's currency, never the base one.
        $usd = Currency::factory()->create();
        $ledger = Account::factory()->create(['currency_id' => $usd->id]);
        expect(CashAccount::factory()->create(['account_id' => $ledger->id])->currency_id)->toBe($usd->id)
            ->and(CashAccount::factory()->create(['account_id' => Account::factory()->create(['currency_id' => $usd->id])])->currency_id)->toBe($usd->id);
    });
});
