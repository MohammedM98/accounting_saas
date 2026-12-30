<?php

namespace Tests\Feature\Accounting\Taxes;

use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Services\TaxService;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Core\Queries\AuditLogQuery;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;
use Tests\Support\Locks;

use function Pest\Laravel\actingAs;

/*
| The taxes of S3-03 (docs/packages/PK-06.md section 1, PK-06-P3-02): the list, POST, PUT,
| deactivate, activate and DELETE through TaxService. The list answers taxes.manage and the pickers'
| abilities (screens S3, point 1); the writes need taxes.manage. V-18: a rate from 0 to 100 with up
| to four places (tax_rate_invalid), a final active liability account for sales and a final active
| asset account for purchases (tax_account_invalid). A default tax of S1-12 is neither switched off
| nor deleted (decision 103). The company of section 2 (Books) with the VAT16 registration seeds.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

function tax(string $code): Tax
{
    return Tax::query()->where('code', $code)->sole();
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function call(User $user, string $method, string $uri, array $body = []): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs($user, 'web')->json($method, $uri, $body);
}

/**
 * The body of the dialog of S3-03: VAT0 at 0 on the two VAT accounts.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function taxForm(array $with = []): array
{
    return $with + ['code' => 'VAT0', 'name' => 'معفاة', 'rate' => '0', 'sales_account_id' => Books::acc('2103')->id,
        'purchase_account_id' => Books::acc('1105')->id];
}

/**
 * @param  TestResponse<Response>  $response
 * @param  list<string>  $fields
 */
function refusedOnFields(TestResponse $response, string $code, array $fields): void
{
    $response->assertStatus(422)->assertJsonPath('code', $code);
    expect(array_keys((array) $response->json('errors')))->toBe($fields);
}

/** Both default-tax settings set to null, as S1-12 does when no tax is proposed. */
function clearDefaults(User $owner): void
{
    call($owner, 'PUT', '/api/v1/settings', ['settings' => ['default_sales_tax_id' => null, 'default_purchase_tax_id' => null]])->assertOk();
}

it('V-18 refuses bad rates and accounts', function () {
    $owner = Books::company();

    foreach (['-1', '100.0001', '101', '16.12345', 'abc', '', 16] as $rate) {
        refusedOnFields(call($owner, 'POST', '/api/v1/taxes', taxForm(['rate' => $rate])), $rate === '' ? 'validation_failed' : 'tax_rate_invalid', ['rate']);
    }
    $wrong = [
        'sales_account_id' => ['21', '4101', '1105'], // a group, a revenue account, an asset account
        'purchase_account_id' => ['11', '2103', '5101'], // a group, a liability account, an expense account
    ];
    foreach ($wrong as $field => $codes) {
        foreach ($codes as $code) {
            refusedOnFields(call($owner, 'POST', '/api/v1/taxes', taxForm([$field => Books::acc($code)->id])), 'tax_account_invalid', [$field]);
        }
    }
    // A switched-off account is refused too.
    Books::acc('2104')->forceFill(['is_active' => false])->save();
    refusedOnFields(call($owner, 'POST', '/api/v1/taxes', taxForm(['sales_account_id' => Books::acc('2104')->id])), 'tax_account_invalid', ['sales_account_id']);
    // The edges pass: 0 and 100 with four places.
    call($owner, 'POST', '/api/v1/taxes', taxForm(['code' => 'T100', 'rate' => '100.0000']))->assertCreated()->assertJsonPath('data.rate', '100.0000');
    call($owner, 'POST', '/api/v1/taxes', taxForm(['rate' => '0']))->assertCreated()->assertJsonPath('data.rate', '0.0000');
    expect(Tax::query()->orderBy('code')->pluck('code')->all())->toBe(['T100', 'VAT0', 'VAT16']);
});

it('V-18 an edit is checked as a creation, and TaxService checks the accounts on its own', function () {
    $owner = Books::company();
    $vat = tax('VAT16');
    $kept = taxForm(['code' => 'VAT16', 'rate' => '16']);
    $wrong = ['sales_account_id' => '4101', 'purchase_account_id' => '5101']; // a revenue account, an expense account

    foreach ($wrong as $field => $code) {
        $body = [$field => Books::acc($code)->id] + $kept;
        refusedOnFields(call($owner, 'PUT', "/api/v1/taxes/{$vat->id}", $body), 'tax_account_invalid', [$field]);
        Books::refused(fn () => app(TaxService::class)->update($vat, $body), 'tax_account_invalid', $field);
        Books::refused(fn () => app(TaxService::class)->create(['code' => 'VAT0'] + $body), 'tax_account_invalid', $field);
    }
    foreach (['-1', '101'] as $rate) {
        refusedOnFields(call($owner, 'PUT', "/api/v1/taxes/{$vat->id}", ['rate' => $rate] + $kept), 'tax_rate_invalid', ['rate']);
    }

    expect(Tax::sole()->only(['rate', 'sales_account_id', 'purchase_account_id']))
        ->toBe(['rate' => '16.0000', 'sales_account_id' => Books::acc('2103')->id, 'purchase_account_id' => Books::acc('1105')->id]);
});

