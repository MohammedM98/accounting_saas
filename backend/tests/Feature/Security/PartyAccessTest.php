<?php

namespace Tests\Feature\Security\PartyAccess;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Permission;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbilityMap;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;

/*
| The security walk of PK-06 (PK-06-P5-01) where a special-care point had no test of its own. SB-03: every
| id of the party, tax and cash-account forms, of a journal line's partner, of the default taxes and of the
| list filters is read inside the company, and another company's id answers exactly as an id that does not
| exist. SB-08: a picker's user holding one ability alone never gets a cash account's balance. SB-04: a
| sort or a filter a list does not name is refused.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/**
 * @param  array<string, mixed>  $data
 * @return TestResponse<Response>
 */
function callAs(User $user, string $method, string $path, array $data = []): TestResponse
{
    Auth::forgetGuards();
    if ($method === 'GET') {
        return actingAs($user, 'web')->getJson($data === [] ? $path : $path.'?'.http_build_query($data));
    }

    return actingAs($user, 'web')->json($method, $path, $data);
}

/** A user of the company in context whose own role holds only $ability. */
function onlyHolding(string $ability): User
{
    $role = Role::factory()->create(['key' => "only {$ability}"]);
    Permission::factory()->create(['role_id' => $role->id, 'ability' => $ability]);

    return User::factory()->create(['role_id' => $role->id]);
}

/** The XML of the first sheet of the Excel file $xlsx. */
function sheet(string $xlsx): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($path, $xlsx);
    try {
        return (string) file_get_contents("zip://{$path}#xl/worksheets/sheet1.xml");
    } finally {
        unlink($path);
    }
}

/** An id no row of any table has. */
const NO_ROW = 999_999_999;

