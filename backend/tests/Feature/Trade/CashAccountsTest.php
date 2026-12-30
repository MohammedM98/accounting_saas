<?php

namespace Tests\Feature\Trade\CashAccounts;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\AccountService;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\User;
use App\Modules\Core\Queries\AuditLogQuery;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Services\CashAccountService;
use App\Support\Money;
use App\Support\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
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
| The cash boxes and bank accounts of S3-04 (docs/packages/PK-06.md section 1, PK-06-P3-05, V-19).
| The company of section 2: Books' company, 1101 "الصندوق الرئيسي" limited to ILS, 1111 "بنك فلسطين"
| limited to USD, and 1108 "صندوق المحل" under 11 limited to ILS. A voucher of PK-08 is written here
| as a posted manual entry on the ledger account.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/** The company of section 2, signed in as its owner. */
function company(string $email = 'owner@amal.test'): User
{
    $owner = Books::company($email);
    $ils = Books::cur('ILS')->id;
    Books::acc('1101')->forceFill(['currency_id' => $ils])->save();
    Account::create(['parent_id' => Books::acc('11')->id, 'code' => '1108', 'name_ar' => 'صندوق المحل', 'type' => 'asset',
        'normal_balance' => 'debit', 'level' => 3, 'currency_id' => $ils]);

    return $owner;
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
 * The body of the dialog of S3-04: an ILS cash box on $ledger unless said.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function form(string $ledger = '1101', array $with = []): array
{
    return $with + ['type' => 'cash', 'name' => 'الصندوق الرئيسي', 'branch_id' => null, 'currency_id' => Books::acc($ledger)->currency_id,
        'account_id' => Books::acc($ledger)->id];
}

/**
 * A cash account saved through the API; its id.
 *
 * @param  array<string, mixed>  $with
 */
function saved(User $owner, string $ledger = '1101', array $with = []): int
{
    return (int) call($owner, 'POST', '/api/v1/cash-accounts', form($ledger, $with))->assertCreated()->json('data.id');
}

/**
 * A manual entry posted on $date (10/03/2026 unless said): $account debited $debit and credited $credit
 * against 3101, in the account's currency (USD at 3.70 on 1111).
 */
function book(string $account, string $debit, string $credit, string $date = '2026-03-10', bool $draft = false): JournalEntry
{
    $line = $account === '1111' ? Books::usd($account, $debit, $credit, '3.7') : Books::line($account, $debit, $credit);
    $base = fn (string $amount) => $account === '1111' ? Money::mul($amount, '3.7', 2) : $amount;
    $entry = Books::draft([$line, Books::line('3101', $base($credit), $base($debit))], ['entry_date' => $date]);

    return $draft ? $entry : Books::posting()->post($entry);
}

/**
 * @param  TestResponse<Response>  $response
 * @return array<string, mixed> one row of the list by its name
 */
function row(TestResponse $response, string $name): array
{
    $rows = array_values(array_filter((array) $response->json('data'), fn (array $row) => $row['name'] === $name));
    expect($rows)->toHaveCount(1);

    return $rows[0];
}

/** @return array{value: string, previous: null, change: null} */
function figure(string $value): array
{
    return ['value' => $value, 'previous' => null, 'change' => null];
}

// V-19 (rules.md).

it('V-19 ties one cash account to one asset account in its currency', function () {
    $owner = company();
    $ils = Books::cur('ILS')->id;
    $refused = fn (string $ledger, string $code) => call($owner, 'POST', '/api/v1/cash-accounts', form($ledger, ['currency_id' => $ils]))
        ->assertStatus(422)->assertJsonPath('code', $code)->assertJsonStructure(['errors' => ['account_id']]);

    // A liability account, even limited to the box's currency.
    Books::acc('2104')->forceFill(['currency_id' => $ils])->save();
    $refused('2104', 'cash_ledger_invalid');
    // An account open to any currency, and one limited to another currency.
    $refused('1106', 'cash_ledger_invalid');
    $refused('1111', 'cash_ledger_invalid');
    // A group account and a switched-off one.
    Books::acc('1110')->forceFill(['currency_id' => $ils])->save();
    $refused('1110', 'cash_ledger_invalid');
    Books::acc('1107')->forceFill(['currency_id' => $ils, 'is_active' => false])->save();
    $refused('1107', 'cash_ledger_invalid');
    // An account already used by another cash box.
    saved($owner, '1101');
    $refused('1101', 'cash_ledger_taken');

    expect(CashAccount::query()->pluck('account_id')->all())->toBe([Books::acc('1101')->id]);
});

it('V-19 CashAccountService refuses a wrong ledger and a taken one on its own', function () {
    company();
    $ils = Books::cur('ILS')->id;
    $service = app(CashAccountService::class);
    $box = $service->create(form('1101'));
    $other = $service->create(form('1108', ['name' => 'صندوق المحل']));
    foreach (['2104', '1110', '1107'] as $code) {
        Books::acc($code)->forceFill(['currency_id' => $ils, 'is_active' => $code !== '1107'])->save();
    }

    // A liability, a group, a switched-off account, one of another currency and one that does not exist; each by a creation and by a move.
    foreach ([...array_map(fn (string $code) => Books::acc($code)->id, ['2104', '1110', '1107', '1111']), 999999] as $id) {
        Books::refused(fn () => $service->create(form('1101', ['account_id' => $id])), 'cash_ledger_invalid', 'account_id');
        if ($id !== 999999) {
            Books::refused(fn () => $service->update($other, form('1108', ['account_id' => $id])), 'cash_ledger_invalid', 'account_id');
        }
    }
    Books::refused(fn () => $service->create(form('1101', ['type' => 'bank'])), 'cash_ledger_taken', 'account_id');
    Books::refused(fn () => $service->update($other, form('1101')), 'cash_ledger_taken', 'account_id');

    expect(CashAccount::query()->orderBy('id')->pluck('account_id', 'id')->all())
        ->toBe([$box->id => Books::acc('1101')->id, $other->id => Books::acc('1108')->id]);
});

it('V-19 the database refuses a second cash account on one ledger', function () {
    company();
    $service = app(CashAccountService::class);
    $box = $service->create(form('1101'));
    $other = $service->create(form('1108', ['name' => 'صندوق المحل']));
    $second = ['tenant_id' => $box->tenant_id, 'type' => 'bank', 'name' => 'بنك', 'account_id' => $box->account_id, 'currency_id' => $box->currency_id];
    $key = 'cash_accounts_tenant_id_account_id_unique';

    expect(fn () => DB::table('cash_accounts')->insert($second))->toThrow(UniqueConstraintViolationException::class, $key)
        ->and(fn () => DB::table('cash_accounts')->where('id', $other->id)->update(['account_id' => $box->account_id]))
        ->toThrow(UniqueConstraintViolationException::class, $key)
        // The model too, called without the service.
        ->and(fn () => CashAccount::create($second))->toThrow(UniqueConstraintViolationException::class, $key)
        ->and(CashAccount::query()->orderBy('id')->pluck('account_id')->all())->toBe([Books::acc('1101')->id, Books::acc('1108')->id]);
});

it('V-19 the ledger\'s currency cannot change under the cash account', function () {
    $owner = company();
    saved($owner, '1101');
    saved($owner, '1111', ['type' => 'bank', 'name' => 'بنك فلسطين']);

    // Neither to the other currency nor to any currency: from the account form, and from AccountService without it. No line is booked, so V-03 is not what refuses.
    foreach (['1101' => 'USD', '1111' => 'ILS'] as $code => $wanted) {
        $account = Books::acc((string) $code);
        foreach ([Books::cur($wanted)->id, null] as $currency) {
            $body = $account->only(['parent_id', 'code', 'name_ar', 'name_en', 'type', 'normal_balance', 'is_group']) + ['currency_id' => $currency];
            call($owner, 'PUT', "/api/v1/accounts/{$account->id}", $body)->assertStatus(422)->assertJsonPath('code', 'validation_failed')
                ->assertJsonPath('errors.currency_id.0', __('errors.cash_ledger_kept', [], 'ar'));
            Books::refused(fn () => app(AccountService::class)->update($account->fresh() ?? $account, $body), 'validation_failed', 'currency_id');
        }
    }
    // Nor does the cash account's own currency leave its ledger's.
    $box = CashAccount::query()->where('type', 'cash')->sole();
    call($owner, 'PUT', "/api/v1/cash-accounts/{$box->id}", form('1101', ['currency_id' => Books::cur('USD')->id]))
        ->assertStatus(422)->assertJsonPath('code', 'cash_ledger_invalid');

    expect([Books::acc('1101')->currency_id, $box->refresh()->currency_id, Books::acc('1111')->currency_id])
        ->toBe([Books::cur('ILS')->id, Books::cur('ILS')->id, Books::cur('USD')->id]);
});

// The acceptance examples of S3-04 part 8 by name.

it('Given an ILS cash box, when a ledger account limited to USD is picked by a direct POST, then it is refused with cash_ledger_invalid', function () {
    $owner = company();

    call($owner, 'POST', '/api/v1/cash-accounts', form('1111', ['currency_id' => Books::cur('ILS')->id]))
        ->assertStatus(422)->assertJsonPath('code', 'cash_ledger_invalid')
        ->assertJsonPath('errors.account_id.0', __('errors.cash_ledger_invalid', [], 'ar'));
    expect(CashAccount::count())->toBe(0);
});

it('Given an account already tied to "الصندوق الرئيسي", when a second cash box is saved on it, then it is refused with cash_ledger_taken', function () {
    $owner = company();
    $box = saved($owner, '1101');
    $other = saved($owner, '1108', ['name' => 'صندوق المحل']);

    call($owner, 'POST', '/api/v1/cash-accounts', form('1101', ['name' => 'صندوق ثان']))
        ->assertStatus(422)->assertJsonPath('code', 'cash_ledger_taken')->assertJsonStructure(['errors' => ['account_id']]);
    // Moving another box onto it is the same.
    call($owner, 'PUT', "/api/v1/cash-accounts/{$other}", form('1101', ['name' => 'صندوق المحل']))
        ->assertStatus(422)->assertJsonPath('code', 'cash_ledger_taken');
    // Its own ledger is no other box's.
    call($owner, 'PUT', "/api/v1/cash-accounts/{$box}", form('1101', ['name' => 'الصندوق']))->assertOk()->assertJsonPath('data.name', 'الصندوق');
    expect(CashAccount::query()->orderBy('id')->pluck('account_id')->all())->toBe([Books::acc('1101')->id, Books::acc('1108')->id]);
});

it('Given a bank with a posted voucher, when its currency is changed, then it is refused with validation_failed; when it is deleted, then it is refused with has_history', function () {
    $owner = company();
    $bank = saved($owner, '1111', ['type' => 'bank', 'name' => 'بنك فلسطين']);
    // The voucher of PK-08 books a line on the bank's ledger; a posted manual entry stands in for it.
    book('1111', '100', '0');

    call($owner, 'PUT', "/api/v1/cash-accounts/{$bank}", form('1111', ['type' => 'bank', 'name' => 'بنك فلسطين', 'currency_id' => Books::cur('ILS')->id]))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['currency_id']]);
    call($owner, 'DELETE', "/api/v1/cash-accounts/{$bank}")->assertStatus(409)->assertJsonPath('code', 'has_history');

    expect(CashAccount::query()->whereKey($bank)->value('currency_id'))->toBe(Books::cur('USD')->id);
});