it('V-18 the database refuses a rate of 101', function () {
    Books::company();
    $vat = DB::table('taxes')->where('id', tax('VAT16')->id);

    foreach (['101', '100.0001', '-1'] as $rate) {
        expect(fn () => $vat->update(['rate' => $rate]))->toThrow(QueryException::class, 'taxes_rate_check');
    }
    // The model and the service, which leaves the rate to the form, are stopped by the same check.
    expect(fn () => tax('VAT16')->update(['rate' => '101']))->toThrow(QueryException::class, 'taxes_rate_check')
        ->and(fn () => app(TaxService::class)->create(taxForm(['rate' => '101'])))->toThrow(QueryException::class, 'taxes_rate_check')
        ->and(Tax::sole()->rate)->toBe('16.0000');
});

// The acceptance examples of S3-03 part 8 by name.

it('Given the seeded VAT16, when the list opens, then it shows 16.0000% on vat_output and vat_input with both default badges', function () {
    $owner = Books::company();
    $id = tax('VAT16')->id;

    $list = call($owner, 'GET', '/api/v1/taxes')->assertOk();
    expect($list->json('data'))->toBe([[
        'id' => $id, 'code' => 'VAT16', 'name' => 'ضريبة القيمة المضافة 16%', 'rate' => '16.0000',
        'sales_account' => ['id' => Books::acc('2103')->id, 'code' => '2103', 'name_ar' => 'ضريبة المخرجات'],
        'purchase_account' => ['id' => Books::acc('1105')->id, 'code' => '1105', 'name_ar' => 'ضريبة المدخلات'],
        'is_active' => true, 'is_default_sales' => true, 'is_default_purchase' => true, 'in_use' => false,
    ]])->and($list->json('meta'))->toBe(['page' => 1, 'per_page' => 100, 'total' => 1]);
});

it('Given a rate of 100.0001, when the tax is saved, then it is refused with tax_rate_invalid beside the rate', function () {
    $owner = Books::company();

    refusedOnFields(call($owner, 'POST', '/api/v1/taxes', taxForm(['rate' => '100.0001'])), 'tax_rate_invalid', ['rate']);
    refusedOnFields(call($owner, 'PUT', '/api/v1/taxes/'.tax('VAT16')->id, taxForm(['code' => 'VAT16', 'rate' => '100.0001'])), 'tax_rate_invalid', ['rate']);
    expect(Tax::count())->toBe(1)->and(tax('VAT16')->rate)->toBe('16.0000');
});

it('Given a revenue account chosen as the sales account by a direct POST, when it is sent, then it is refused with tax_account_invalid', function () {
    $owner = Books::company();

    refusedOnFields(call($owner, 'POST', '/api/v1/taxes', taxForm(['sales_account_id' => Books::acc('4101')->id])), 'tax_account_invalid', ['sales_account_id']);
    expect(Tax::count())->toBe(1);
});

it('Given VAT16 on an approved invoice line, when it is deleted, then it is refused with has_history; when its rate is changed to 17, then the approved line still holds 16.0000', function () {
    $owner = Books::company();
    $id = tax('VAT16')->id;
    clearDefaults($owner); // a default tax is refused on is_default first (decision 103)
    $invoice = Books::invoice('sales', Partner::factory()->customer()->create(), [Books::item('4101', '100.00', ['tax_id' => $id])]);
    Books::invoices()->approve($invoice);

    call($owner, 'DELETE', "/api/v1/taxes/{$id}")->assertStatus(409)->assertJsonPath('code', 'has_history');
    call($owner, 'PUT', "/api/v1/taxes/{$id}", taxForm(['code' => 'VAT16', 'rate' => '17']))->assertOk()->assertJsonPath('data.rate', '17.0000');

    call($owner, 'GET', "/api/v1/invoices/{$invoice->id}")->assertOk()->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.items.0.tax_rate', '16.0000')->assertJsonPath('data.items.0.tax_amount', '16.0000')->assertJsonPath('data.total', '116.0000');
    expect(DB::table('invoice_items')->where('tax_id', $id)->pluck('tax_rate')->all())->toBe(['16.0000']);
});

