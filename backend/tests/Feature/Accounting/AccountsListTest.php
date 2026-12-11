<?php

namespace Tests\Feature\Accounting\AccountsList;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Queries\AccountTree;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
| Reading the chart of accounts (docs/packages/PK-04.md section 1, PK-04-P3-02): GET /api/v1/accounts
| one level per call (screens S2, point 2) or as a flat list of search hits with their path, with every
| filter of the contract, for accounts.view and the picker abilities (screens S2, point 1); and
| GET /api/v1/accounts/{id} on accounts.view. Neither carries a balance before PK-05.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/** A company registered as S1-02 does it, with the seeded chart; its owner. */
function nour(string $email = 'owner@nour.test'): User
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => $email, 'password' => 'nour2026pass']);
    Auth::forgetGuards(); // registration signs its owner in

    return $owner;
}

/** @param  callable(): mixed  $fn */
function inCompanyOf(User $user, callable $fn): mixed
{
    return app(TenantContext::class)->run((int) $user->tenant_id, $fn);
}

function member(User $owner, string $role): User
{
    return inCompanyOf($owner, fn () => User::factory()->role($role)->create(['email' => "{$role}.{$owner->tenant_id}@nour.test"]));
}

function account(User $owner, string $code): Account
{
    return inCompanyOf($owner, fn () => Account::query()->where('code', $code)->sole());
}

/** @return TestResponse<Response> */
function call(User $user, string $uri): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs($user, 'web')->getJson($uri);
}

/**
 * @param  TestResponse<Response>  $response
 * @return list<string>
 */
function codes(TestResponse $response): array
{
    return array_column((array) $response->assertOk()->json('data'), 'code');
}

// Section 2's tree, search and picker examples.

it('Given the seeded chart, when GET /api/v1/accounts?filter[parent_id]=null runs, then five accounts come back (1 to 5), and filter[parent_id] of 1 gives 11 and 12 with children_count 8 and 4', function () {
    $owner = nour();
    nour('owner@other.test'); // another company's chart is never listed

    $top = call($owner, '/api/v1/accounts?filter[parent_id]=null');
    expect(codes($top))->toBe(['1', '2', '3', '4', '5'])
        ->and($top->json('meta'))->toBe(['page' => 1, 'per_page' => 100, 'total' => 5, 'currency_code' => 'ILS']);

    $assets = call($owner, '/api/v1/accounts?filter[parent_id]='.account($owner, '1')->id);
    expect(codes($assets))->toBe(['11', '12'])
        ->and(array_column((array) $assets->json('data'), 'children_count'))->toBe([8, 4])
        ->and(array_column((array) $assets->json('data'), 'path'))->toBe([null, null]);
});

it('Given a search for "صندوق", when it runs, then two accounts come back, 1101 "الصندوق الرئيسي" and 1103 "شيكات في الصندوق", each with the path "الأصول › الأصول المتداولة"', function () {
    $owner = nour();

    $hits = call($owner, '/api/v1/accounts?search='.urlencode('صندوق'))->json('data');

    expect(array_map(fn (array $row) => [$row['code'], $row['name_ar'], $row['path']], $hits))->toBe([
        ['1101', 'الصندوق الرئيسي', 'الأصول › الأصول المتداولة'],
        ['1103', 'شيكات في الصندوق', 'الأصول › الأصول المتداولة'],
    ]);
});

it('Given a data-entry user, when they call GET /api/v1/accounts?filter[postable]=1&filter[exclude_reserved]=1, then 33 accounts come back (36 final less the three cheque accounts) with no balance, and GET /api/v1/accounts/{id} answers 403 forbidden', function () {
    $owner = nour();
    $clerk = member($owner, 'data_entry');

    $rows = call($clerk, '/api/v1/accounts?filter[postable]=1&filter[exclude_reserved]=1')->json('data');

    expect($rows)->toHaveCount(33)
        ->and(array_intersect(array_column($rows, 'code'), ['1103', '1104', '2102']))->toBe([])
        ->and(array_filter($rows, fn (array $row) => $row['is_group'] || ! $row['is_active']))->toBe([])
        ->and(array_filter($rows, fn (array $row) => array_key_exists('balance', $row)))->toBe([]);
    call($clerk, '/api/v1/accounts/'.account($owner, '1101')->id)->assertForbidden()->assertJsonPath('code', 'forbidden');
});

// The step's own tests.

