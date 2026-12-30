<?php

namespace Tests\Unit\Trade\VoucherModel;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Enums\CashAccountType;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Enums\PaymentMethod;
use App\Modules\Trade\Enums\VoucherStatus;
use App\Modules\Trade\Enums\VoucherType;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Models\Voucher;
use App\Modules\Trade\Models\VoucherAllocation;
use App\Support\Exceptions\ApiException;
use App\Support\MissingTenant;
use App\Support\ReferenceGuard;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The vouchers and voucher_allocations tables of database section 5 (PK-08-P2-01): company-owned
| (BelongsToTenant, Audited), the three checks of vouchers, its three unique keys, the allocation checks
| and its one row per voucher and invoice, the composite keys (a reversing voucher's original included),
| the cascade from allocations to their voucher and every other key restrict; vouchers in the morph map.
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

/**
 * The rows a voucher of $tenant needs (a party, another account, a cash box in its currency, a user), made by the factories.
 *
 * @return array{partner: int, account: int, cash: int, currency: int, user: int}
 */
function parts(Tenant $tenant): array
{
    return asCompany($tenant, function () {
        $cash = CashAccount::factory()->create();

        return ['partner' => Partner::factory()->both()->create()->id, 'account' => Account::factory()->create(['type' => 'expense', 'normal_balance' => 'debit'])->id,
            'cash' => $cash->id, 'currency' => $cash->currency_id, 'user' => User::factory()->create()->id];
    });
}

/**
 * A voucher row (a cash receipt from the party) written straight to the table, as only the database stands in its way.
 *
 * @param  array{partner: int, account: int, cash: int, currency: int, user: int}  $parts
 * @param  array<string, mixed>  $columns
 */
function insertVoucher(int $tenantId, array $parts, array $columns = []): int
{
    return DB::table('vouchers')->insertGetId([...['tenant_id' => $tenantId, 'type' => 'receipt', 'voucher_date' => '2026-03-10', 'partner_id' => $parts['partner'],
        'cash_account_id' => $parts['cash'], 'payment_method' => 'cash', 'currency_id' => $parts['currency'], 'amount' => '100', 'base_amount' => '100',
        'created_by' => $parts['user']], ...$columns]);
}

/**
 * An allocation row written straight to the table.
 *
 * @param  array<string, mixed>  $columns
 */
function insertAllocation(int $tenantId, int $voucherId, int $invoiceId, array $columns = []): int
{
    return DB::table('voucher_allocations')->insertGetId([...['tenant_id' => $tenantId, 'voucher_id' => $voucherId, 'invoice_id' => $invoiceId, 'amount' => '60'], ...$columns]);
}

/** An approved sales invoice of $tenant, a row to point at. */
function invoiceOf(Tenant $tenant): int
{
    return asCompany($tenant, fn () => Invoice::factory()->sales()->approved()->create()->id);
}

/**
 * The foreign keys of $table as [columns, table, foreign columns, on delete, on update], sorted.
 *
 * @return array<int, array{string, string, string, string|null, string|null}>
 */
function foreignKeys(string $table): array
{
    return collect(Schema::getForeignKeys($table))->map(fn (array $f) => [implode(',', $f['columns']), $f['foreign_table'],
        implode(',', $f['foreign_columns']), $f['on_delete'], $f['on_update']])->sortBy(0)->values()->all();
}

/**
 * The columns of $table as [name, type, nullable, default], in the table's order.
 *
 * @return array<int, array{string, string, bool, string|null}>
 */
function columns(string $table): array
{
    return collect(Schema::getColumns($table))->map(fn (array $c) => [$c['name'], $c['type'], $c['nullable'], $c['default']])->all();
}

/**
 * The indexes of $table as [columns, unique], sorted.
 *
 * @return array<int, array{string, bool}>
 */
function indexes(string $table): array
{
    return collect(Schema::getIndexes($table))->map(fn (array $i) => [implode(',', $i['columns']), $i['unique']])->sortBy(0)->values()->all();
}

it('R-08 vouchers and allocations are scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $theirs = asCompany($b, fn () => VoucherAllocation::factory()->create());

    asCompany($a, function () use ($a, $theirs) {
        $partner = Partner::factory()->customer()->create();
        $cash = CashAccount::factory()->create();
        $user = User::factory()->create();
        $invoice = Invoice::factory()->sales()->approved()->create(['partner_id' => $partner->id, 'currency_id' => $cash->currency_id]);
        // tenant_id comes from the company, never from input; the number, the state, the base amount, the entry, the voucher reversed and the users are the service's, never filled.
        $voucher = new Voucher(['type' => VoucherType::Receipt, 'voucher_date' => '2026-03-10', 'partner_id' => $partner->id, 'cash_account_id' => $cash->id,
            'payment_method' => PaymentMethod::Cash, 'currency_id' => $cash->currency_id, 'exchange_rate' => '1', 'amount' => '100', 'description' => 'دفعة',
            'reference' => 'T-1', 'tenant_id' => 999, 'number' => 'RV-9', 'status' => 'posted', 'base_amount' => '9', 'journal_entry_id' => 9,
            'reversal_of_id' => 9, 'created_by' => 999, 'posted_by' => 999, 'posted_at' => now()]);
        expect($voucher->only(['tenant_id', 'number', 'status', 'base_amount', 'journal_entry_id', 'reversal_of_id', 'created_by', 'posted_by', 'posted_at']))
            ->toBe(['tenant_id' => null, 'number' => null, 'status' => VoucherStatus::Draft, 'base_amount' => null, 'journal_entry_id' => null,
                'reversal_of_id' => null, 'created_by' => null, 'posted_by' => null, 'posted_at' => null]);
        $voucher->forceFill(['base_amount' => '100', 'created_by' => $user->id])->save();
        $allocation = $voucher->allocations()->create(['invoice_id' => $invoice->id, 'amount' => '60', 'released_amount' => '60', 'tenant_id' => 999]);

        expect(Voucher::pluck('id')->all())->toBe([$voucher->id])
            ->and(VoucherAllocation::pluck('id')->all())->toBe([$allocation->id])
            ->and(Voucher::find($theirs->voucher_id))->toBeNull()
            ->and(VoucherAllocation::find($theirs->id))->toBeNull()
            ->and([$voucher->tenant_id, $allocation->tenant_id])->toBe([$a->id, $a->id])
            // A new model reads the database's defaults, before and after it is read again.
            ->and($allocation->released_amount)->toBe('0.0000')
            ->and($allocation->refresh()->released_amount)->toBe('0.0000');
        foreach ([$voucher, $voucher->refresh()] as $read) {
            expect([$read->type, $read->status, $read->payment_method, $read->voucher_date->toDateString()])
                ->toBe([VoucherType::Receipt, VoucherStatus::Draft, PaymentMethod::Cash, '2026-03-10'])
                // Money and the rate are strings (R-09).
                ->and($read->only(['exchange_rate', 'amount', 'base_amount']))->toBe(['exchange_rate' => '1.00000000', 'amount' => '100.0000', 'base_amount' => '100.0000']);
        }
        expect($allocation->amount)->toBe('60.0000')
            ->and(fn () => Voucher::factory()->create(['amount' => 1.5]))->toThrow(\InvalidArgumentException::class, 'Not an amount')
            ->and(fn () => VoucherAllocation::factory()->create(['amount' => 1.5]))->toThrow(\InvalidArgumentException::class, 'Not an amount');

        // The relations.
        expect($voucher->partner?->is($partner))->toBeTrue()
            ->and($voucher->cashAccount?->is($cash))->toBeTrue()
            ->and($voucher->allocations->pluck('id')->all())->toBe([$allocation->id])
            ->and($allocation->voucher->is($voucher))->toBeTrue()
            ->and($allocation->invoice->is($invoice))->toBeTrue()
            ->and($invoice->allocations->pluck('id')->all())->toBe([$allocation->id])
            ->and([$voucher->counterAccount, $voucher->reversalOf, $voucher->reversedBy, $voucher->journalEntry])->toBe([null, null, null, null]);
        $account = Account::factory()->create();
        $entry = JournalEntry::factory()->create();
        $reversing = Voucher::factory()->create(['partner_id' => null, 'counter_account_id' => $account->id, 'reversal_of_id' => $voucher->id, 'journal_entry_id' => $entry->id]);
        expect($reversing->counterAccount?->is($account))->toBeTrue()
            ->and($reversing->journalEntry?->is($entry))->toBeTrue()
            ->and($reversing->reversalOf?->is($voucher))->toBeTrue()
            ->and($voucher->refresh()->reversedBy?->is($reversing))->toBeTrue();

        // Audited, vouchers and allocations both, under their tables' names.
        expect(AuditLog::where('auditable_type', 'vouchers')->where('auditable_id', $voucher->id)->sole()->new_values)
            ->toMatchArray(['type' => 'receipt', 'status' => 'draft', 'partner_id' => $partner->id, 'voucher_date' => '2026-03-10', 'amount' => '100.0000'])
            ->and(AuditLog::where('auditable_type', 'voucher_allocations')->where('auditable_id', $allocation->id)->sole()->new_values)
            ->toMatchArray(['voucher_id' => $voucher->id, 'invoice_id' => $invoice->id, 'amount' => '60.0000']);
    });

    expect(Relation::getMorphedModel('vouchers'))->toBe(Voucher::class)
        ->and((new Voucher)->getMorphClass())->toBe('vouchers')
        ->and(Relation::requiresMorphMap())->toBeFalse()
        ->and(fn () => Voucher::count())->toThrow(MissingTenant::class)
        ->and(fn () => VoucherAllocation::count())->toThrow(MissingTenant::class);
});

