<?php

namespace Tests\Rules\R12;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\CompanyRoles;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Support\Exceptions\ApiException;
use App\Support\MissingTenant;
use App\Support\ReferenceGuard;
use App\Support\Sequence;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;

/*
| R-12: nothing with history is deleted. ReferenceGuard::assertUnused reads the foreign keys that
| point at a table from information_schema and answers 409 has_history when a row points at the
| record, before the restrict key would answer with a database error. PK-01 has users and branches;
| each later package adds its tables here. No route of PK-01 deletes a user, a currency or a company.
|
| The probe tables are made with DDL, which MySQL commits at once, so this file does not run inside
| RefreshDatabase's transaction: each test removes what it made.
*/

beforeEach(function () {
    if (! Schema::hasTable('users')) {
        Artisan::call('migrate');
    }
});

afterEach(function () {
    app(TenantContext::class)->clear();
    Schema::dropIfExists('r12_company_probes');
    Schema::dropIfExists('r12_global_probes');
    DB::table('accounts')->update(['parent_id' => null]); // InnoDB checks the tree's key row by row
    DB::table('cost_centers')->update(['parent_id' => null]);
    DB::table('journal_entries')->update(['reversal_of_id' => null, 'reversed_by_id' => null]); // an entry and its reversal point at each other
    DB::table('fiscal_years')->update(['closing_entry_id' => null]);
    DB::table('invoice_items')->update(['original_item_id' => null]); // a return points at its original, line by line,
    DB::table('invoice_items')->delete();
    DB::table('invoices')->whereNotNull('original_invoice_id')->delete(); // and always at its invoice (a check), so it goes first
    foreach (['invoices', 'journal_lines', 'partners', 'journal_entries', 'cost_centers', 'audit_logs', 'subscriptions', 'periods', 'fiscal_years', 'taxes', 'cash_accounts', 'accounts', 'exchange_rates', 'tenant_settings', 'document_sequences', 'users', 'permissions', 'roles', 'branches', 'currencies', 'tenants'] as $table) {
        DB::table($table)->delete();
    }
});

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/**
 * The guard's answer for $model: null when it passes, else the status and body it answers.
 *
 * @return array{int, array<string, mixed>}|null
 */
function guard(Model $model): ?array
{
    try {
        app(ReferenceGuard::class)->assertUnused($model);
    } catch (ApiException $e) {
        return [$e->status, $e->render()->getData(true)];
    }

    return null;
}

const HAS_HISTORY = [409, ['message' => 'لا يمكن الحذف لأن لهذا السجل حركات، ويمكن تعطيله', 'code' => 'has_history']];

it('R-12 refuses to delete a branch a user points at', function () {
    $tenant = Tenant::factory()->create();

    asCompany($tenant, function () {
        $branch = Branch::factory()->create();
        User::factory()->create(['branch_id' => $branch->id]);

        expect(guard($branch))->toBe(HAS_HISTORY)
            ->and(Branch::whereKey($branch->id)->exists())->toBeTrue();
    });
});

it('R-12 allows deleting a branch nothing points at', function () {
    $tenant = Tenant::factory()->create();

    asCompany($tenant, function () {
        $used = Branch::factory()->create();
        $unused = Branch::factory()->create();
        User::factory()->create(['branch_id' => $used->id]);

        expect(guard($unused))->toBeNull()
            ->and($unused->delete())->toBeTrue()
            ->and(Branch::pluck('id')->all())->toBe([$used->id]);
    });
});

it('R-12 the branch endpoint answers has_history', function () {
    $tenant = Tenant::factory()->create();
    app(CompanyRoles::class)->seed($tenant);
    [$owner, $used, $unused] = asCompany($tenant, function () {
        $used = Branch::factory()->create();
        $owner = User::factory()->role('owner')->create(['branch_id' => $used->id]);

        return [$owner, $used, Branch::factory()->create()];
    });

    actingAs($owner, 'web')->deleteJson("/api/v1/branches/{$used->id}")->assertStatus(409)->assertExactJson(HAS_HISTORY[1]);
    expect(DB::table('branches')->where('id', $used->id)->exists())->toBeTrue();

    Auth::forgetGuards();
    actingAs($owner, 'web')->deleteJson("/api/v1/branches/{$unused->id}")->assertOk();
    expect(DB::table('branches')->where('id', $unused->id)->exists())->toBeFalse();
});

