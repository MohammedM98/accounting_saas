<?php

namespace Tests\Unit\Trade\PartnerModel;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Modules\Trade\Models\Partner;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Books;

/*
| The partners table of database section 5 and journal_lines.partner_id (PK-06-P2-02): company-owned
| (BelongsToTenant, Audited), one code per company, the three checks, the composite keys to currencies,
| accounts and, from a journal line, to partners. The PK-05 lines on receivables or payables with no
| partner stay as they are (R-02) and trade:partnerless-lines lists them.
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
function rawAccount(int $tenantId, string $type = 'asset'): int
{
    return DB::table('accounts')->insertGetId(['tenant_id' => $tenantId, 'code' => (string) fake()->unique()->numberBetween(100000000, 999999999),
        'name_ar' => 'حساب', 'type' => $type, 'normal_balance' => $type === 'asset' ? 'debit' : 'credit', 'level' => 1]);
}

/**
 * A customer row written straight to the table, as only the database stands in its way.
 *
 * @param  array<string, mixed>  $columns
 */
function insertPartner(int $tenantId, string $code, array $columns = []): int
{
    return DB::table('partners')->insertGetId([...['tenant_id' => $tenantId, 'code' => $code, 'name' => 'طرف '.$code,
        'is_customer' => true, 'receivable_account_id' => rawAccount($tenantId)], ...$columns]);
}

it('R-08 is scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    [$partner, $receivable, $payable, $currency] = asCompany($a, function () {
        $receivable = Account::factory()->create();
        $payable = Account::factory()->create(['type' => 'liability', 'normal_balance' => 'credit']);
        $currency = Currency::factory()->create();

        return [Partner::create(['code' => 'C-001', 'name' => 'شركة النور', 'is_customer' => true, 'is_supplier' => true,
            'receivable_account_id' => $receivable->id, 'payable_account_id' => $payable->id, 'currency_id' => $currency->id,
            'credit_limit' => '800', 'payment_terms_days' => 30]), $receivable, $payable, $currency];
    });
    $theirs = asCompany($b, fn () => Partner::factory()->create(['code' => 'C-001']));

    asCompany($a, function () use ($a, $partner, $receivable, $payable, $currency, $theirs) {
        expect(Partner::orderBy('id')->pluck('id')->all())->toBe([$partner->id])
            ->and(Partner::find($theirs->id))->toBeNull()
            ->and($partner->receivableAccount->is($receivable))->toBeTrue()
            ->and($partner->payableAccount->is($payable))->toBeTrue()
            ->and($partner->currency->is($currency))->toBeTrue()
            // tenant_id comes from the company, never from input; is_active is never filled.
            ->and(Partner::create(['code' => 'S-001', 'name' => 'مطبعة الأمل', 'is_supplier' => true, 'payable_account_id' => $payable->id,
                'tenant_id' => 999, 'is_active' => false])->only(['tenant_id', 'is_active']))->toBe(['tenant_id' => $a->id, 'is_active' => true]);

        // A new model reads the database's defaults.
        $fresh = $partner->refresh();
        expect($fresh->is_active)->toBeTrue()->and($fresh->is_customer)->toBeTrue()->and($fresh->payment_terms_days)->toBe(30);

        // Audited.
        expect(AuditLog::where('auditable_type', 'partners')->where('auditable_id', $partner->id)->sole()->new_values)
            ->toMatchArray(['code' => 'C-001', 'name' => 'شركة النور', 'receivable_account_id' => $receivable->id, 'credit_limit' => '800.0000', 'is_active' => true]);
    });

    // A line's partner is read in its own company.
    asCompany($b, function () use ($theirs) {
        $line = JournalLine::factory()->create(['partner_id' => $theirs->id]);
        expect($theirs->is($line->refresh()->partner))->toBeTrue()
            ->and(JournalLine::factory()->create()->partner)->toBeNull();
    });

    expect(fn () => Partner::count())->toThrow(MissingTenant::class);
});

it('V-17 one code per company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    insertPartner($a->id, 'C-001');

    expect(fn () => insertPartner($a->id, 'C-001', ['name' => 'أخرى']))->toThrow(UniqueConstraintViolationException::class)
        ->and(insertPartner($b->id, 'C-001'))->toBeInt()
        ->and(DB::table('partners')->where('code', 'C-001')->count())->toBe(2)
        ->and(collect(Schema::getIndexes('partners'))->map(fn (array $i) => [implode(',', $i['columns']), $i['unique']])->sortBy(0)->values()->all())
        ->toBe([
            ['id', true], ['tenant_id,code', true], ['tenant_id,currency_id', false], ['tenant_id,id', true], ['tenant_id,name', false],
            ['tenant_id,payable_account_id', false], ['tenant_id,receivable_account_id', false],
        ]);
});