it('V-27 the database refuses both a partner and a counter account, and neither', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $parts = parts($a);

    expect(fn () => insertVoucher($a->id, $parts, ['counter_account_id' => $parts['account']]))->toThrow(QueryException::class, 'vouchers_party_check')
        ->and(fn () => insertVoucher($a->id, $parts, ['partner_id' => null]))->toThrow(QueryException::class, 'vouchers_party_check')
        ->and(insertVoucher($a->id, $parts))->toBeInt()
        ->and(insertVoucher($a->id, $parts, ['type' => 'payment', 'partner_id' => null, 'counter_account_id' => $parts['account']]))->toBeInt();

    // Each key to another company's row is refused by the composite keys.
    $theirs = parts($b);
    $theirEntry = asCompany($b, fn () => JournalEntry::factory()->create()->id);
    foreach ([['partner_id' => $theirs['partner']], ['partner_id' => null, 'counter_account_id' => $theirs['account']], ['cash_account_id' => $theirs['cash']],
        ['currency_id' => $theirs['currency']], ['created_by' => $theirs['user']], ['posted_by' => $theirs['user']], ['journal_entry_id' => $theirEntry],
        ['reversal_of_id' => insertVoucher($b->id, $theirs)],
        ['branch_id' => DB::table('branches')->insertGetId(['tenant_id' => $b->id, 'code' => 'B9', 'name' => 'فرع'])]] as $columns) {
        expect(fn () => insertVoucher($a->id, $parts, $columns))->toThrow(QueryException::class, 'foreign key constraint');
    }
    expect(DB::table('vouchers')->where('tenant_id', $a->id)->count())->toBe(2);

    expect(foreignKeys('vouchers'))->toBe([
        ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
        ['tenant_id,branch_id', 'branches', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,cash_account_id', 'cash_accounts', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,counter_account_id', 'accounts', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,created_by', 'users', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,currency_id', 'currencies', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,journal_entry_id', 'journal_entries', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,partner_id', 'partners', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,posted_by', 'users', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,reversal_of_id', 'vouchers', 'tenant_id,id', 'restrict', 'restrict'],
    ])->and(columns('vouchers'))->toBe([
        ['id', 'bigint unsigned', false, null], ['tenant_id', 'bigint unsigned', false, null], ['branch_id', 'bigint unsigned', true, null],
        ['type', 'varchar(20)', false, null], ['number', 'varchar(30)', true, null], ['status', 'varchar(20)', false, 'draft'],
        ['voucher_date', 'date', false, null], ['partner_id', 'bigint unsigned', true, null], ['counter_account_id', 'bigint unsigned', true, null],
        ['cash_account_id', 'bigint unsigned', true, null], ['payment_method', 'varchar(20)', false, null],
        ['currency_id', 'bigint unsigned', false, null], ['exchange_rate', 'decimal(18,8)', false, '1.00000000'],
        ['amount', 'decimal(18,4)', false, null], ['base_amount', 'decimal(18,4)', false, null],
        ['description', 'varchar(500)', true, null], ['reference', 'varchar(50)', true, null],
        ['journal_entry_id', 'bigint unsigned', true, null], ['reversal_of_id', 'bigint unsigned', true, null],
        ['created_by', 'bigint unsigned', false, null], ['posted_by', 'bigint unsigned', true, null], ['posted_at', 'timestamp', true, null],
        ['created_at', 'timestamp', true, null], ['updated_at', 'timestamp', true, null],
    ]);
});