it('R-12 refuses to delete a group with children', function () {
    $tenant = Tenant::factory()->create();
    app(CompanyRoles::class)->seed($tenant);
    [$owner, $group, $child] = asCompany($tenant, function () {
        $owner = User::factory()->role('owner')->create();
        $group = Account::factory()->group()->create();
        $child = Account::factory()->create(['parent_id' => $group->id, 'level' => 2]);

        return [$owner, $group, $child];
    });

    asCompany($tenant, fn () => expect(guard($group))->toBe(HAS_HISTORY));
    actingAs($owner, 'web')->deleteJson("/api/v1/accounts/{$group->id}")->assertStatus(409)->assertExactJson(HAS_HISTORY[1]);
    expect(DB::table('accounts')->where('id', $group->id)->exists())->toBeTrue();

    // Once its child is gone, nothing points at it.
    Auth::forgetGuards();
    actingAs($owner, 'web')->deleteJson("/api/v1/accounts/{$child->id}")->assertOk();
    Auth::forgetGuards();
    actingAs($owner, 'web')->deleteJson("/api/v1/accounts/{$group->id}")->assertOk();
    expect(DB::table('accounts')->whereIn('id', [$group->id, $child->id])->exists())->toBeFalse();
});

it('R-12 refuses to delete a cost center a posted line names', function () {
    $owner = Books::company();
    $group = CostCenter::query()->where('code', '10')->sole();
    $used = CostCenter::query()->where('code', '11')->sole();
    $unused = CostCenter::create(['code' => '12', 'name' => 'فرع نابلس']);
    Books::posting()->post(Books::draft([Books::line('1101', '100.00', '0', ['cost_center_id' => $used->id]), Books::line('3101', '0', '100.00')]));

    expect(guard($used))->toBe(HAS_HISTORY)->and(guard($group))->toBe(HAS_HISTORY)->and(guard($unused))->toBeNull();
    // The line, and the group's child, point at them through the endpoint too; the restrict keys stand behind it.
    foreach ([$used, $group] as $center) {
        Auth::forgetGuards();
        actingAs($owner, 'web')->deleteJson("/api/v1/cost-centers/{$center->id}")->assertStatus(409)->assertExactJson(HAS_HISTORY[1]);
        expect(fn () => DB::table('cost_centers')->where('id', $center->id)->delete())->toThrow(QueryException::class, 'foreign key constraint');
    }
    Auth::forgetGuards();
    actingAs($owner, 'web')->deleteJson("/api/v1/cost-centers/{$unused->id}")->assertOk();
    expect(DB::table('cost_centers')->orderBy('code')->pluck('code')->all())->toBe(['10', '11']);
});

it('R-12 a posted entry is never deleted, a draft is', function () {
    $owner = Books::company();
    $posted = Books::posting()->post(Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]));
    $reversal = Books::posting()->reverse($posted, '2026-03-11', 'عكس');
    $draft = Books::draft([Books::line('1101', '40.00'), Books::line('3101', '0', '40.00')]);
    $booked = fn () => DB::table('journal_lines')->whereIn('journal_entry_id', [$posted->id, $reversal->id])->orderBy('id')->get()->toJson();
    $before = $booked();

    // The posted entry and its reversal stay through the endpoint, and the keys between them refuse a raw delete.
    // A raw delete of a posted entry nothing points at is refused only from PK-12 (rules R-02, the journal guard).
    foreach ([$posted, $reversal] as $entry) {
        Auth::forgetGuards();
        actingAs($owner, 'web')->deleteJson("/api/v1/journal-entries/{$entry->id}")->assertStatus(409)->assertJsonPath('code', 'entry_not_draft');
        expect(fn () => DB::table('journal_entries')->where('id', $entry->id)->delete())->toThrow(QueryException::class, 'foreign key constraint');
    }
    expect($booked())->toBe($before);

    // The draft goes, with its lines.
    Auth::forgetGuards();
    actingAs($owner, 'web')->deleteJson("/api/v1/journal-entries/{$draft->id}")->assertOk()->assertExactJson(['data' => ['deleted' => true]]);
    expect(DB::table('journal_entries')->orderBy('id')->pluck('id')->all())->toBe([$posted->id, $reversal->id])
        ->and(DB::table('journal_lines')->where('journal_entry_id', $draft->id)->exists())->toBeFalse()
        ->and($booked())->toBe($before);
});