it('SB-03 another company\'s id answers as an id that does not exist, in every PK-06 field and filter', function () {
    Books::company('owner@other.test');
    $theirs = ['currency' => Books::cur('ILS')->id, 'receivable' => Books::acc('1102')->id, 'payable' => Books::acc('2101')->id,
        'ledger' => Account::factory()->create(['currency_id' => Books::cur('ILS')->id])->id, 'branch' => Branch::query()->sole()->id,
        'output' => Books::acc('2103')->id, 'input' => Books::acc('1105')->id, 'tax' => Tax::query()->sole()->id,
        'partner' => Partner::factory()->create(['code' => 'C-001'])->id, 'box' => CashAccount::factory()->create()->id];
    // A balance of theirs, so that a list or a total which read it would show it.
    Books::posting()->post(Books::draft([Books::line('1102', '777.77', '0', ['partner_id' => $theirs['partner']]), Books::line('3101', '0', '777.77')]));
    $owner = Books::company();
    $own = ['partner' => Partner::factory()->create()->id, 'box' => CashAccount::factory()->create()->id, 'tax' => Tax::query()->sole()->id];
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')])->id;
    $tables = ['partners', 'taxes', 'cash_accounts', 'journal_entries', 'journal_lines', 'tenant_settings', 'audit_logs'];
    $rows = fn (): array => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->all(), $tables);

    // [method, path, the body with the id at its place, the field the refusal names, the other company's id]
    $party = fn (string $field) => fn (int $id) => AbilityMap::partnerForm('NEW', ['is_supplier' => true, $field => $id]);
    $box = AbilityMap::cashAccountForm($owner);
    $tax = AbilityMap::taxForm($owner, 'NEW');
    $entry = fn (int $id) => Books::head() + ['lines' => [Books::line('1102', '100.00', '0', ['partner_id' => $id]), Books::line('3101', '0', '100.00')]];
    $before = $rows(); // the forms made the ledger of the box
    $forms = [
        [['POST' => '/api/v1/partners', 'PUT' => "/api/v1/partners/{$own['partner']}"], [
            'currency_id' => [$party('currency_id'), $theirs['currency']],
            'receivable_account_id' => [$party('receivable_account_id'), $theirs['receivable']],
            'payable_account_id' => [$party('payable_account_id'), $theirs['payable']],
        ]],
        [['POST' => '/api/v1/cash-accounts', 'PUT' => "/api/v1/cash-accounts/{$own['box']}"], [
            'branch_id' => [fn (int $id) => ['branch_id' => $id] + $box, $theirs['branch']],
            'currency_id' => [fn (int $id) => ['currency_id' => $id] + $box, $theirs['currency']],
            'account_id' => [fn (int $id) => ['account_id' => $id] + $box, $theirs['ledger']],
        ]],
        [['POST' => '/api/v1/taxes', 'PUT' => "/api/v1/taxes/{$own['tax']}"], [
            'sales_account_id' => [fn (int $id) => ['sales_account_id' => $id] + $tax, $theirs['output']],
            'purchase_account_id' => [fn (int $id) => ['purchase_account_id' => $id] + $tax, $theirs['input']],
        ]],
        [['POST' => '/api/v1/journal-entries', 'PUT' => "/api/v1/journal-entries/{$draft}"], ['lines.0.partner_id' => [$entry, $theirs['partner']]]],
        [['PUT' => '/api/v1/settings'], [
            'settings.default_sales_tax_id' => [fn (int $id) => ['settings' => ['default_sales_tax_id' => $id]], $theirs['tax']],
            'settings.default_purchase_tax_id' => [fn (int $id) => ['settings' => ['default_purchase_tax_id' => $id]], $theirs['tax']],
        ]],
    ];
    $march = ['account_id' => Books::acc('1102')->id, 'date_from' => '2026-03-01', 'date_to' => '2026-03-31'];
    $filter = fn (string $name, array $with = [], array $filters = []) => fn (int $id) => $with + ['filter' => [$name => $id] + $filters];
    foreach (['/api/v1/partners' => [], '/api/v1/partners/export' => ['format' => 'xlsx']] as $path => $with) {
        $forms[] = [['GET' => $path], ['filter.currency_id' => [$filter('currency_id', $with), $theirs['currency']],
            'filter.control_account_id' => [$filter('control_account_id', $with), $theirs['receivable']]]];
    }
    $forms[] = [['GET' => '/api/v1/cash-accounts'], ['filter.currency_id' => [$filter('currency_id'), $theirs['currency']],
        'filter.branch_id' => [$filter('branch_id'), $theirs['branch']]]];
    foreach (['/api/v1/journal-entries' => [[], []], '/api/v1/journal-entries/export' => [['format' => 'xlsx'], []],
        '/api/v1/reports/general-ledger' => [[], $march], '/api/v1/reports/general-ledger/export' => [['format' => 'xlsx'], $march]] as $path => [$with, $filters]) {
        $forms[] = [['GET' => $path], ['filter.partner_id' => [$filter('partner_id', $with, $filters), $theirs['partner']]]];
    }

    foreach ($forms as [$routes, $fields]) {
        foreach ($routes as $method => $path) {
            foreach ($fields as $field => [$body, $id]) {
                $foreign = callAs($owner, $method, $path, $body($id))->assertStatus(422)->assertJsonPath('code', 'validation_failed');
                expect(array_keys((array) $foreign->json('errors')))->toBe([$field], "{$method} {$path}")
                    ->and($foreign->json())->toBe(callAs($owner, $method, $path, $body(NO_ROW))->json(), "{$method} {$path} on {$field}");
            }
        }
    }

    // The ticked rows of the bulk bar: another company's party is not listed, counted or summed, in the list and its file.
    $listed = fn (int $id) => callAs($owner, 'GET', '/api/v1/partners', ['filter' => ['ids' => [$id]], 'include' => 'balance'])->assertOk()->json();
    $file = fn (int $id) => sheet(callAs($owner, 'GET', '/api/v1/partners/export', ['format' => 'xlsx', 'filter' => ['ids' => [$id]]])->assertOk()->streamedContent());
    expect($listed($theirs['partner']))->toBe($listed(NO_ROW))->toHaveKey('data', [])
        ->and($file($theirs['partner']))->toBe($file(NO_ROW))->toContain('<row r="1"')
        ->and($file($theirs['partner']))->not->toContain('<row r="2"');

    // A record in the path: the same 404 as a record that does not exist, on every route that takes one.
    foreach (['partners' => 'partner', 'taxes' => 'tax', 'cash-accounts' => 'box'] as $path => $key) {
        $calls = [['PUT', ''], ['DELETE', ''], ['POST', '/activate'], ['POST', '/deactivate'], ...($path === 'partners' ? [['GET', '']] : [])];
        foreach ($calls as [$method, $action]) {
            $foreign = callAs($owner, $method, "/api/v1/{$path}/{$theirs[$key]}{$action}")->assertNotFound();
            expect($foreign->json())->toBe(callAs($owner, $method, "/api/v1/{$path}/".NO_ROW.$action)->assertNotFound()->json());
        }
    }
    expect($rows())->toEqual($before);

    // A code another company uses is free, so a refusal never tells that it is taken there.
    callAs($owner, 'POST', '/api/v1/partners', AbilityMap::partnerForm('C-001'))->assertCreated();
});