it('a page of 100 search hits takes at most 4 queries', function () {
    $owner = nour();
    // 120 hits five levels deep under 5 › 52, with a currency each, so a page of 100 needs paths and currencies.
    $usd = inCompanyOf($owner, fn () => Currency::query()->where('code', 'USD')->sole());
    inCompanyOf($owner, function () use ($owner, $usd) {
        $parent = account($owner, '52');
        foreach (['5290', '529001'] as $level => $code) {
            $parent = Account::factory()->group()->create(['parent_id' => $parent->id, 'code' => $code, 'name_ar' => "مجموعة {$code}",
                'type' => 'expense', 'normal_balance' => 'debit', 'level' => $level + 3]);
        }
        foreach (range(1, 120) as $i) {
            Account::factory()->create(['parent_id' => $parent->id, 'code' => '529001'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'name_ar' => "مصروف تجريبي {$i}", 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 5, 'currency_id' => $usd->id]);
        }
    });

    DB::flushQueryLog();
    DB::enableQueryLog();
    $page = inCompanyOf($owner, fn () => app(AccountTree::class)->page(['search' => 'تجريبي', 'per_page' => 100]));
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    /** @var list<Account> $rows */
    $rows = $page->items();
    expect($queries)->toBeLessThanOrEqual(4)
        ->and($page->total())->toBe(120)
        ->and($rows)->toHaveCount(100)
        ->and(collect($rows)->map(fn (Account $row) => $row->getAttribute('path'))->unique()->all())
        ->toBe(['المصروفات › المصروفات العمومية والإدارية › مجموعة 5290 › مجموعة 529001'])
        ->and(collect($rows)->every(fn (Account $row) => $row->relationLoaded('currency') && $row->currency?->code === 'USD'))->toBeTrue();
});

it('another company\'s account id answers 404', function () {
    $owner = nour();
    $other = nour('owner@other.test');

    call($owner, '/api/v1/accounts/'.account($other, '1101')->id)->assertNotFound()->assertJsonPath('code', 'not_found');
    // A filter by another company's group finds nothing.
    call($owner, '/api/v1/accounts?filter[parent_id]='.account($other, '1')->id)->assertOk()->assertJsonPath('data', []);
});

it('reads one account with its parent and the list fields', function () {
    $owner = nour();
    $usd = inCompanyOf($owner, fn () => Currency::query()->where('code', 'USD')->sole());
    $bank = inCompanyOf($owner, fn () => Account::factory()->create(['parent_id' => account($owner, '1110')->id, 'code' => '1111',
        'name_ar' => 'بنك فلسطين', 'name_en' => 'Bank of Palestine', 'level' => 4, 'currency_id' => $usd->id]));

    call(member($owner, 'viewer'), "/api/v1/accounts/{$bank->id}")->assertOk()->assertExactJson(['data' => [
        'id' => $bank->id, 'parent_id' => account($owner, '1110')->id, 'code' => '1111', 'name_ar' => 'بنك فلسطين',
        'name_en' => 'Bank of Palestine', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'level' => 4,
        'currency' => ['id' => $usd->id, 'code' => 'USD'], 'system_key' => null, 'is_active' => true, 'is_control' => false,
        'children_count' => 0, 'path' => null, 'has_postings' => false,
        'parent' => ['id' => account($owner, '1110')->id, 'code' => '1110', 'name_ar' => 'البنوك'],
    ]]);
    $top = call($owner, '/api/v1/accounts/'.account($owner, '1')->id)->assertOk();
    expect($top->json('data.parent'))->toBeNull()
        ->and($top->json('data.children_count'))->toBe(2);
});

it('filter[type] takes a comma list, and exclude_control leaves out receivables and payables', function () {
    $owner = nour();

    $purchases = call($owner, '/api/v1/accounts?filter[type]=expense,asset&filter[postable]=1&filter[exclude_reserved]=1&filter[exclude_control]=1');
    $rows = (array) $purchases->json('data');
    expect(array_values(array_unique(array_column($rows, 'type'))))->toEqualCanonicalizing(['asset', 'expense'])
        ->and(array_intersect(array_column($rows, 'code'), ['1102', '2101', '1103', '1104']))->toBe([])
        ->and($rows)->toHaveCount(19); // 11 final assets less 1102, 1103 and 1104, and 11 final expenses

    $control = call($owner, '/api/v1/accounts?search=1102')->json('data.0');
    expect($control['is_control'])->toBeTrue()->and($control['system_key'])->toBe('receivables');
    expect(codes(call($owner, '/api/v1/accounts?filter[type]=revenue&filter[is_group]=1')))->toBe(['4', '41', '42']);
});

