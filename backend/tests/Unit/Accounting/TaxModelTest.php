<?php

namespace Tests\Unit\Accounting\TaxModel;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Core\Settings\DefaultSettings;
use App\Modules\Platform\Registration\StartTrial;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

/*
| The taxes table of database section 4 (PK-06-P2-01): company-owned (BelongsToTenant, Audited), one
| code per company, a rate from 0 to 100, and its two accounts of the tax's own company through the
| composite keys. The data migration gives every company that existed before PK-06 the seeded VAT16.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/**
 * A tax row written straight to the table, as only the database stands in its way.
 *
 * @param  array<string, mixed>  $columns
 */
function insertTax(int $tenantId, string $code, array $columns = []): int
{
    $account = fn (string $type) => DB::table('accounts')->insertGetId(['tenant_id' => $tenantId,
        'code' => (string) fake()->unique()->numberBetween(100000000, 999999999), 'name_ar' => 'حساب', 'type' => $type,
        'normal_balance' => $type === 'asset' ? 'debit' : 'credit', 'level' => 1]);

    return DB::table('taxes')->insertGetId([...['tenant_id' => $tenantId, 'code' => $code, 'name' => 'ضريبة '.$code, 'rate' => '16.0000',
        'sales_account_id' => $account('liability'), 'purchase_account_id' => $account('asset')], ...$columns]);
}

it('R-08 is scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    [$tax, $output, $input] = asCompany($a, function () {
        $output = Account::factory()->create(['type' => 'liability', 'normal_balance' => 'credit']);
        $input = Account::factory()->create();

        return [Tax::create(['code' => 'VAT16', 'name' => 'ضريبة القيمة المضافة 16%', 'rate' => '16',
            'sales_account_id' => $output->id, 'purchase_account_id' => $input->id]), $output, $input];
    });
    $theirs = asCompany($b, fn () => Tax::factory()->create(['code' => 'VAT16']));

    asCompany($a, function () use ($a, $tax, $output, $input, $theirs) {
        expect(Tax::orderBy('id')->pluck('id')->all())->toBe([$tax->id])
            ->and(Tax::find($theirs->id))->toBeNull()
            ->and($tax->salesAccount->is($output))->toBeTrue()
            ->and($tax->purchaseAccount->is($input))->toBeTrue()
            // tenant_id comes from the company, never from input.
            ->and(Tax::create(['code' => 'VAT0', 'name' => 'معفى', 'rate' => '0', 'sales_account_id' => $output->id,
                'purchase_account_id' => $input->id, 'tenant_id' => 999])->tenant_id)->toBe($a->id);

        // The rate is a four-place string, never a float, and a new model reads the database's default.
        $fresh = $tax->refresh();
        expect($fresh->rate)->toBe('16.0000')->and($fresh->is_active)->toBeTrue()->and($tax->is_active)->toBeTrue();

        // Audited.
        expect(AuditLog::where('auditable_type', 'taxes')->where('auditable_id', $tax->id)->sole()->new_values)
            ->toMatchArray(['code' => 'VAT16', 'rate' => '16.0000', 'sales_account_id' => $output->id, 'purchase_account_id' => $input->id, 'is_active' => true]);
    });

    expect(fn () => Tax::count())->toThrow(MissingTenant::class);
});

it('one code per company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    insertTax($a->id, 'VAT16');

    expect(fn () => insertTax($a->id, 'VAT16', ['name' => 'أخرى']))->toThrow(UniqueConstraintViolationException::class)
        ->and(insertTax($b->id, 'VAT16'))->toBeInt()
        ->and(DB::table('taxes')->where('code', 'VAT16')->count())->toBe(2)
        ->and(collect(Schema::getIndexes('taxes'))->where('unique', true)->map(fn (array $i) => implode(',', $i['columns']))->sort()->values()->all())
        ->toBe(['id', 'tenant_id,code', 'tenant_id,id']);
});

it('V-18 the database refuses a rate of 100.0001', function () {
    $a = Tenant::factory()->create();

    expect(fn () => insertTax($a->id, 'T1', ['rate' => '100.0001']))->toThrow(QueryException::class, 'taxes_rate_check')
        ->and(fn () => insertTax($a->id, 'T2', ['rate' => '-0.0001']))->toThrow(QueryException::class, 'taxes_rate_check')
        ->and(insertTax($a->id, 'T3', ['rate' => '100.0000']))->toBeInt()
        ->and(insertTax($a->id, 'T4', ['rate' => '0.0000']))->toBeInt()
        ->and(DB::table('taxes')->orderBy('code')->pluck('rate')->all())->toBe(['100.0000', '0.0000'])
        ->and(collect(Schema::getColumns('taxes'))->pluck('type', 'name')->get('rate'))->toBe('decimal(7,4)');
});

it('V-18 an account of another company is refused by the composite key', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $theirs = DB::table('taxes')->where('id', insertTax($b->id, 'VAT16'))->sole();

    expect(fn () => insertTax($a->id, 'S', ['sales_account_id' => $theirs->sales_account_id]))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(fn () => insertTax($a->id, 'P', ['purchase_account_id' => $theirs->purchase_account_id]))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(DB::table('taxes')->where('tenant_id', $a->id)->count())->toBe(0)
        ->and(collect(Schema::getForeignKeys('taxes'))->map(fn (array $f) => [implode(',', $f['columns']), $f['foreign_table'],
            implode(',', $f['foreign_columns']), $f['on_delete'], $f['on_update']])->sortBy(0)->values()->all())->toBe([
                ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
                ['tenant_id,purchase_account_id', 'accounts', 'tenant_id,id', 'restrict', 'restrict'],
                ['tenant_id,sales_account_id', 'accounts', 'tenant_id,id', 'restrict', 'restrict'],
            ]);

    // An account a tax names cannot be deleted under it.
    expect(fn () => DB::table('accounts')->where('id', $theirs->sales_account_id)->delete())->toThrow(QueryException::class, 'foreign key constraint');
});