it('SB-08 a picker holding one ability alone never gets a cash account\'s balance', function () {
    $owner = Books::company();
    foreach (['صندوق أ' => '100.00', 'صندوق ب' => '777.77', 'صندوق ج' => '300.00'] as $name => $amount) {
        $box = CashAccount::factory()->create(['name' => $name]);
        $ledger = Account::query()->findOrFail($box->account_id)->code;
        Books::posting()->post(Books::draft([Books::line($ledger, $amount), Books::line('3101', '0', $amount)]));
    }
    $names = fn (TestResponse $r): array => array_column((array) $r->assertOk()->json('data'), 'name');
    $list = fn (User $user, array $query = []): TestResponse => callAs($user, 'GET', '/api/v1/cash-accounts', $query);
    $byName = ['صندوق أ', 'صندوق ب', 'صندوق ج'];
    $manager = onlyHolding('cash-accounts.manage');
    expect($names($list($manager, ['sort' => '-balance'])))->toBe(['صندوق ب', 'صندوق ج', 'صندوق أ']) // the order a picker must not learn
        ->and(array_column((array) $list($manager, ['include' => 'balance'])->json('data'), 'balance'))->toBe(['100.0000', '777.7700', '300.0000']);

    foreach (['vouchers.create', 'cheques.manage', 'vouchers.view', 'cheques.view'] as $ability) {
        $picker = onlyHolding($ability);
        foreach ([['include' => 'balance'], ['include' => 'balance', 'sort' => 'balance'], ['include' => 'balance', 'sort' => '-balance'], ['sort' => 'balance']] as $query) {
            $answer = $list($picker, $query);
            expect($names($answer))->toBe($byName, "{$ability} ".json_encode($query));
            foreach (['balance', '777.77', 'stats'] as $secret) {
                expect((string) $answer->getContent())->not->toContain($secret);
            }
        }
        // No other way in: neither a write, whose answer holds the balance, nor the chart's or the ledger's figure.
        $id = (int) CashAccount::query()->value('id');
        foreach ([['PUT', "/{$id}"], ['POST', "/{$id}/deactivate"], ['POST', "/{$id}/activate"], ['DELETE', "/{$id}"], ['POST', '']] as [$method, $path]) {
            callAs($picker, $method, "/api/v1/cash-accounts{$path}")->assertForbidden();
        }
        callAs($picker, 'GET', '/api/v1/reports/general-ledger')->assertForbidden();
        // Of the four only vouchers.create opens the chart (AccountPolicy::PICKERS), and without its balances.
        $chart = callAs($picker, 'GET', '/api/v1/accounts', ['include' => 'balance'])->assertStatus($ability === 'vouchers.create' ? 200 : 403);
        expect((string) $chart->getContent())->not->toContain('777.77');
    }

    // The account pickers of the three new forms read the chart without its balances.
    foreach ([onlyHolding('partners.manage'), onlyHolding('taxes.manage'), $manager] as $user) {
        $chart = callAs($user, 'GET', '/api/v1/accounts', ['include' => 'balance'])->assertOk();
        expect(array_filter((array) $chart->json('data'), fn (array $row) => array_key_exists('balance', $row)))->toBe([])
            ->and((string) $chart->getContent())->not->toContain('777.77');
    }
});

it('SB-04 a sort or a filter a PK-06 list does not name is refused', function () {
    $owner = Books::company();
    $lists = ['/api/v1/partners' => [], '/api/v1/partners/export' => ['format' => 'xlsx'], '/api/v1/taxes' => [], '/api/v1/cash-accounts' => []];
    foreach ($lists as $path => $with) {
        foreach (['tenant_id', 'credit_limit', 'name desc', '--name', 'name;drop table partners', '(select password from users limit 1)', ['name']] as $sort) {
            callAs($owner, 'GET', $path, $with + ['sort' => $sort])->assertStatus(422)->assertJsonValidationErrors(['sort']);
        }
        foreach (['tenant_id' => '1', 'notes' => 'x', 'name) or (1=1' => '1'] as $name => $value) {
            callAs($owner, 'GET', $path, $with + ['filter' => [$name => $value]])->assertStatus(422)->assertJsonValidationErrors(['filter']);
        }
        callAs($owner, 'GET', $path, $with + ['filter' => ['is_active' => '1 or 1=1']])->assertStatus(422)->assertJsonValidationErrors(['filter.is_active']);
        callAs($owner, 'GET', $path, $with + ['per_page' => 101])->assertStatus(422)->assertJsonValidationErrors(['per_page']);
        callAs($owner, 'GET', $path, $with + ['search' => ['name' => 'x']])->assertStatus(422)->assertJsonValidationErrors(['search']);
    }
    // A search is text: its wildcards are escaped, so "_" finds that character alone, which no row here holds.
    Partner::factory()->create(['name' => 'شركة النور', 'email' => null]);
    CashAccount::factory()->create(['name' => 'صندوق أ']);
    foreach (['partners', 'taxes', 'cash-accounts'] as $list) {
        expect(callAs($owner, 'GET', "/api/v1/{$list}")->assertOk()->json('data'))->toHaveCount(1, $list);
        foreach (['_', "' or 1=1 -- "] as $search) {
            expect(callAs($owner, 'GET', "/api/v1/{$list}", ['search' => $search])->assertOk()->json('data'))->toBe([], "{$list} {$search}");
        }
    }
    // More rows than a page through the bulk bar's ids.
    callAs($owner, 'GET', '/api/v1/partners', ['filter' => ['ids' => range(1, 101)]])->assertStatus(422)->assertJsonValidationErrors(['filter.ids']);
});