it('R-12 an account and a cost center a journal line names, and the user an entry names, are not deleted', function () {
    $owner = Books::company();
    $named = Account::factory()->create();
    $center = CostCenter::create(['code' => '12', 'name' => 'فرع نابلس']);
    $booked = Account::factory()->create();
    $draft = Books::draft([Books::line($named->code, '30.00', '0', ['cost_center_id' => $center->id]), Books::line('3101', '0', '30.00')]);
    Books::posting()->post(Books::draft([Books::line($booked->code, '50.00'), Books::line('3101', '0', '50.00')]));
    $delete = function (string $uri) use ($owner) {
        Auth::forgetGuards();

        return actingAs($owner, 'web')->deleteJson($uri);
    };

    // A draft's line is history while the draft lives; a posted line for ever, the restrict keys behind the guard.
    $delete("/api/v1/accounts/{$named->id}")->assertStatus(409)->assertExactJson(HAS_HISTORY[1]);
    $delete("/api/v1/cost-centers/{$center->id}")->assertStatus(409)->assertExactJson(HAS_HISTORY[1]);
    $delete("/api/v1/accounts/{$booked->id}")->assertStatus(409)->assertExactJson(HAS_HISTORY[1]);
    foreach ([['accounts', $named->id], ['cost_centers', $center->id], ['accounts', $booked->id]] as [$table, $id]) {
        expect(fn () => DB::table($table)->where('id', $id)->delete())->toThrow(QueryException::class, 'foreign key constraint')
            ->and(DB::table($table)->where('id', $id)->exists())->toBeTrue();
    }
    // The owner wrote and posted the entries; with their audit rows out of the way (a raw test delete), the entries' keys still hold them.
    DB::table('audit_logs')->where('user_id', $owner->id)->delete();
    expect(fn () => DB::table('users')->where('id', $owner->id)->delete())->toThrow(QueryException::class, '`journal_entries`, CONSTRAINT')
        ->and(DB::table('users')->where('id', $owner->id)->exists())->toBeTrue();

    // Once the draft is gone, nothing points at the draft's account and center.
    $delete("/api/v1/journal-entries/{$draft->id}")->assertOk();
    $delete("/api/v1/accounts/{$named->id}")->assertOk();
    $delete("/api/v1/cost-centers/{$center->id}")->assertOk();
    expect(DB::table('accounts')->whereIn('id', [$named->id, $booked->id])->pluck('id')->all())->toBe([$booked->id])
        ->and(DB::table('cost_centers')->where('id', $center->id)->exists())->toBeFalse();
});