it('Given a cash box with a posted receipt of 500.00 and a payment of 120.00, when the list opens, then its balance reads 380.00 from the API', function () {
    $owner = company();
    saved($owner, '1101');
    book('1101', '500', '0');
    book('1101', '0', '120', '2026-03-12');

    $list = call($owner, 'GET', '/api/v1/cash-accounts', ['include' => 'balance'])->assertOk();

    expect(row($list, 'الصندوق الرئيسي'))->toMatchArray(['balance' => '380.0000', 'in_use' => true,
        'currency' => ['id' => Books::cur('ILS')->id, 'code' => 'ILS', 'decimal_places' => 2]]);
});

it('Given a data-entry user, when they open /cash-accounts, then the 403 page shows (refused), while the cash-box picker of S3-13 still lists the boxes', function () {
    $owner = company();
    $box = saved($owner, '1101');
    $clerk = User::factory()->role('data_entry')->create();

    // The picker reads the boxes, never their balance; the screen's writes are refused.
    $list = call($clerk, 'GET', '/api/v1/cash-accounts', ['include' => 'balance'])->assertOk();
    expect(array_column((array) $list->json('data'), 'id'))->toBe([$box])
        ->and(row($list, 'الصندوق الرئيسي'))->not->toHaveKey('balance')
        ->and($list->json('meta'))->not->toHaveKey('stats');
    call($clerk, 'POST', '/api/v1/cash-accounts', form('1108', ['name' => 'صندوق المحل']))->assertForbidden()->assertJsonPath('code', 'forbidden');
    call($clerk, 'PUT', "/api/v1/cash-accounts/{$box}", form('1101'))->assertForbidden();
    call($clerk, 'POST', "/api/v1/cash-accounts/{$box}/deactivate")->assertForbidden();
    call($clerk, 'DELETE', "/api/v1/cash-accounts/{$box}")->assertForbidden();
});