// PK-06-P3-01: the control accounts (ControlAccounts) and the cash ledgers.

/** Customer C-001 on 1106 and supplier S-001 on 2105, as a party's own control accounts. */
function parties(User $owner): void
{
    inCompanyOf($owner, function () use ($owner) {
        Partner::factory()->customer()->create(['code' => 'C-001', 'receivable_account_id' => account($owner, '1106')->id]);
        Partner::factory()->supplier()->create(['code' => 'S-001', 'payable_account_id' => account($owner, '2105')->id]);
    });
}

it('exclude_control leaves out partner accounts', function () {
    $owner = nour();
    parties($owner);

    $kept = codes(call($owner, '/api/v1/accounts?filter[postable]=1&filter[exclude_control]=1&per_page=100'));
    expect(array_intersect($kept, ['1102', '2101', '1106', '2105']))->toBe([])
        ->and($kept)->toContain('1101', '1107', '2104');
    // Without the filter they are listed, and another company's parties change nothing here.
    expect(codes(call($owner, '/api/v1/accounts?filter[postable]=1&per_page=100')))->toContain('1102', '2101', '1106', '2105');
    $other = nour('owner@other.test');
    expect(codes(call($other, '/api/v1/accounts?filter[postable]=1&filter[exclude_control]=1&per_page=100')))->toContain('1106', '2105');
});

it('exclude_cash leaves out cash ledgers', function () {
    $owner = nour();
    $shop = inCompanyOf($owner, function () use ($owner) {
        $ils = Currency::query()->where('code', 'ILS')->sole();
        $usd = Currency::query()->where('code', 'USD')->sole();
        $shop = Account::factory()->create(['parent_id' => account($owner, '11')->id, 'code' => '1108', 'name_ar' => 'صندوق المحل',
            'level' => 3, 'currency_id' => $ils->id]);
        $bank = Account::factory()->create(['parent_id' => account($owner, '1110')->id, 'code' => '1111', 'name_ar' => 'بنك فلسطين',
            'level' => 4, 'currency_id' => $usd->id]);
        CashAccount::factory()->create(['name' => 'صندوق المحل', 'account_id' => $shop->id]);
        CashAccount::factory()->bank()->create(['name' => 'بنك فلسطين', 'account_id' => $bank->id]);

        return $shop;
    });

    $kept = codes(call($owner, '/api/v1/accounts?filter[type]=asset&filter[postable]=1&filter[exclude_cash]=1'));
    expect(array_intersect($kept, ['1108', '1111']))->toBe([])
        ->and($kept)->toContain('1101', '1106');
    expect(codes(call($owner, '/api/v1/accounts?filter[type]=asset&filter[postable]=1')))->toContain('1108', '1111');
    // A ledger is not a control account.
    call($owner, "/api/v1/accounts/{$shop->id}")->assertOk()->assertJsonPath('data.is_control', false);
});

// PK-07-P3-03: the invoice pickers' two filters (screens S2-01, decision 104).

it('exclude_system leaves out the system accounts', function () {
    $owner = nour();

    $revenue = codes(call($owner, '/api/v1/accounts?filter[type]=revenue&filter[postable]=1&filter[exclude_system]=1&per_page=100'));
    $assets = codes(call($owner, '/api/v1/accounts?filter[type]=asset&filter[postable]=1&filter[exclude_system]=1&per_page=100'));
    $keyed = inCompanyOf($owner, fn () => Account::query()->whereNotNull('system_key')->pluck('code')->all());

    expect(array_intersect([...$revenue, ...$assets], $keyed))->toBe([])
        ->and($revenue)->toContain('4101')->and($assets)->toContain('1101', '1106', '1202')
        ->and(array_intersect($assets, ['1102', '1103', '1104', '1105']))->toBe([]);
    // Without it the system accounts are listed; 0 is refused, as for the other narrowing filters.
    expect(codes(call($owner, '/api/v1/accounts?filter[type]=asset&filter[postable]=1&per_page=100')))->toContain('1102', '1105');
    call($owner, '/api/v1/accounts?filter[exclude_system]=0')->assertStatus(422)->assertJsonPath('code', 'validation_failed');
});