it('R-12 refuses to delete a party, a tax and a cost center an invoice names', function () {
    $owner = Books::company();
    $party = Partner::factory()->customer()->create();
    $tax = Tax::create(['code' => 'VAT0', 'name' => 'معفاة', 'rate' => '0', 'sales_account_id' => Books::acc('2103')->id, 'purchase_account_id' => Books::acc('1105')->id]);
    $center = CostCenter::create(['code' => '12', 'name' => 'فرع نابلس']);
    $account = Account::factory()->create(['type' => 'revenue', 'normal_balance' => 'credit']);
    // A draft, so no journal line names them: the invoice alone does.
    $invoice = Books::invoice('sales', $party, [Books::item($account->code, '100.00', ['tax_id' => $tax->id, 'cost_center_id' => $center->id])]);
    $delete = function (string $uri) use ($owner) {
        Auth::forgetGuards();

        return actingAs($owner, 'web')->deleteJson($uri);
    };
    $named = ['partners' => $party, 'taxes' => $tax, 'cost-centers' => $center, 'accounts' => $account];

    foreach ($named as $path => $model) {
        expect(guard($model))->toBe(HAS_HISTORY)
            ->and(app(ReferenceGuard::class)->usedKeys([$model]))->toBe([$model->getKey()]);
        $delete("/api/v1/{$path}/{$model->getKey()}")->assertStatus(409)->assertExactJson(HAS_HISTORY[1]);
        // The restrict key stands behind the guard.
        expect(fn () => DB::table($model->getTable())->where('id', $model->getKey())->delete())->toThrow(QueryException::class, 'foreign key constraint');
    }
    expect(DB::table('journal_lines')->count())->toBe(0);

    // Once the draft is gone, nothing points at them.
    $delete("/api/v1/invoices/{$invoice->id}")->assertOk();
    foreach ($named as $path => $model) {
        $delete("/api/v1/{$path}/{$model->getKey()}")->assertOk();
        expect(DB::table($model->getTable())->where('id', $model->getKey())->exists())->toBeFalse();
    }
});