it('Given a data-entry user, when they open /taxes, then the 403 page shows (refused)', function () {
    Books::company();
    $id = tax('VAT16')->id;

    foreach (['data_entry', 'viewer'] as $role) {
        $user = User::factory()->role($role)->create();
        call($user, 'POST', '/api/v1/taxes', taxForm())->assertForbidden()->assertJsonPath('code', 'forbidden');
        call($user, 'PUT', "/api/v1/taxes/{$id}", taxForm(['code' => 'VAT16']))->assertForbidden();
        call($user, 'POST', "/api/v1/taxes/{$id}/deactivate")->assertForbidden();
        call($user, 'POST', "/api/v1/taxes/{$id}/activate")->assertForbidden();
        call($user, 'DELETE', "/api/v1/taxes/{$id}")->assertForbidden();
    }
    expect(Tax::count())->toBe(1)->and(tax('VAT16')->is_active)->toBeTrue();

    // The accountant holds taxes.manage too.
    call(User::factory()->role('accountant')->create(), 'POST', '/api/v1/taxes', taxForm())->assertCreated();
});

// The cases this step adds.

it('in_use is true once an invoice line names the tax', function () {
    $owner = Books::company();
    $vat0 = call($owner, 'POST', '/api/v1/taxes', taxForm())->assertCreated()->assertJsonPath('data.in_use', false)->json('data.id');
    $inUse = fn () => array_column((array) call($owner, 'GET', '/api/v1/taxes')->assertOk()->json('data'), 'in_use', 'code');
    expect($inUse())->toBe(['VAT0' => false, 'VAT16' => false]);

    // A draft's line is enough, on the tax it names alone; a write of the tax answers it too.
    $invoice = Books::invoice('sales', Partner::factory()->customer()->create(), [Books::item('4101', '100.00', ['tax_id' => $vat0])]);
    expect($inUse())->toBe(['VAT0' => true, 'VAT16' => false]);
    call($owner, 'POST', "/api/v1/taxes/{$vat0}/deactivate")->assertOk()->assertJsonPath('data.in_use', true);

    Books::invoices()->deleteDraft($invoice);
    expect($inUse())->toBe(['VAT0' => false, 'VAT16' => false]);
});