// The step's own cases.

it('V-19 refuses a cheque account and a control account as ledger', function () {
    $owner = company();
    $ils = Books::cur('ILS')->id;
    // Cheques in hand (notes_receivable), limited to ILS so only its role refuses it.
    Books::acc('1103')->forceFill(['currency_id' => $ils])->save();
    call($owner, 'POST', '/api/v1/cash-accounts', form('1103'))->assertStatus(422)->assertJsonPath('code', 'cash_ledger_invalid');
    // The receivables system account, and an account a party names.
    Books::acc('1102')->forceFill(['currency_id' => $ils])->save();
    call($owner, 'POST', '/api/v1/cash-accounts', form('1102'))->assertStatus(422)->assertJsonPath('code', 'cash_ledger_invalid');
    Partner::factory()->create(['code' => 'C-001', 'receivable_account_id' => Books::acc('1108')->id]);
    call($owner, 'POST', '/api/v1/cash-accounts', form('1108'))->assertStatus(422)->assertJsonPath('code', 'cash_ledger_invalid');

    expect(CashAccount::count())->toBe(0);
});

it('refuses a cash box on a ledger whose history goes below zero', function () {
    $owner = company();
    // 1108: 100.00 out on 10/03/2026 and 100.00 in on 12/03/2026; it ends at zero, but 10/03 ended at −100.00.
    book('1108', '0', '100');
    book('1108', '100', '0', '2026-03-12');

    call($owner, 'POST', '/api/v1/cash-accounts', form('1108', ['name' => 'صندوق المحل']))->assertStatus(409)->assertJsonPath('code', 'cash_box_negative');
    expect(CashAccount::count())->toBe(0);
    // A bank may go below zero.
    call($owner, 'POST', '/api/v1/cash-accounts', form('1108', ['type' => 'bank', 'name' => 'بنك المحل']))->assertCreated()
        ->assertJsonPath('data.type', 'bank');
    // A box whose ledger never ended a day below zero is saved; a draft line does not count.
    book('1101', '50', '0');
    book('1101', '0', '50', '2026-03-11');
    book('1101', '0', '999', '2026-03-11', draft: true);
    saved($owner, '1101');
});