it('usable_currency_id keeps the accounts of no currency and of that currency', function () {
    $owner = nour();
    [$ils, $usd, $jod] = inCompanyOf($owner, function () use ($owner) {
        $ids = array_map(fn (string $code) => Currency::query()->where('code', $code)->sole()->id, ['ILS', 'USD', 'JOD']);
        Account::factory()->create(['parent_id' => account($owner, '12')->id, 'code' => '1204', 'name_ar' => 'حواسيب دولارية',
            'type' => 'asset', 'level' => 3, 'currency_id' => $ids[1]]);
        Account::factory()->create(['parent_id' => account($owner, '12')->id, 'code' => '1205', 'name_ar' => 'معدات بالشيكل',
            'type' => 'asset', 'level' => 3, 'currency_id' => $ids[0]]);

        return $ids;
    });

    $inIls = codes(call($owner, "/api/v1/accounts?filter[type]=asset&filter[postable]=1&filter[usable_currency_id]={$ils}&per_page=100"));
    $inUsd = codes(call($owner, "/api/v1/accounts?filter[type]=asset&filter[postable]=1&filter[usable_currency_id]={$usd}&per_page=100"));
    $inJod = codes(call($owner, "/api/v1/accounts?filter[type]=asset&filter[postable]=1&filter[usable_currency_id]={$jod}&per_page=100"));

    expect($inIls)->toContain('1201', '1205')
        ->and($inIls)->not->toContain('1204')
        ->and($inUsd)->toContain('1201', '1204')
        ->and($inUsd)->not->toContain('1205')
        ->and($inJod)->toContain('1201')
        ->and($inJod)->not->toContain('1204')
        ->and($inJod)->not->toContain('1205');
    call($owner, '/api/v1/accounts?filter[usable_currency_id]=x')->assertStatus(422)->assertJsonPath('code', 'validation_failed');
});

it('is_control is true for a partner\'s account', function () {
    $owner = nour();
    parties($owner);

    foreach (['1106' => true, '2105' => true, '1102' => true, '2101' => true, '1101' => false, '1107' => false] as $code => $control) {
        call($owner, '/api/v1/accounts/'.account($owner, (string) $code)->id)->assertOk()->assertJsonPath('data.is_control', $control);
    }
    $rows = collect((array) call($owner, '/api/v1/accounts?filter[parent_id]='.account($owner, '11')->id)->assertOk()->json('data'));
    expect($rows->where('is_control', true)->pluck('code')->sort()->values()->all())->toBe(['1102', '1106']);
});

it('filters by status and currency, and sorts by name', function () {
    $owner = nour();
    $usd = inCompanyOf($owner, fn () => Currency::query()->where('code', 'USD')->sole());
    inCompanyOf($owner, function () use ($owner, $usd) {
        Account::factory()->create(['parent_id' => account($owner, '1110')->id, 'code' => '1111', 'name_ar' => 'بنك فلسطين', 'level' => 4,
            'currency_id' => $usd->id]);
        $old = account($owner, '5206');
        $old->is_active = false;
        $old->save();
    });

    expect(codes(call($owner, "/api/v1/accounts?filter[currency_id]={$usd->id}")))->toBe(['1111'])
        ->and(codes(call($owner, '/api/v1/accounts?filter[is_active]=0')))->toBe(['5206'])
        ->and(codes(call($owner, '/api/v1/accounts?filter[postable]=1&search=5206')))->toBe([])
        ->and(codes(call($owner, '/api/v1/accounts?filter[parent_id]=null&sort=name_ar')))->toBe(['1', '4', '2', '5', '3'])
        ->and(codes(call($owner, '/api/v1/accounts?filter[parent_id]=null&sort=-code&per_page=2&page=2')))->toBe(['3', '2']);
});

it('refuses an unknown filter, type or sort with validation_failed', function (string $query, string $field) {
    $response = call(nour(), "/api/v1/accounts?{$query}")->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    expect(array_keys((array) $response->json('errors')))->toBe([$field]);
})->with([
    'unknown filter' => ['filter[balance]=1', 'filter'],
    'unknown type' => ['filter[type]=asset,cash', 'filter.type'],
    'parent not an id' => ['filter[parent_id]=top', 'filter.parent_id'],
    'unknown sort' => ['sort=balance', 'sort'],
    'parent id past 18 digits' => ['filter[parent_id]=9999999999999999999', 'filter.parent_id'],
    'postable 0' => ['filter[postable]=0', 'filter.postable'],
    'exclude_control 0' => ['filter[exclude_control]=0', 'filter.exclude_control'],
    'exclude_cash 0' => ['filter[exclude_cash]=0', 'filter.exclude_cash'],
    'page of 101' => ['per_page=101', 'per_page'],
]);