it('V-27 the database refuses amount 0', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $parts = parts($a);

    foreach ([['amount' => '0'], ['amount' => '-0.0001'], ['exchange_rate' => '0'], ['exchange_rate' => '-1']] as $columns) {
        expect(fn () => insertVoucher($a->id, $parts, $columns))->toThrow(QueryException::class, 'vouchers_amounts_check');
    }
    expect(insertVoucher($a->id, $parts, ['amount' => '0.0001', 'exchange_rate' => '0.00000001', 'base_amount' => '0']))->toBeInt();

    // The three unique keys: a number once per type, an entry once, a voucher reversed once; drafts have none of them.
    $entry = asCompany($a, fn () => JournalEntry::factory()->create()->id);
    $posted = insertVoucher($a->id, $parts, ['number' => 'RV-2026-00001', 'status' => 'posted', 'journal_entry_id' => $entry]);
    expect(insertVoucher($a->id, $parts, ['reversal_of_id' => $posted]))->toBeInt()
        ->and(fn () => insertVoucher($a->id, $parts, ['number' => 'RV-2026-00001']))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => insertVoucher($a->id, $parts, ['journal_entry_id' => $entry]))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => insertVoucher($a->id, $parts, ['reversal_of_id' => $posted]))->toThrow(UniqueConstraintViolationException::class)
        ->and(insertVoucher($a->id, $parts, ['type' => 'payment', 'number' => 'RV-2026-00001']))->toBeInt()
        ->and(insertVoucher($b->id, parts($b), ['number' => 'RV-2026-00001']))->toBeInt()
        // A voucher with its reversing voucher cannot be deleted under it.
        ->and(fn () => DB::table('vouchers')->where('id', $posted)->delete())->toThrow(QueryException::class, 'foreign key constraint')
        ->and(indexes('vouchers'))->toBe([
            ['id', true], ['tenant_id,branch_id', false], ['tenant_id,cash_account_id,voucher_date', false], ['tenant_id,counter_account_id', false],
            ['tenant_id,created_by', false], ['tenant_id,currency_id', false], ['tenant_id,id', true], ['tenant_id,journal_entry_id', true],
            ['tenant_id,partner_id,voucher_date', false], ['tenant_id,posted_by', false], ['tenant_id,reversal_of_id', true], ['tenant_id,type,number', true],
        ]);
});