/** A company registered as before PK-06: the parts of registration without DefaultTaxes. */
function registerBeforeTaxes(string $email): User
{
    config(['registration.parts' => [DefaultSettings::class, ChartOfAccounts::class, StartTrial::class]]);
    Notification::fake();
    $owner = app(RegistrationService::class)->register(['name' => 'شركة '.$email, 'base_currency_code' => 'ILS'],
        ['name' => 'سامي', 'email' => $email, 'password' => 'amal2026pass']);
    Auth::forgetGuards();

    return $owner;
}

/** Runs the data migration of PK-06-P2-01. */
function seedDefaultTaxes(): void
{
    $files = glob(database_path('migrations/*_seed_default_taxes_for_existing_companies.php')) ?: [];
    expect($files)->toHaveCount(1);
    (require $files[0])->up();
}

/** @return array<string, mixed> a company's taxes and settings, as that company */
function taxesOf(int $tenantId): array
{
    return app(TenantContext::class)->run($tenantId, fn () => [
        'taxes' => Tax::orderBy('id')->get()->map(fn (Tax $t) => [$t->code, $t->name, $t->rate, $t->salesAccount?->system_key,
            $t->purchaseAccount?->system_key, $t->is_active])->all(),
        'settings' => TenantSetting::whereIn('key', ['default_sales_tax_id', 'default_purchase_tax_id'])->orderBy('key')->pluck('value', 'key')->all(),
    ]);
}

it('the data migration seeds VAT16 for a company without a tax and leaves a company with a tax alone', function () {
    $plain = registerBeforeTaxes('plain@alamal.test');
    $taxed = registerBeforeTaxes('taxed@alamal.test');
    // A company that already keeps a tax of its own.
    app(TenantContext::class)->run((int) $taxed->tenant_id, fn () => Tax::create(['code' => 'VAT10', 'name' => 'ضريبة 10%', 'rate' => '10',
        'sales_account_id' => Account::where('system_key', 'vat_output')->value('id'), 'purchase_account_id' => Account::where('system_key', 'vat_input')->value('id')]));
    $preset = registerBeforeTaxes('preset@alamal.test');
    // A company whose sales default is stored as null and whose purchase default is already set: the first is filled, the second kept.
    app(TenantContext::class)->run((int) $preset->tenant_id, function () {
        TenantSetting::create(['key' => 'default_sales_tax_id', 'value' => null]);
        TenantSetting::create(['key' => 'default_purchase_tax_id', 'value' => 777]);
    });
    // A company with no chart (no vat_output, no vat_input), and one with no owner: each skipped and named, never a stop.
    $bare = Tenant::factory()->create(['name' => 'شركة بلا دليل']);
    asCompany($bare, fn () => User::factory()->create()->forceFill(['is_owner' => true])->save());
    $ownerless = registerBeforeTaxes('ownerless@alamal.test');
    DB::table('users')->where('id', $ownerless->id)->update(['is_owner' => false]);
    $before = (int) DB::table('audit_logs')->max('id');

    $log = Log::spy();
    seedDefaultTaxes();

    $vat16 = [['VAT16', 'ضريبة القيمة المضافة 16%', '16.0000', 'vat_output', 'vat_input', true]];
    $plainTaxes = taxesOf((int) $plain->tenant_id);
    $vat16Of = fn (User $owner) => app(TenantContext::class)->run((int) $owner->tenant_id, fn () => Tax::where('code', 'VAT16')->value('id'));
    $defaults = fn (int $id) => ['default_purchase_tax_id' => $id, 'default_sales_tax_id' => $id];
    expect($plainTaxes)->toBe(['taxes' => $vat16, 'settings' => $defaults($vat16Of($plain))])
        // A default stored as null is filled; a default already set is never overwritten.
        ->and(taxesOf((int) $preset->tenant_id))->toBe(['taxes' => $vat16, 'settings' => ['default_purchase_tax_id' => 777, 'default_sales_tax_id' => $vat16Of($preset)]])
        // A company with a tax is left alone: no VAT16, no default written.
        ->and(taxesOf((int) $taxed->tenant_id))->toBe(['taxes' => [['VAT10', 'ضريبة 10%', '10.0000', 'vat_output', 'vat_input', true]], 'settings' => []])
        // The skipped companies have no tax.
        ->and(DB::table('taxes')->whereIn('tenant_id', [$bare->id, $ownerless->tenant_id])->count())->toBe(0);

    // Each seeded company writes its tax and its empty defaults, each with its audit row, by nobody.
    $logs = DB::table('audit_logs')->where('id', '>', $before)->get();
    expect($logs->where('tenant_id', $plain->tenant_id)->pluck('auditable_type')->all())->toBe(['taxes', 'tenant_settings', 'tenant_settings'])
        ->and($logs->where('tenant_id', $preset->tenant_id)->pluck('event')->all())->toBe(['created', 'updated'])
        ->and($logs)->toHaveCount(5)
        ->and($logs->pluck('user_id')->unique()->all())->toBe([null]);

    $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'vat_output')
        && ($context['tenant_id'] ?? null) === $bare->id)->once();
    $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'owner')
        && ($context['tenant_id'] ?? null) === $ownerless->tenant_id)->once();

    // Run again: nothing more.
    seedDefaultTaxes();
    expect(DB::table('audit_logs')->where('id', '>', $before)->count())->toBe(5)
        ->and(DB::table('taxes')->count())->toBe(3);
});