it('every role reads the list for its pickers, only accounts.view reads one account, and the platform owner gets 403', function () {
    $owner = nour();
    $id = account($owner, '1101')->id;
    foreach (['accountant' => 200, 'data_entry' => 403, 'viewer' => 200] as $role => $show) {
        $user = member($owner, $role);
        call($user, '/api/v1/accounts?filter[parent_id]=null')->assertOk();
        call($user, "/api/v1/accounts/{$id}")->assertStatus($show);
    }

    $platform = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => Hash::make('password')]);
    call(User::forSignIn()->findOrFail($platform), '/api/v1/accounts')->assertForbidden()->assertJsonPath('code', 'forbidden');
    call(User::forSignIn()->findOrFail($platform), "/api/v1/accounts/{$id}")->assertForbidden()->assertJsonPath('code', 'forbidden');
});

it('a search still answers when bad data puts a loop in the tree', function () {
    $owner = nour();
    [$x, $y] = inCompanyOf($owner, function () {
        $x = Account::factory()->group()->create(['code' => '9001', 'name_ar' => 'س']);
        $y = Account::factory()->group()->create(['parent_id' => $x->id, 'code' => '9002', 'name_ar' => 'ص', 'level' => 2]);
        Account::factory()->create(['parent_id' => $y->id, 'code' => '9003', 'name_ar' => 'حساب الحلقة', 'level' => 3]);

        return [$x, $y];
    });
    DB::table('accounts')->where('id', $x->id)->update(['parent_id' => $y->id]); // what V-02 refuses

    expect(codes(call($owner, '/api/v1/accounts?search='.urlencode('حساب الحلقة'))))->toBe(['9003']);
});

// PK-05-P3-09: the balances of the tree.

/**
 * The balance and side of each row, by code.
 *
 * @param  TestResponse<Response>  $response
 * @return array<int|string, array{0: string, 1: ?string}> (a code of digits is an int key)
 */
function balances(TestResponse $response): array
{
    $rows = (array) $response->assertOk()->json('data');

    return array_combine(array_column($rows, 'code'), array_map(fn (array $row) => [$row['balance'], $row['balance_side']], $rows));
}

it('a group\'s balance sums its subtree to the balances date', function () {
    // Another company's booked lines never count.
    Books::company('owner@other.test');
    Books::posting()->post(Books::draft([Books::line('1101', '9000.00'), Books::line('3101', '0', '9000.00')]));

    $owner = Books::company();
    $post = fn (array $lines, string $date) => Books::posting()->post(Books::draft($lines, ['entry_date' => $date]));
    $post([Books::line('1101', '500.00'), Books::line('3101', '0', '500.00')], '2026-03-10');
    $post([Books::usd('1111', '100.00', '0', '3.70'), Books::line('1101', '0', '370.00')], '2026-03-20');
    $post([Books::line('5201', '200.00'), Books::line('1101', '0', '200.00')], '2026-04-05');
    // A reversed entry and its reversal both count, and cancel.
    $wrong = $post([Books::line('5202', '50.00'), Books::line('1101', '0', '50.00')], '2026-04-10');
    Books::posting()->reverse($wrong, '2026-04-12', 'عكس قيد خاطئ');
    // A draft never counts.
    Books::draft([Books::line('1101', '1000.00'), Books::line('3101', '0', '1000.00')], ['entry_date' => '2026-03-01']);

    $top = '/api/v1/accounts?filter[parent_id]=null&include=balance&balance_date=';
    expect(balances(call($owner, $top.'2026-03-31')))->toBe([
        '1' => ['500.0000', 'debit'], '2' => ['0.0000', null], '3' => ['500.0000', 'credit'], '4' => ['0.0000', null], '5' => ['0.0000', null],
    ])->and(balances(call($owner, $top.'2026-04-11')))->toBe([
        '1' => ['250.0000', 'debit'], '2' => ['0.0000', null], '3' => ['500.0000', 'credit'], '4' => ['0.0000', null], '5' => ['250.0000', 'debit'],
    ])->and(balances(call($owner, $top.'2026-04-30')))->toBe([
        '1' => ['300.0000', 'debit'], '2' => ['0.0000', null], '3' => ['500.0000', 'credit'], '4' => ['0.0000', null], '5' => ['200.0000', 'debit'],
    ]);

    // The bank group 1110 takes 1111 two levels down; 1101 is a final account.
    $current = balances(call($owner, '/api/v1/accounts?include=balance&balance_date=2026-03-31&filter[parent_id]='.Books::acc('11')->id));
    expect($current['1101'])->toBe(['130.0000', 'debit'])->and($current['1110'])->toBe(['370.0000', 'debit'])
        ->and($current['1102'])->toBe(['0.0000', null]);
    // A search hit carries its balance too.
    expect(balances(call($owner, '/api/v1/accounts?include=balance&balance_date=2026-04-30&search=الرواتب')))->toBe(['5201' => ['200.0000', 'debit']]);
});