it('the database refuses a cheque voucher with a cash account and a cash voucher without one', function () {
    $a = Tenant::factory()->create();
    $parts = parts($a);

    expect(fn () => insertVoucher($a->id, $parts, ['payment_method' => 'cheque']))->toThrow(QueryException::class, 'vouchers_cash_account_check')
        ->and(fn () => insertVoucher($a->id, $parts, ['cash_account_id' => null]))->toThrow(QueryException::class, 'vouchers_cash_account_check')
        ->and(fn () => insertVoucher($a->id, $parts, ['payment_method' => 'bank_transfer', 'cash_account_id' => null]))->toThrow(QueryException::class, 'vouchers_cash_account_check')
        ->and(insertVoucher($a->id, $parts, ['payment_method' => 'cheque', 'cash_account_id' => null]))->toBeInt()
        ->and(insertVoucher($a->id, $parts, ['payment_method' => 'bank_transfer']))->toBeInt();

    // The factory's voucher of each type and method: its kind of party, and a box, a bank or no cash account, in the voucher's currency.
    asCompany($a, function () {
        foreach (VoucherType::cases() as $type) {
            foreach (PaymentMethod::cases() as $method) {
                $factory = $type === VoucherType::Receipt ? Voucher::factory()->receipt() : Voucher::factory()->payment();
                $voucher = match ($method) {
                    PaymentMethod::Cash => $factory->cash(),
                    PaymentMethod::BankTransfer => $factory->bankTransfer(),
                    PaymentMethod::Cheque => $factory->cheque(),
                };
                $voucher = $voucher->create();
                $sales = $type === VoucherType::Receipt;
                $expected = match ($method) {
                    PaymentMethod::Cash => CashAccountType::Cash,
                    PaymentMethod::BankTransfer => CashAccountType::Bank,
                    PaymentMethod::Cheque => null,
                };
                expect([$voucher->type, $voucher->status, $voucher->payment_method, $voucher->number, $voucher->cashAccount?->type])
                    ->toBe([$type, VoucherStatus::Draft, $method, null, $expected])
                    ->and([$voucher->partner?->is_customer, $voucher->partner?->is_supplier])->toBe([$sales, ! $sales])
                    ->and($voucher->cashAccount->currency_id ?? $voucher->currency_id)->toBe($voucher->currency_id);

                // Its allocation names an approved invoice of its party, its currency and the matching kind.
                $invoice = VoucherAllocation::factory()->for($voucher)->create()->invoice;
                expect([$invoice->type, $invoice->status, $invoice->partner_id, $invoice->currency_id])
                    ->toBe([$sales ? InvoiceType::Sales : InvoiceType::Purchase, InvoiceStatus::Approved, $voucher->partner_id, $voucher->currency_id]);
            }
        }
        // A cash account given by the test sets the currency.
        $usd = CashAccount::factory()->bank()->create(['currency_id' => Currency::factory()->create()->id]);
        expect(Voucher::factory()->bankTransfer()->create(['cash_account_id' => $usd])->currency_id)->toBe($usd->currency_id);
    });
});