it('V-17 the database refuses a party with no kind', function () {
    $a = Tenant::factory()->create();

    expect(fn () => insertPartner($a->id, 'P1', ['is_customer' => false]))->toThrow(QueryException::class, 'partners_kind_check')
        ->and(insertPartner($a->id, 'P2', ['is_customer' => false, 'is_supplier' => true, 'receivable_account_id' => null,
            'payable_account_id' => rawAccount($a->id, 'liability')]))->toBeInt()
        ->and(DB::table('partners')->pluck('code')->all())->toBe(['P2']);
});

it('V-17 the database refuses a customer without a receivable account', function () {
    $a = Tenant::factory()->create();

    expect(fn () => insertPartner($a->id, 'C1', ['receivable_account_id' => null]))->toThrow(QueryException::class, 'partners_receivable_check')
        // A supplier without a payable account, the same.
        ->and(fn () => insertPartner($a->id, 'S1', ['is_customer' => false, 'is_supplier' => true, 'receivable_account_id' => null]))
        ->toThrow(QueryException::class, 'partners_payable_check')
        ->and(DB::table('partners')->count())->toBe(0);
});

it('the database refuses a negative credit limit', function () {
    $a = Tenant::factory()->create();

    expect(fn () => insertPartner($a->id, 'C1', ['credit_limit' => '-0.0001']))->toThrow(QueryException::class, 'partners_credit_limit_check')
        ->and(insertPartner($a->id, 'C2', ['credit_limit' => '0']))->toBeInt()
        ->and(insertPartner($a->id, 'C3', ['credit_limit' => null]))->toBeInt()
        ->and(DB::table('partners')->orderBy('code')->pluck('credit_limit')->all())->toBe(['0.0000', null])
        ->and(collect(Schema::getColumns('partners'))->pluck('type', 'name')->only(['code', 'name', 'is_customer', 'is_supplier', 'tax_number',
            'phone', 'email', 'address', 'credit_limit', 'payment_terms_days', 'notes', 'is_active'])->all())->toBe([
                'code' => 'varchar(20)', 'name' => 'varchar(150)', 'is_customer' => 'tinyint(1)', 'is_supplier' => 'tinyint(1)',
                'tax_number' => 'varchar(30)', 'phone' => 'varchar(30)', 'email' => 'varchar(191)', 'address' => 'text',
                'credit_limit' => 'decimal(18,4)', 'payment_terms_days' => 'smallint unsigned', 'notes' => 'text', 'is_active' => 'tinyint(1)',
            ]);
});

it('V-15 a journal line naming another company\'s partner is refused by the composite key', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $theirs = insertPartner($b->id, 'C-001');
    $line = asCompany($a, fn () => JournalLine::factory()->create());

    expect(fn () => DB::table('journal_lines')->where('id', $line->id)->update(['partner_id' => $theirs]))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(DB::table('journal_lines')->where('id', $line->id)->value('partner_id'))->toBeNull()
        ->and(collect(Schema::getForeignKeys('journal_lines'))->first(fn (array $f) => $f['columns'] === ['tenant_id', 'partner_id']))
        ->toMatchArray(['foreign_table' => 'partners', 'foreign_columns' => ['tenant_id', 'id'], 'on_delete' => 'restrict', 'on_update' => 'restrict'])
        ->and(collect(Schema::getIndexes('journal_lines'))->pluck('columns')->contains(['tenant_id', 'partner_id', 'journal_entry_id']))->toBeTrue()
        ->and(collect(Schema::getColumns('journal_lines'))->firstWhere('name', 'partner_id'))->toMatchArray(['type' => 'bigint unsigned', 'nullable' => true, 'default' => null]);

    // The partners table's own keys: the currency and both accounts of the partner's own company.
    expect(fn () => insertPartner($a->id, 'X1', ['receivable_account_id' => rawAccount($b->id)]))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(fn () => insertPartner($a->id, 'X2', ['is_supplier' => true, 'payable_account_id' => rawAccount($b->id, 'liability')]))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(fn () => insertPartner($a->id, 'X3', ['currency_id' => asCompany($b, fn () => Currency::factory()->create()->id)]))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(collect(Schema::getForeignKeys('partners'))->map(fn (array $f) => [implode(',', $f['columns']), $f['foreign_table'],
            implode(',', $f['foreign_columns']), $f['on_delete'], $f['on_update']])->sortBy(0)->values()->all())->toBe([
                ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
                ['tenant_id,currency_id', 'currencies', 'tenant_id,id', 'restrict', 'restrict'],
                ['tenant_id,payable_account_id', 'accounts', 'tenant_id,id', 'restrict', 'restrict'],
                ['tenant_id,receivable_account_id', 'accounts', 'tenant_id,id', 'restrict', 'restrict'],
            ]);

    // A partner a line names cannot be deleted under it.
    $mine = insertPartner($a->id, 'C-001');
    DB::table('journal_lines')->where('id', $line->id)->update(['partner_id' => $mine]);
    expect(fn () => DB::table('partners')->where('id', $mine)->delete())->toThrow(QueryException::class, 'foreign key constraint');
});