it('a page of 100 accounts with balances takes at most 4 queries', function () {
    Books::company();
    $group = Account::factory()->group()->create(['parent_id' => Books::acc('52')->id, 'code' => '5290', 'name_ar' => 'مجموعة 5290',
        'type' => 'expense', 'normal_balance' => 'debit', 'level' => 3]);
    foreach (range(1, 120) as $i) {
        Account::factory()->create(['parent_id' => $group->id, 'code' => '5290'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
            'name_ar' => "مصروف تجريبي {$i}", 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 4,
            'currency_id' => $i % 2 === 0 ? Books::cur('USD')->id : null]);
    }
    Books::posting()->post(Books::draft([Books::line('5290001', '10.00'), Books::line('5290099', '0.50'), Books::line('1101', '0', '10.50')]));

    DB::flushQueryLog();
    DB::enableQueryLog();
    $page = app(AccountTree::class)->page(['filter' => ['parent_id' => (string) $group->id], 'per_page' => 100], '2026-12-31');
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    /** @var list<Account> $rows */
    $rows = $page->items();
    $byCode = collect($rows)->mapWithKeys(fn (Account $row) => [$row->code => $row->only(['balance', 'balance_side'])]);
    expect($queries)->toBeLessThanOrEqual(4)
        ->and($rows)->toHaveCount(100)
        ->and($byCode->get('5290001'))->toBe(['balance' => '10.0000', 'balance_side' => 'debit'])
        ->and($byCode->get('5290099'))->toBe(['balance' => '0.5000', 'balance_side' => 'debit'])
        ->and($byCode->get('5290002'))->toBe(['balance' => '0.0000', 'balance_side' => null]);
});

it('data entry never gets a balance', function () {
    $owner = Books::company();
    Books::posting()->post(Books::draft([Books::line('1101', '500.00'), Books::line('3101', '0', '500.00')]));
    $clerk = member($owner, 'data_entry');

    $rows = (array) call($clerk, '/api/v1/accounts?filter[parent_id]=null&include=balance&balance_date=2026-12-31')->assertOk()->json('data');
    expect($rows)->toHaveCount(5)
        ->and(array_filter($rows, fn (array $row) => array_key_exists('balance', $row) || array_key_exists('balance_side', $row)))->toBe([]);
    // Without include=balance no one gets one; the accountant and the viewer do with it.
    expect(call($owner, '/api/v1/accounts?filter[parent_id]=null')->json('data.0'))->not->toHaveKey('balance');
    foreach (['accountant', 'viewer'] as $role) {
        expect(balances(call(member($owner, $role), '/api/v1/accounts?filter[parent_id]=null&include=balance&balance_date=2026-12-31'))['1'])
            ->toBe(['500.0000', 'debit']);
    }
});

it('a zero balance has no side and the date defaults to today', function () {
    $owner = Books::company();
    Books::posting()->post(Books::draft([Books::line('1101', '75.00'), Books::line('3101', '0', '75.00')], ['entry_date' => '2026-03-20']));

    // 23:30 on 19/03 in UTC is already 20/03 in the company's time zone (Asia/Hebron, UTC+2).
    travelTo(CarbonImmutable::parse('2026-03-19 23:30:00', 'UTC'));
    expect(balances(call($owner, '/api/v1/accounts?filter[parent_id]=null&include=balance')))->toBe([
        '1' => ['75.0000', 'debit'], '2' => ['0.0000', null], '3' => ['75.0000', 'credit'], '4' => ['0.0000', null], '5' => ['0.0000', null],
    ])->and(balances(call($owner, '/api/v1/accounts?filter[parent_id]=null&include=balance&balance_date=2026-03-19'))['1'])->toBe(['0.0000', null]);

    foreach (['balance_date=2026-02-30', 'balance_date=19/03/2026', 'include=balances'] as $query) {
        call($owner, "/api/v1/accounts?include=balance&{$query}")->assertStatus(422)->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors([str_starts_with($query, 'include') ? 'include' : 'balance_date']);
    }
});