it('the database refuses released_amount above amount', function () {
    $a = Tenant::factory()->create();
    $voucher = insertVoucher($a->id, parts($a));
    $invoice = invoiceOf($a);

    foreach (['60.0001', '-0.0001'] as $released) {
        expect(fn () => insertAllocation($a->id, $voucher, $invoice, ['released_amount' => $released]))->toThrow(QueryException::class, 'voucher_allocations_released_check');
    }
    foreach (['0', '-1'] as $amount) {
        expect(fn () => insertAllocation($a->id, $voucher, $invoice, ['amount' => $amount]))->toThrow(QueryException::class, 'voucher_allocations_amount_check');
    }
    expect(insertAllocation($a->id, $voucher, $invoice, ['released_amount' => '60']))->toBeInt()
        ->and(DB::table('voucher_allocations')->count())->toBe(1);
});

it('one allocation per voucher and invoice', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $parts = parts($a);
    [$first, $second] = [insertVoucher($a->id, $parts), insertVoucher($a->id, $parts)];
    [$invoice, $other] = [invoiceOf($a), invoiceOf($a)];
    insertAllocation($a->id, $first, $invoice);

    expect(fn () => insertAllocation($a->id, $first, $invoice))->toThrow(UniqueConstraintViolationException::class)
        ->and(insertAllocation($a->id, $first, $other))->toBeInt()
        ->and(insertAllocation($a->id, $second, $invoice))->toBeInt()
        // A key to another company's voucher or invoice is refused.
        ->and(fn () => insertAllocation($a->id, insertVoucher($b->id, parts($b)), $invoice))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(fn () => insertAllocation($a->id, $second, invoiceOf($b)))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(foreignKeys('voucher_allocations'))->toBe([
            ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
            ['tenant_id,invoice_id', 'invoices', 'tenant_id,id', 'restrict', 'restrict'],
            ['tenant_id,voucher_id', 'vouchers', 'tenant_id,id', 'cascade', 'restrict'],
        ])->and(columns('voucher_allocations'))->toBe([
            ['id', 'bigint unsigned', false, null], ['tenant_id', 'bigint unsigned', false, null], ['voucher_id', 'bigint unsigned', false, null],
            ['invoice_id', 'bigint unsigned', false, null], ['amount', 'decimal(18,4)', false, null], ['released_amount', 'decimal(18,4)', false, '0.0000'],
            ['created_at', 'timestamp', true, null], ['updated_at', 'timestamp', true, null],
        ])->and(indexes('voucher_allocations'))->toBe([
            ['id', true], ['tenant_id,id', true], ['tenant_id,invoice_id', false], ['tenant_id,voucher_id,invoice_id', true],
        ]);
});