it('R-12 refuses to delete a party, a tax and a cash account with history', function () {
    $owner = Books::company();
    $send = function (string $method, string $uri, array $body = []) use ($owner) {
        Auth::forgetGuards();

        return actingAs($owner, 'web')->json($method, $uri, $body);
    };
    $rows = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->toJson(), ['partners', 'taxes', 'cash_accounts']);

    // Parties: one a booked line names on 1102, one on 2101 whose entry was reversed, one a draft's line alone, one nothing names.
    $customer = Partner::factory()->customer()->create();
    $supplier = Partner::factory()->supplier()->create();
    $drafted = Partner::factory()->customer()->create();
    $unnamed = Partner::factory()->both()->create();
    $line = fn (Partner $partner, string $account, string $debit, string $credit = '0') => Books::line($account, $debit, $credit, ['partner_id' => $partner->id]);
    Books::posting()->post(Books::draft([$line($customer, '1102', '100.00'), Books::line('3101', '0', '100.00')]));
    Books::posting()->reverse(Books::posting()->post(Books::draft([Books::line('3101', '60.00'), $line($supplier, '2101', '0', '60.00')])), '2026-03-11', 'عكس');
    $draft = Books::draft([$line($drafted, '1102', '40.00'), Books::line('3101', '0', '40.00')]);

    // Taxes: VAT16 on an approved invoice and its return, VAT0 on nothing; each is a default of one side.
    $vat16 = Tax::query()->where('code', 'VAT16')->sole();
    $vat0 = Tax::create(['code' => 'VAT0', 'name' => 'معفاة', 'rate' => '0', 'sales_account_id' => Books::acc('2103')->id, 'purchase_account_id' => Books::acc('1105')->id]);
    $invoice = Books::invoices()->approve(Books::invoice('sales', $customer, [Books::item('4101', '100.00', ['tax_id' => $vat16->id])]));
    Books::invoices()->approve(Books::returnOf($invoice, [1 => '1']));
    $send('PUT', '/api/v1/settings', ['settings' => ['default_sales_tax_id' => $vat16->id, 'default_purchase_tax_id' => $vat0->id]])->assertOk();

    // Cash accounts: a bank whose ledger holds an entry and its reversal, a box a row points at (a voucher from PK-08; a probe
    // table here), a box nothing uses.
    $bank = CashAccount::factory()->bank()->create(['account_id' => Books::acc('1111')->id]);
    Books::posting()->reverse(Books::posting()->post(Books::draft([Books::usd('1111', '10.00', '0', '3.7'), Books::line('3101', '0', '37.00')])), '2026-03-11', 'عكس');
    $pointed = CashAccount::factory()->create();
    $unused = CashAccount::factory()->create();
    Schema::create('r12_company_probes', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('tenant_id')->nullable();
        $table->unsignedBigInteger('cash_account_id');
        $table->foreign('cash_account_id')->references('id')->on('cash_accounts')->restrictOnDelete();
    });
    DB::table('r12_company_probes')->insert(['tenant_id' => $owner->tenant_id, 'cash_account_id' => $pointed->id]);
    $before = $rows();

    // A default tax is refused on is_default, named by an invoice or not (decision 103): no key sees a value inside the settings.
    foreach ([$vat16, $vat0] as $tax) {
        $send('DELETE', "/api/v1/taxes/{$tax->id}")->assertStatus(422)->assertExactJson(['message' => __('errors.validation_failed', [], 'ar'),
            'code' => 'validation_failed', 'errors' => ['is_default' => [__('errors.default_tax', [], 'ar')]]]);
    }
    $send('PUT', '/api/v1/settings', ['settings' => ['default_sales_tax_id' => null, 'default_purchase_tax_id' => null]])->assertOk();

    foreach ([['partners', $customer], ['partners', $supplier], ['partners', $drafted], ['taxes', $vat16], ['cash-accounts', $bank], ['cash-accounts', $pointed]] as [$path, $model]) {
        $send('DELETE', "/api/v1/{$path}/{$model->getKey()}")->assertStatus(409)->assertExactJson(HAS_HISTORY[1]);
        // The restrict keys stand behind the guard; no key ties a cash account to the lines of its ledger (decision 103), so only the service holds the bank.
        if (! $model->is($bank)) {
            expect(fn () => DB::table($model->getTable())->where('id', $model->getKey())->delete())->toThrow(QueryException::class, 'foreign key constraint');
        }
    }
    expect($rows())->toBe($before);

    // Nothing points at these, or no longer: they go, and the others stay.
    $send('DELETE', "/api/v1/journal-entries/{$draft->id}")->assertOk();
    DB::table('r12_company_probes')->delete();
    foreach (["partners/{$drafted->id}", "partners/{$unnamed->id}", "taxes/{$vat0->id}", "cash-accounts/{$pointed->id}", "cash-accounts/{$unused->id}"] as $path) {
        $send('DELETE', "/api/v1/{$path}")->assertOk()->assertExactJson(['data' => ['deleted' => true]]);
    }
    expect(DB::table('partners')->orderBy('id')->pluck('id')->all())->toBe([$customer->id, $supplier->id])
        ->and(DB::table('taxes')->pluck('id')->all())->toBe([$vat16->id])
        ->and(DB::table('cash_accounts')->pluck('id')->all())->toBe([$bank->id])
        // A cash account goes without its ledger account.
        ->and(DB::table('accounts')->whereIn('id', [$pointed->account_id, $unused->account_id])->count())->toBe(2);
});

it('R-12 usedKeys reads which rows of a page are in use in one pass, as assertUnused counts them', function () {
    Books::company();
    $group = CostCenter::query()->where('code', '10')->sole();
    $used = CostCenter::query()->where('code', '11')->sole();
    $unused = CostCenter::create(['code' => '12', 'name' => 'فرع نابلس']);
    Books::posting()->post(Books::draft([Books::line('1101', '100.00', '0', ['cost_center_id' => $used->id]), Books::line('3101', '0', '100.00')]));

    expect(app(ReferenceGuard::class)->usedKeys([$unused, $used, $group]))->toBe([$used->id, $group->id])
        ->and(app(ReferenceGuard::class)->usedKeys([$unused]))->toBe([])
        ->and(app(ReferenceGuard::class)->usedKeys([]))->toBe([]);
});