it('a cash account with a booked line on its ledger is in use and cannot be deleted', function () {
    $owner = company();
    $used = saved($owner, '1101');
    $unused = saved($owner, '1108', ['name' => 'صندوق المحل']);
    book('1101', '200', '0');
    // A draft's line is no history.
    book('1108', '10', '0', draft: true);

    $list = call($owner, 'GET', '/api/v1/cash-accounts')->assertOk();
    expect(row($list, 'الصندوق الرئيسي')['in_use'])->toBeTrue()
        ->and(row($list, 'صندوق المحل')['in_use'])->toBeFalse();

    call($owner, 'DELETE', "/api/v1/cash-accounts/{$used}")->assertStatus(409)->assertJsonPath('code', 'has_history');
    // Its type and its ledger stay; its name and branch change.
    call($owner, 'PUT', "/api/v1/cash-accounts/{$used}", form('1101', ['type' => 'bank']))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['type']]);
    call($owner, 'PUT', "/api/v1/cash-accounts/{$used}", form('1101', ['account_id' => Books::acc('1108')->id]))->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['account_id']]);
    // A used bank does not become a box either, whatever its ledger holds.
    $bank = saved($owner, '1111', ['type' => 'bank', 'name' => 'بنك فلسطين']);
    book('1111', '0', '10');
    call($owner, 'PUT', "/api/v1/cash-accounts/{$bank}", ['type' => 'cash', 'name' => 'بنك فلسطين'])->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')->assertJsonPath('errors.type.0', __('errors.cash_account_in_use', [], 'ar'));
    call($owner, 'PUT', "/api/v1/cash-accounts/{$used}", ['name' => 'الصندوق'])->assertOk()
        ->assertJsonPath('data.name', 'الصندوق')->assertJsonPath('data.account.code', '1101')->assertJsonPath('data.type', 'cash');

    // The unused one is deleted; its ledger account stays in the chart.
    call($owner, 'DELETE', "/api/v1/cash-accounts/{$unused}")->assertOk();
    expect(CashAccount::query()->orderBy('id')->pluck('id')->all())->toBe([$used, $bank])
        ->and(Account::query()->where('code', '1108')->exists())->toBeTrue();
});