it('deleting a draft deletes its allocations', function () {
    $a = Tenant::factory()->create();

    asCompany($a, function () {
        $draft = Voucher::factory()->has(VoucherAllocation::factory()->count(2), 'allocations')->create();
        $kept = Voucher::factory()->payment()->has(VoucherAllocation::factory(), 'allocations')->create();
        $draft->delete();

        expect(Voucher::pluck('id')->all())->toBe([$kept->id])
            ->and(VoucherAllocation::pluck('voucher_id')->all())->toBe([$kept->id])
            ->and(AuditLog::where('auditable_type', 'vouchers')->where('event', 'deleted')->sole()->auditable_id)->toBe($draft->id)
            // An invoice an allocation names is held, and only the invoice: the cascade runs from the voucher alone.
            ->and(fn () => $kept->allocations->sole()->invoice->delete())->toThrow(QueryException::class, 'foreign key constraint')
            ->and(Invoice::count())->toBe(3);
    });
});

it('R-12 a draft voucher holds its party, its other account, its cash account and its branch, and lets them go when it is deleted', function () {
    $a = Tenant::factory()->create();

    asCompany($a, function () use ($a) {
        $branch = DB::table('branches')->insertGetId(['tenant_id' => $a->id, 'code' => 'B9', 'name' => 'فرع']);
        $byParty = Voucher::factory()->create(['branch_id' => $branch]);
        $byAccount = Voucher::factory()->payment()->create(['partner_id' => null, 'counter_account_id' => Account::factory()]);
        $held = [$byParty->partner()->sole(), $byParty->cashAccount()->sole(), Branch::query()->whereKey($branch)->sole(), $byAccount->counterAccount()->sole()];
        $guard = app(ReferenceGuard::class);

        foreach ($held as $model) {
            expect($guard->usedKeys([$model]))->toBe([$model->getKey()])
                ->and(fn () => $guard->assertUnused($model))->toThrow(ApiException::class);
        }
        $byParty->delete();
        $byAccount->delete();
        foreach ($held as $model) {
            expect($guard->usedKeys([$model]))->toBe([]);
        }
    });
});