it('R-12 refuses to delete a year whose series gave a number', function () {
    $tenant = Tenant::factory()->create();
    app(CompanyRoles::class)->seed($tenant);
    [$owner, $year] = asCompany($tenant, fn () => [User::factory()->role('owner')->create(),
        app(FiscalYearService::class)->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'])]);
    asCompany($tenant, fn () => DB::transaction(fn () => app(Sequence::class)->next('sales_invoice', '2026')));
    $rows = fn () => [DB::table('fiscal_years')->count(), DB::table('periods')->count(), DB::table('document_sequences')->count()];

    actingAs($owner, 'web')->deleteJson("/api/v1/fiscal-years/{$year->id}")->assertStatus(409)->assertExactJson(HAS_HISTORY[1]);
    expect($rows())->toBe([1, 12, 7]);

    // A row pointing at one of its periods is history too (a journal entry from PK-05; a probe table here).
    $second = asCompany($tenant, fn () => app(FiscalYearService::class)->create(['name' => '2027', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31']));
    Schema::create('r12_company_probes', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('tenant_id')->nullable();
        $table->unsignedBigInteger('period_id');
        $table->foreign('period_id')->references('id')->on('periods')->restrictOnDelete();
    });
    $period = DB::table('periods')->where('fiscal_year_id', $second->id)->where('number', 12)->value('id');
    DB::table('r12_company_probes')->insert(['tenant_id' => $tenant->id, 'period_id' => $period]);
    Auth::forgetGuards();
    actingAs($owner, 'web')->deleteJson("/api/v1/fiscal-years/{$second->id}")->assertStatus(409)->assertExactJson(HAS_HISTORY[1]);
    expect($rows())->toBe([2, 24, 14]);

    // Once nothing points at it, it goes with its periods and sequences.
    DB::table('r12_company_probes')->delete();
    Auth::forgetGuards();
    actingAs($owner, 'web')->deleteJson("/api/v1/fiscal-years/{$second->id}")->assertOk();
    expect($rows())->toBe([1, 12, 7]);
});

it('R-12 an exchange rate may be deleted', function () {
    // Nothing points at a rate (screens S2, S2-03 point 6), so its delete takes no guard. A key that points at
    // exchange_rates later must come with the guard in ExchangeRateService::delete and a case here.
    expect(DB::table('information_schema.KEY_COLUMN_USAGE')->whereRaw('TABLE_SCHEMA = database()')
        ->where('REFERENCED_TABLE_NAME', 'exchange_rates')->pluck('TABLE_NAME')->all())->toBe([]);

    $tenant = Tenant::factory()->create();
    app(CompanyRoles::class)->seed($tenant);
    [$owner, $kept, $rate] = asCompany($tenant, function () {
        $owner = User::factory()->role('owner')->create();
        $usd = Currency::factory()->create(['code' => 'USD']);
        $rate = fn (string $date) => ExchangeRate::factory()->create(['currency_id' => $usd->id, 'rate_date' => $date, 'created_by' => $owner->id]);

        return [$owner, $rate('2026-03-01'), $rate('2026-03-02')];
    });

    actingAs($owner, 'web')->deleteJson("/api/v1/exchange-rates/{$rate->id}")->assertOk()->assertExactJson(['data' => ['deleted' => true]]);
    expect(DB::table('exchange_rates')->pluck('id')->all())->toBe([$kept->id]);
});

it('R-12 the restrict keys refuse a raw delete of an account, a currency and a year with history', function () {
    $tenant = Tenant::factory()->create();
    [$group, $usd, $limited, $year] = asCompany($tenant, function () {
        $owner = User::factory()->create();
        $group = Account::factory()->group()->create();
        Account::factory()->create(['parent_id' => $group->id, 'level' => 2]);
        $usd = Currency::factory()->create(['code' => 'USD']);
        ExchangeRate::factory()->create(['currency_id' => $usd->id, 'created_by' => $owner->id]);
        $jod = Currency::factory()->create(['code' => 'JOD']);
        Account::factory()->create(['currency_id' => $jod->id]);

        return [$group, $usd, $jod, app(FiscalYearService::class)->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'])];
    });

    // A group with a child, a currency with a rate, a currency an account is limited to, a year with its periods.
    foreach ([['accounts', $group->id], ['currencies', $usd->id], ['currencies', $limited->id], ['fiscal_years', $year->id]] as [$table, $id]) {
        expect(fn () => DB::table($table)->where('id', $id)->delete())->toThrow(QueryException::class, 'foreign key constraint')
            ->and(DB::table($table)->where('id', $id)->exists())->toBeTrue();
    }
});

it('R-12 no route deletes a period on its own', function () {
    // A period goes only with its year, through the guarded year delete (above).
    $deletes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => in_array('DELETE', $route->methods(), true))
        ->map(fn ($route) => $route->uri())
        ->filter(fn (string $uri) => preg_match('#(^|/)periods?(/|$)#', $uri) === 1)
        ->values()->all();

    expect($deletes)->toBe([]);
});

it('R-12 no route deletes a user, a currency or a company', function () {
    // A branch is left out on purpose: its DELETE endpoint is behind this guard (above).
    $deletes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => in_array('DELETE', $route->methods(), true))
        ->map(fn ($route) => $route->uri())
        // A route deletes the record its path ends on: users/{user}, not users/{user}/two-factor (S1-09).
        ->filter(fn (string $uri) => preg_match('#(^|/)(users?|currenc(y|ies)|tenants?|compan(y|ies)|me)(/\{\w+\??\})?$#', $uri) === 1)
        ->values()->all();

    expect($deletes)->toBe([]);
});

it('R-12 counts the rows of the current company and those with no company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $branch = asCompany($a, fn () => Branch::factory()->create());

    // A single-column key, so a row of company B can point at company A's branch: the guard does not
    // read it (R-08), and the restrict key still refuses the delete.
    Schema::create('r12_company_probes', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('tenant_id')->nullable();
        $table->unsignedBigInteger('branch_id');
        $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
    });
    DB::table('r12_company_probes')->insert(['tenant_id' => $b->id, 'branch_id' => $branch->id]);

    asCompany($a, fn () => expect(guard($branch))->toBeNull());

    // A row with no company (a platform audit row) is counted.
    DB::table('r12_company_probes')->insert(['tenant_id' => null, 'branch_id' => $branch->id]);
    asCompany($a, fn () => expect(guard($branch))->toBe(HAS_HISTORY));
});

it('R-12 counts every row of a table without tenant_id', function () {
    $tenant = Tenant::factory()->create();
    $branch = asCompany($tenant, fn () => Branch::factory()->create());

    Schema::create('r12_global_probes', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('branch_id');
        $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
    });

    asCompany($tenant, fn () => expect(guard($branch))->toBeNull());
    DB::table('r12_global_probes')->insert(['branch_id' => $branch->id]);
    asCompany($tenant, fn () => expect(guard($branch))->toBe(HAS_HISTORY));
});

it('R-12 a company is in use by its own rows only', function () {
    // $b made without model events, so it has no audit row of its own creation (R-11).
    $a = Tenant::factory()->create();
    $b = Model::withoutEvents(fn () => Tenant::factory()->withoutSubscription()->create());
    asCompany($a, fn () => User::factory()->create());

    asCompany($a, fn () => expect(guard($a))->toBe(HAS_HISTORY));
    asCompany($b, fn () => expect(guard($b))->toBeNull());
    // Its audit row is history too: a company never comes out of the log.
    $c = Tenant::factory()->withoutSubscription()->create();
    asCompany($c, fn () => expect(guard($c))->toBe(HAS_HISTORY));
});

it('R-12 the guard needs a company and refuses another company\'s row', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $branch = asCompany($a, fn () => Branch::factory()->create());

    expect(fn () => guard($branch))->toThrow(MissingTenant::class)
        ->and(fn () => asCompany($b, fn () => guard($branch)))->toThrow(LogicException::class)
        ->and(fn () => asCompany($b, fn () => guard($a)))->toThrow(LogicException::class);
});