it('moving an unused cash box onto a ledger that went below zero is refused', function () {
    $owner = company();
    $box = saved($owner, '1101');
    // 1108, no cash account's ledger yet, ended 10/03/2026 at −100.00.
    book('1108', '0', '100');

    call($owner, 'PUT', "/api/v1/cash-accounts/{$box}", form('1108'))->assertStatus(409)->assertJsonPath('code', 'cash_box_negative');
    expect(CashAccount::query()->whereKey($box)->value('account_id'))->toBe(Books::acc('1101')->id);
    // A ledger that never went below zero takes it.
    $fresh = Account::create(['parent_id' => Books::acc('11')->id, 'code' => '1109', 'name_ar' => 'صندوق ثالث', 'type' => 'asset',
        'normal_balance' => 'debit', 'level' => 3, 'currency_id' => Books::cur('ILS')->id]);
    call($owner, 'PUT', "/api/v1/cash-accounts/{$box}", form('1101', ['account_id' => $fresh->id]))->assertOk()
        ->assertJsonPath('data.account.code', '1109');
});

it('the bank fields of a cash box are emptied', function () {
    $owner = company();
    $bankFields = ['bank_name' => 'بنك فلسطين', 'bank_branch' => 'رام الله', 'account_number' => '400123', 'iban' => 'PS92PALS000000000400123456702'];

    $box = call($owner, 'POST', '/api/v1/cash-accounts', form('1101', $bankFields))->assertCreated();
    expect($box->json('data'))->toMatchArray(['bank_name' => null, 'bank_branch' => null, 'account_number' => null, 'iban' => null]);

    $bank = call($owner, 'POST', '/api/v1/cash-accounts', form('1108', ['type' => 'bank', 'name' => 'بنك المحل'] + $bankFields))->assertCreated();
    expect($bank->json('data'))->toMatchArray($bankFields);
    // An unused bank turned into a box loses them.
    call($owner, 'PUT', '/api/v1/cash-accounts/'.$bank->json('data.id'), form('1108', ['name' => 'بنك المحل'] + $bankFields))->assertOk()
        ->assertJsonPath('data.type', 'cash')->assertJsonPath('data.bank_name', null)->assertJsonPath('data.iban', null);

    // IBAN: letters and digits, up to 34.
    foreach (['PS92-PALS', str_repeat('A', 35)] as $iban) {
        call($owner, 'POST', '/api/v1/cash-accounts', form('1111', ['type' => 'bank', 'name' => 'بنك', 'iban' => $iban]))
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['iban']]);
    }
    expect(CashAccount::count())->toBe(2);
});