it('refuses switching off or deleting a default tax on is_default', function () {
    $owner = Books::company();
    $id = tax('VAT16')->id;

    refusedOnFields(call($owner, 'POST', "/api/v1/taxes/{$id}/deactivate"), 'validation_failed', ['is_default']);
    refusedOnFields(call($owner, 'DELETE', "/api/v1/taxes/{$id}"), 'validation_failed', ['is_default']);
    // A default of one side only is still a default.
    call($owner, 'PUT', '/api/v1/settings', ['settings' => ['default_sales_tax_id' => null]])->assertOk();
    call($owner, 'GET', '/api/v1/taxes')->assertOk()->assertJsonPath('data.0.is_default_sales', false)->assertJsonPath('data.0.is_default_purchase', true);
    refusedOnFields(call($owner, 'POST', "/api/v1/taxes/{$id}/deactivate"), 'validation_failed', ['is_default']);
    refusedOnFields(call($owner, 'DELETE', "/api/v1/taxes/{$id}"), 'validation_failed', ['is_default']);
    expect(tax('VAT16')->is_active)->toBeTrue();

    // Once both defaults are null, it may be switched off and deleted.
    clearDefaults($owner);
    call($owner, 'POST', "/api/v1/taxes/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    call($owner, 'DELETE', "/api/v1/taxes/{$id}")->assertOk()->assertExactJson(['data' => ['deleted' => true]]);

    // A new tax VAT0 at 0 is switched off and deleted.
    $vat0 = call($owner, 'POST', '/api/v1/taxes', taxForm())->assertCreated()->json('data.id');
    call($owner, 'POST', "/api/v1/taxes/{$vat0}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    call($owner, 'POST', "/api/v1/taxes/{$vat0}/activate")->assertOk()->assertJsonPath('data.is_active', true);
    call($owner, 'DELETE', "/api/v1/taxes/{$vat0}")->assertOk();
    expect(Tax::count())->toBe(0);
});

it('an audit row of a tax shows its code and name', function () {
    $owner = Books::company();
    $id = call($owner, 'POST', '/api/v1/taxes', taxForm())->assertCreated()->json('data.id');
    call($owner, 'PUT', "/api/v1/taxes/{$id}", taxForm(['name' => 'معفاة من الضريبة']))->assertOk()->assertJsonPath('data.name', 'معفاة من الضريبة');
    call($owner, 'POST', "/api/v1/taxes/{$id}/deactivate")->assertOk();
    call($owner, 'POST', "/api/v1/taxes/{$id}/deactivate")->assertOk(); // already off: nothing written

    $rows = AuditLog::query()->where('auditable_type', 'taxes')->where('auditable_id', $id)->orderBy('id')->get();
    expect($rows->pluck('event')->all())->toBe(['created', 'updated', 'updated']);
    $created = (array) $rows->first()?->new_values;
    expect([$created['code'], $created['name'], $created['rate'], $created['sales_account_id'], $created['purchase_account_id'], $created['is_active']])
        ->toBe(['VAT0', 'معفاة', '0.0000', Books::acc('2103')->id, Books::acc('1105')->id, true]);
    expect($rows->map(fn (AuditLog $row) => [$row->event, $row->old_values, $row->new_values])->slice(1)->values()->all())->toBe([
        ['updated', ['name' => 'معفاة'], ['name' => 'معفاة من الضريبة']],
        ['updated', ['is_active' => true], ['is_active' => false]],
    ]);

    // S1-13 labels a tax's rows by its code and name (section 1, Events).
    expect(AuditLogQuery::LABELS['taxes'])->toBe([Tax::class, ['code', 'name']]);
    $logged = call($owner, 'GET', '/api/v1/audit-logs', ['filter' => ['date_from' => now()->subDay()->toDateString(), 'date_to' => now()->addDay()->toDateString(),
        'auditable_type' => 'taxes', 'auditable_id' => $id]])->assertOk();
    expect(array_unique(array_column((array) $logged->json('data'), 'label')))->toBe(['VAT0-معفاة من الضريبة']);
});

it('data entry reads the list for its pickers and cannot write', function () {
    Books::company();
    $vat0 = Tax::create(taxForm(['code' => 'VAT0']));
    $vat0->forceFill(['is_active' => false])->save();

    // Every role reads the list: data entry by invoices.create, the viewer by reports.view (screens S3, point 1).
    foreach (['data_entry', 'viewer', 'accountant'] as $role) {
        $user = User::factory()->role($role)->create();
        $list = call($user, 'GET', '/api/v1/taxes', ['filter' => ['is_active' => '1']])->assertOk();
        expect(array_column((array) $list->json('data'), 'code'))->toBe(['VAT16']);
    }
    $user = User::factory()->role('data_entry')->create();
    call($user, 'POST', '/api/v1/taxes', taxForm(['code' => 'VAT8']))->assertForbidden()->assertJsonPath('code', 'forbidden');
    call($user, 'POST', "/api/v1/taxes/{$vat0->id}/activate")->assertForbidden();

    // The list's search, sort and filters.
    $owner = User::factory()->role('owner')->create();
    expect(array_column((array) call($owner, 'GET', '/api/v1/taxes', ['sort' => '-rate'])->json('data'), 'code'))->toBe(['VAT16', 'VAT0'])
        ->and(array_column((array) call($owner, 'GET', '/api/v1/taxes', ['sort' => 'name'])->json('data'), 'code'))->toBe(['VAT16', 'VAT0'])
        ->and(array_column((array) call($owner, 'GET', '/api/v1/taxes', ['search' => 'معفا'])->json('data'), 'code'))->toBe(['VAT0'])
        ->and(array_column((array) call($owner, 'GET', '/api/v1/taxes', ['filter' => ['is_active' => '0']])->json('data'), 'code'))->toBe(['VAT0'])
        ->and(array_column((array) call($owner, 'GET', '/api/v1/taxes', ['per_page' => 1, 'page' => 2])->json('data'), 'code'))->toBe(['VAT16']);
    foreach ([['sort' => 'tenant_id'], ['filter' => ['is_active' => '2']], ['filter' => ['code' => 'x']], ['per_page' => 101]] as $query) {
        call($owner, 'GET', '/api/v1/taxes', $query)->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }
});

it('another company\'s tax answers 404', function () {
    Books::company();
    $id = tax('VAT16')->id;
    $other = Books::company('owner@other.test');

    call($other, 'PUT', "/api/v1/taxes/{$id}", taxForm(['code' => 'VAT16']))->assertNotFound()->assertJsonPath('code', 'not_found');
    foreach (['deactivate', 'activate'] as $action) {
        call($other, 'POST', "/api/v1/taxes/{$id}/{$action}")->assertNotFound()->assertJsonPath('code', 'not_found');
    }
    call($other, 'DELETE', "/api/v1/taxes/{$id}")->assertNotFound()->assertJsonPath('code', 'not_found');
    // Another company's account does not exist here (validation_failed), and its code is still free here.
    $theirs = app(TenantContext::class)->run((int) Tax::withoutGlobalScopes()->findOrFail($id)->tenant_id, fn () => Books::acc('2103')->id);
    refusedOnFields(call($other, 'POST', '/api/v1/taxes', taxForm(['sales_account_id' => $theirs])), 'validation_failed', ['sales_account_id']);
    call($other, 'POST', '/api/v1/taxes', taxForm())->assertCreated();
    // A code once in the company.
    refusedOnFields(call($other, 'POST', '/api/v1/taxes', taxForm()), 'validation_failed', ['code']);
    refusedOnFields(call($other, 'POST', '/api/v1/taxes', taxForm(['code' => '', 'name' => ''])), 'validation_failed', ['code', 'name']);

    app(TenantContext::class)->run((int) Tax::withoutGlobalScopes()->findOrFail($id)->tenant_id, function () use ($id): void {
        expect(Tax::query()->pluck('id')->all())->toBe([$id])->and(tax('VAT16')->is_active)->toBeTrue()
            ->and(TenantSetting::valueOf('default_sales_tax_id'))->toBe($id);
    });
});

it('V-18 the accounts of a tax keep their type and final flag', function () {
    $owner = Books::company();
    // 2104 and 1107 are ordinary final accounts, no system key, that a new tax names (V-18 wants them final and of their type).
    call($owner, 'POST', '/api/v1/taxes', taxForm(['sales_account_id' => Books::acc('2104')->id, 'purchase_account_id' => Books::acc('1107')->id]))->assertCreated();
    $body = fn (string $code, array $with = []) => $with + ['parent_id' => Books::acc($code)->parent_id, 'code' => $code,
        'name_ar' => Books::acc($code)->name_ar, 'type' => Books::acc($code)->type->value, 'normal_balance' => Books::acc($code)->normal_balance->value,
        'is_group' => false, 'currency_id' => null];

    refusedOnFields(call($owner, 'PUT', '/api/v1/accounts/'.Books::acc('2104')->id, $body('2104', ['type' => 'asset', 'normal_balance' => 'debit',
        'parent_id' => Books::acc('11')->id])), 'validation_failed', ['type']);
    refusedOnFields(call($owner, 'PUT', '/api/v1/accounts/'.Books::acc('1107')->id, $body('1107', ['type' => 'liability', 'normal_balance' => 'credit',
        'parent_id' => Books::acc('21')->id])), 'validation_failed', ['type']);
    foreach (['2104', '1107'] as $code) {
        refusedOnFields(call($owner, 'PUT', '/api/v1/accounts/'.Books::acc($code)->id, $body($code, ['is_group' => true])), 'validation_failed', ['is_group']);
    }
    expect([Books::acc('2104')->type->value, Books::acc('1107')->type->value, Books::acc('2104')->is_group, Books::acc('1107')->is_group])
        ->toBe(['liability', 'asset', false, false]);
    // Its name still changes.
    call($owner, 'PUT', '/api/v1/accounts/'.Books::acc('2104')->id, $body('2104', ['name_ar' => 'رواتب مستحقة الدفع']))->assertOk();
});

it('the list takes the same number of queries for 1 tax and for 11', function () {
    $owner = Books::company();
    $count = function () use ($owner): int {
        Auth::forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        call($owner, 'GET', '/api/v1/taxes')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $count(); // the first call of the test warms what a request reads once (the user's abilities)
    $one = $count();
    foreach (range(1, 10) as $n) {
        Tax::create(taxForm(['code' => "T{$n}"]));
    }

    expect($count())->toBe($one);
});

it('every tax write takes the company row FOR SHARE first (decision 94, PK-06-FX-01)', function () {
    Books::company();
    $taxes = app(TaxService::class);
    $vat0 = $taxes->create(taxForm());

    $writes = [
        'create' => fn () => $taxes->create(taxForm(['code' => 'VAT1'])),
        'update' => fn () => $taxes->update($vat0, taxForm(['name' => 'صفرية'])),
        'deactivate' => fn () => $taxes->deactivate($vat0),
        'activate' => fn () => $taxes->activate($vat0),
        'delete' => fn () => $taxes->delete($vat0),
    ];
    foreach ($writes as $write => $fn) {
        $locks = Locks::during($fn);
        expect($locks[0] ?? '')->toStartWith('select `id` from `tenants`', $write)->toEndWith('lock in share mode');
        if ($write !== 'create') {
            Locks::assertCompanyFirst($locks, 'taxes');
        }
    }
});