it('a partner\'s money fields cast to four-decimal strings', function () {
    $a = Tenant::factory()->create();

    asCompany($a, function () {
        $partner = Partner::factory()->create(['credit_limit' => '800.5']);
        expect($partner->credit_limit)->toBe('800.5000')
            ->and($partner->refresh()->credit_limit)->toBe('800.5000')
            ->and(Partner::factory()->create(['credit_limit' => null])->refresh()->credit_limit)->toBeNull()
            ->and(fn () => Partner::factory()->create(['credit_limit' => 1.5]))->toThrow(\InvalidArgumentException::class, 'Not an amount');

        // The three states: each kind with its own account, and the other side empty.
        $kinds = fn (Partner $p) => [$p->is_customer, $p->is_supplier, $p->receivable_account_id !== null, $p->payable_account_id !== null];
        expect($kinds(Partner::factory()->customer()->create()))->toBe([true, false, true, false])
            ->and($kinds(Partner::factory()->supplier()->create()))->toBe([false, true, false, true])
            ->and($kinds(Partner::factory()->both()->create()))->toBe([true, true, true, true])
            // Each state sets its kind whatever came before it.
            ->and($kinds(Partner::factory()->supplier()->both()->create()))->toBe([true, true, true, true])
            ->and($kinds(Partner::factory()->both()->customer()->create()))->toBe([true, false, true, false]);
    });
});

it('trade:partnerless-lines lists a PK-05 line on receivables with no partner', function () {
    $owner = Books::company();
    $tenant = (int) $owner->tenant_id;
    $posting = Books::posting();
    // Booked in PK-05: 1102 receivables and 2101 payables with no partner (posting refuses them since V-15, so moved there by raw SQL).
    $sale = Books::moveLine($posting->post(Books::draft([Books::line('1106', '1000.00'), Books::line('4101', '0', '1000.00')])), 1, '1102');
    $buy = Books::moveLine($posting->post(Books::draft([Books::line('5101', '250.00'), Books::line('1106', '0', '250.00')], ['entry_date' => '2026-03-12'])), 2, '2101');
    // Not listed: a draft, a line on another account, an entry already reversed and its reversal.
    Books::moveLine(Books::draft([Books::line('1106', '70.00'), Books::line('4101', '0', '70.00')]), 1, '1102');
    $wrong = Books::moveLine($posting->post(Books::draft([Books::line('1106', '30.00'), Books::line('4101', '0', '30.00')])), 1, '1102');
    $posting->reverse($wrong, '2026-03-15', 'عكس');
    app(TenantContext::class)->clear();
    // Another company with a partnerless line of its own.
    $other = Books::company('other@amal.test');
    Books::moveLine(Books::posting()->post(Books::draft([Books::line('1106', '40.00'), Books::line('4101', '0', '40.00')])), 1, '1102');
    app(TenantContext::class)->clear();

    expect(Artisan::call('trade:partnerless-lines', ['--tenant' => $tenant]))->toBe(0)
        ->and(trim(Artisan::output()))->toBe(implode("\n", [
            "tenant {$tenant} entry {$sale->number} 2026-03-10 line 1 on 1102: debit 1000.0000 credit 0.0000",
            "tenant {$tenant} entry {$buy->number} 2026-03-12 line 2 on 2101: debit 0.0000 credit 250.0000",
        ]));

    // Every company, each by its id.
    expect(Artisan::call('trade:partnerless-lines'))->toBe(0)
        ->and(collect(explode("\n", trim(Artisan::output())))->map(fn (string $l) => explode(' ', $l)[1])->all())
        ->toBe([(string) $tenant, (string) $tenant, (string) $other->tenant_id]);

    // The lines stay as they are (R-02), and a company with none says so; a typo is refused.
    expect(DB::table('journal_lines')->whereNotNull('partner_id')->count())->toBe(0)
        ->and(Artisan::call('trade:partnerless-lines', ['--tenant' => Tenant::factory()->create()->id]))->toBe(0)
        ->and(trim(Artisan::output()))->toBe('No booked line on receivables or payables without a partner.')
        ->and(Artisan::call('trade:partnerless-lines', ['--tenant' => 'x']))->toBe(2)
        // An id with no company is refused, never answered clean.
        ->and(Artisan::call('trade:partnerless-lines', ['--tenant' => (string) (Tenant::max('id') + 1)]))->toBe(2)
        ->and(Artisan::output())->not->toContain('No booked line');
});