it('the pickers get no balance', function () {
    $owner = company();
    saved($owner, '1101');
    saved($owner, '1111', ['type' => 'bank', 'name' => 'بنك فلسطين']);
    book('1101', '500', '0');
    book('1111', '100', '0');

    $full = call($owner, 'GET', '/api/v1/cash-accounts', ['include' => 'balance'])->assertOk();
    expect(array_column((array) $full->json('data'), 'name'))->toBe(['الصندوق الرئيسي', 'بنك فلسطين'])
        ->and(row($full, 'بنك فلسطين')['balance'])->toBe('100.0000')
        ->and($full->json('meta.currency_code'))->toBe('ILS')
        ->and($full->json('meta.stats'))->toBe(['cash_total' => figure('500.0000'), 'bank_total' => figure('370.0000'),
            // Cheques in hand: 1103's base balance; a manual entry cannot reach it (V-13), so it is zero until PK-08.
            'cheques_in_hand_total' => figure('0.0000')]);
    // Without include, no balance for anyone.
    expect(row(call($owner, 'GET', '/api/v1/cash-accounts')->assertOk(), 'بنك فلسطين'))->not->toHaveKey('balance');

    // Each picker ability reads the list, none the balance, the strip or the order by balance (boxes first instead).
    $bigBank = saved($owner, '1108', ['type' => 'bank', 'name' => 'بنك المحل']);
    book('1108', '9000', '0');
    $clerk = User::factory()->role('data_entry')->create();
    expect(array_column((array) call($clerk, 'GET', '/api/v1/cash-accounts', ['sort' => '-balance'])->assertOk()->json('data'), 'name'))
        ->toBe(['الصندوق الرئيسي', 'بنك المحل', 'بنك فلسطين'])
        ->and(array_column((array) call($owner, 'GET', '/api/v1/cash-accounts', ['sort' => '-balance'])->assertOk()->json('data'), 'id')[0])->toBe($bigBank);

    foreach (['data_entry', 'viewer'] as $role) {
        $picker = call(User::factory()->role($role)->create(), 'GET', '/api/v1/cash-accounts', ['include' => 'balance'])->assertOk();
        expect($picker->json('data'))->toHaveCount(3)
            ->and(array_filter((array) $picker->json('data'), fn (array $row) => array_key_exists('balance', $row)))->toBe([])
            ->and($picker->json('meta'))->not->toHaveKey('stats');
    }
});

it('lists, filters, searches and sorts the cash accounts', function () {
    $owner = company();
    $box = saved($owner, '1101');
    $shop = saved($owner, '1108', ['name' => 'أ صندوق المحل']);
    $bank = saved($owner, '1111', ['type' => 'bank', 'name' => 'بنك فلسطين', 'bank_name' => 'بنك فلسطين', 'account_number' => '778899']);
    book('1108', '900', '0');
    call($owner, 'POST', "/api/v1/cash-accounts/{$box}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    $ids = fn (array $query) => array_column((array) call($owner, 'GET', '/api/v1/cash-accounts', $query)->assertOk()->json('data'), 'id');

    // Boxes first, then by name.
    expect($ids([]))->toBe([$shop, $box, $bank])
        ->and($ids(['filter' => ['type' => 'bank']]))->toBe([$bank])
        ->and($ids(['filter' => ['currency_id' => Books::cur('USD')->id]]))->toBe([$bank])
        ->and($ids(['filter' => ['is_active' => '1']]))->toBe([$shop, $bank])
        ->and($ids(['search' => '7788']))->toBe([$bank])
        ->and($ids(['sort' => 'name']))->toBe([$shop, $box, $bank])
        ->and($ids(['sort' => '-balance', 'include' => 'balance']))->toBe([$shop, $box, $bank]);
    call($owner, 'GET', '/api/v1/cash-accounts', ['sort' => 'iban'])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    $row = row(call($owner, 'GET', '/api/v1/cash-accounts')->assertOk(), 'بنك فلسطين');
    expect($row)->toMatchArray(['id' => $bank, 'type' => 'bank', 'branch' => null, 'account' => ['id' => Books::acc('1111')->id, 'code' => '1111', 'name_ar' => 'بنك فلسطين'],
        'account_number' => '778899', 'is_active' => true, 'in_use' => false]);
});

it('switches a cash account off and on and audits each write by its name', function () {
    $owner = company();
    $id = saved($owner, '1101');

    call($owner, 'POST', "/api/v1/cash-accounts/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    call($owner, 'POST', "/api/v1/cash-accounts/{$id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
    call($owner, 'DELETE', "/api/v1/cash-accounts/{$id}")->assertOk();

    expect(AuditLog::query()->where('auditable_type', 'cash_accounts')->where('auditable_id', $id)->orderBy('id')->pluck('event')->all())
        ->toBe(['created', 'updated', 'updated', 'deleted'])
        ->and(AuditLogQuery::LABELS['cash_accounts'])->toBe([CashAccount::class, ['name']]);
    $kept = saved($owner, '1108', ['name' => 'صندوق المحل']);
    $logged = call($owner, 'GET', '/api/v1/audit-logs', ['filter' => ['date_from' => now()->subDay()->toDateString(), 'date_to' => now()->addDay()->toDateString(),
        'auditable_type' => 'cash_accounts', 'auditable_id' => $kept]])->assertOk();
    expect(array_unique(array_column((array) $logged->json('data'), 'label')))->toBe(['صندوق المحل']);
});

it('every cash account write takes the company row FOR UPDATE first', function () {
    company();
    $service = app(CashAccountService::class);
    $box = $service->create(form('1101'));
    $writes = [
        'create' => fn () => $service->create(form('1108', ['name' => 'صندوق المحل'])),
        'update' => fn () => $service->update($box, ['name' => 'الصندوق']),
        'deactivate' => fn () => $service->deactivate($box),
        'activate' => fn () => $service->activate($box),
        'delete' => fn () => $service->delete($box),
    ];
    foreach ($writes as $write => $fn) {
        $locks = Locks::during($fn);
        expect($locks[0] ?? '')->toStartWith('select `id` from `tenants`', $write)->toEndWith('for update')
            ->and($locks[1] ?? '')->toEndWith('for update');
    }
});

it('another company\'s cash account answers 404', function () {
    company();
    $theirs = CashAccount::factory()->create()->id;
    $theirLedger = Books::acc('1108')->id;
    $other = company('owner@other.test');

    foreach ([['PUT', '', form('1101')], ['POST', '/deactivate', []], ['POST', '/activate', []], ['DELETE', '', []]] as [$method, $suffix, $body]) {
        call($other, $method, "/api/v1/cash-accounts/{$theirs}{$suffix}", $body)->assertNotFound();
    }
    // A's ledger is no account of B.
    call($other, 'POST', '/api/v1/cash-accounts', form('1101', ['account_id' => $theirLedger]))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['account_id']]);
    expect(CashAccount::withoutGlobalScopes()->whereKey($theirs)->exists())->toBeTrue();
});
