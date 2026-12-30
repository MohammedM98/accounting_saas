<?php

namespace Tests\Feature\Accounting\Accounts;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Services\AccountService;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;

/*
| Writing the chart of accounts (docs/packages/PK-04.md section 1, PK-04-P3-03): POST and PUT
| /api/v1/accounts, deactivate, activate and DELETE, on accounts.manage. V-01 (a code once in the
| company), V-02 (a parent is a group of the same type, no loop), the Form Request part of V-03 (a
| currency only on asset and liability accounts), the system accounts of screens S2, point 4, and
| R-12 for DELETE. The check of booked lines (V-03's other part, has_postings) is PK-05's.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/** A company registered as S1-02 does it, with the seeded chart; its owner. */
function company(string $email = 'owner@nour.test'): User
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => $email, 'password' => 'nour2026pass']);
    Auth::forgetGuards(); // registration signs its owner in

    return $owner;
}

/** @param  callable(): mixed  $fn */
function inCo(User $user, callable $fn): mixed
{
    return app(TenantContext::class)->run((int) $user->tenant_id, $fn);
}

function staff(User $owner, string $role): User
{
    return inCo($owner, fn () => User::factory()->role($role)->create(['email' => "{$role}.{$owner->tenant_id}@nour.test"]));
}

function acc(User $owner, string $code): Account
{
    return inCo($owner, fn () => Account::query()->where('code', $code)->sole());
}

function usd(User $owner): int
{
    return inCo($owner, fn () => (int) Currency::query()->where('code', 'USD')->value('id'));
}

function auditRows(User $owner): int
{
    return inCo($owner, fn () => AuditLog::query()->count());
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function send(User $user, string $method, string $uri, array $body = []): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs($user, 'web')->json($method, $uri, $body);
}

/**
 * The body of the account form of S2-02.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function form(array $with = []): array
{
    return $with + ['parent_id' => null, 'code' => '6001', 'name_ar' => 'حساب تجربة', 'name_en' => null,
        'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false, 'currency_id' => null];
}

/**
 * @param  TestResponse<Response>  $response
 * @param  list<string>  $fields
 */
function refusedWith(TestResponse $response, string $code, array $fields): void
{
    $response->assertStatus(422)->assertJsonPath('code', $code);
    expect(array_keys((array) $response->json('errors')))->toBe($fields);
}

// The rules of docs/rules.md by name.

it('V-01 refuses a second account with the same code', function () {
    $owner = company();
    $other = company('owner@other.test');

    send($owner, 'POST', '/api/v1/accounts', form(['code' => '1100']))->assertCreated();
    refusedWith(send($owner, 'POST', '/api/v1/accounts', form(['code' => '1100', 'name_ar' => 'حساب آخر'])), 'account_code_taken', ['code']);
    send($other, 'POST', '/api/v1/accounts', form(['code' => '1100']))->assertCreated();

    // Its own code is no clash on edit; another account's is.
    $id = acc($owner, '1100')->id;
    send($owner, 'PUT', "/api/v1/accounts/{$id}", form(['code' => '1100', 'name_ar' => 'اسم جديد']))->assertOk();
    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$id}", form(['code' => '5206'])), 'account_code_taken', ['code']);
    expect(inCo($owner, fn () => Account::query()->where('code', '1100')->count()))->toBe(1);
});

it('V-01 two saves of one code at once: the unique key refuses the second with account_code_taken', function () {
    $owner = company();

    // The Form Request has passed for both; the service meets the unique key.
    $thrown = inCo($owner, function () {
        try {
            app(AccountService::class)->create(form(['code' => '1101']));
        } catch (ApiException $e) {
            return [$e->status, $e->errorCode, array_keys($e->errors)];
        }

        return null;
    });

    expect($thrown)->toBe([422, 'account_code_taken', ['code']]);
});

it('V-02 refuses a parent that is final, of another type, or a child', function () {
    $owner = company();
    $group11 = acc($owner, '11');

    // A final account as parent.
    refusedWith(send($owner, 'POST', '/api/v1/accounts', form(['code' => '1199', 'type' => 'asset', 'parent_id' => acc($owner, '1101')->id])),
        'invalid_parent', ['parent_id']);
    // A revenue group as the parent of an asset account.
    refusedWith(send($owner, 'POST', '/api/v1/accounts', form(['code' => '4199', 'type' => 'asset', 'parent_id' => acc($owner, '41')->id])),
        'invalid_parent', ['parent_id']);
    // The account's own child, and the account itself.
    $body = form(['code' => '11', 'name_ar' => $group11->name_ar, 'type' => 'asset', 'is_group' => true]);
    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$group11->id}", ['parent_id' => acc($owner, '1110')->id] + $body),
        'invalid_parent', ['parent_id']);
    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$group11->id}", ['parent_id' => $group11->id] + $body), 'invalid_parent', ['parent_id']);

    expect(acc($owner, '11')->parent_id)->toBe(acc($owner, '1')->id)
        ->and(inCo($owner, fn () => Account::query()->count()))->toBe(52);
});

it('V-03 keeps type, group flag and currency of an account with postings', function () {
    $owner = Books::company();
    // A booked line on 5201 (ILS) and on 1111 (limited to USD); 5202 has a draft line only.
    Books::posting()->post(Books::draft([Books::line('5201', '100.00'), Books::usd('1111', '10.00', '0', '3.70'), Books::line('1101', '0', '137.00')]));
    Books::draft([Books::line('5202', '50.00'), Books::line('1101', '0', '50.00')]);
    $body = fn (Account $a, array $with = []) => $with + ['parent_id' => $a->parent_id, 'code' => $a->code, 'name_ar' => $a->name_ar,
        'name_en' => $a->name_en, 'type' => $a->type->value, 'normal_balance' => $a->normal_balance->value, 'is_group' => $a->is_group,
        'currency_id' => $a->currency_id];
    [$salaries, $bank] = [Books::acc('5201'), Books::acc('1111')];
    $audit = auditRows($owner);

    foreach ([['normal_balance' => 'credit'], ['is_group' => true], ['type' => 'asset', 'parent_id' => Books::acc('11')->id]] as $change) {
        send($owner, 'PUT', "/api/v1/accounts/{$salaries->id}", $body($salaries, $change))->assertStatus(409)
            ->assertJsonPath('code', 'account_has_postings');
    }
    foreach ([null, Books::cur('JOD')->id] as $currency) {
        send($owner, 'PUT', "/api/v1/accounts/{$bank->id}", $body($bank, ['currency_id' => $currency]))->assertStatus(409)
            ->assertJsonPath('code', 'account_has_postings');
    }
    expect(auditRows($owner))->toBe($audit)
        ->and(Books::acc('5201')->only(['type', 'normal_balance', 'is_group', 'currency_id', 'parent_id']))
        ->toBe($salaries->only(['type', 'normal_balance', 'is_group', 'currency_id', 'parent_id']));

    // Its name still changes, and the answer says it has postings; a draft line alone books nothing.
    send($owner, 'PUT', "/api/v1/accounts/{$salaries->id}", $body($salaries, ['name_ar' => 'رواتب الموظفين']))->assertOk()
        ->assertJsonPath('data.name_ar', 'رواتب الموظفين')->assertJsonPath('data.has_postings', true);
    $rent = Books::acc('5202');
    send($owner, 'PUT', "/api/v1/accounts/{$rent->id}", $body($rent, ['normal_balance' => 'credit']))->assertOk()
        ->assertJsonPath('data.normal_balance', 'credit')->assertJsonPath('data.has_postings', false);
    send($owner, 'GET', "/api/v1/accounts/{$salaries->id}")->assertOk()->assertJsonPath('data.has_postings', true);

    // Only an asset or liability account is limited to one currency.
    refusedWith(send($owner, 'POST', '/api/v1/accounts', form(['code' => '4203', 'type' => 'revenue', 'normal_balance' => 'credit',
        'parent_id' => Books::acc('42')->id, 'currency_id' => Books::cur('USD')->id])), 'account_currency_not_allowed', ['currency_id']);
});

it('V-17 V-19 refuses the currency change of a cash ledger and the type change of a control account', function () {
    $owner = Books::company();
    // 1108 "صندوق المحل" limited to ILS is a cash box's ledger (V-19); 1106 is customer C-001's receivable account (V-17).
    $shop = Account::create(['parent_id' => Books::acc('11')->id, 'code' => '1108', 'name_ar' => 'صندوق المحل', 'type' => 'asset',
        'normal_balance' => 'debit', 'level' => 3, 'currency_id' => Books::cur('ILS')->id]);
    CashAccount::factory()->create(['name' => 'صندوق المحل', 'account_id' => $shop->id]);
    $advances = Books::acc('1106');
    Partner::factory()->customer()->create(['code' => 'C-001', 'receivable_account_id' => $advances->id]);
    $body = fn (Account $a, array $with = []) => $with + ['parent_id' => $a->parent_id, 'code' => $a->code, 'name_ar' => $a->name_ar,
        'name_en' => $a->name_en, 'type' => $a->type->value, 'normal_balance' => $a->normal_balance->value, 'is_group' => $a->is_group,
        'currency_id' => $a->currency_id];
    $audit = auditRows($owner);

    foreach ([Books::cur('USD')->id, null] as $currency) {
        refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$shop->id}", $body($shop, ['currency_id' => $currency])), 'validation_failed', ['currency_id']);
    }
    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$advances->id}", $body($advances, ['type' => 'liability', 'normal_balance' => 'credit',
        'parent_id' => Books::acc('21')->id])), 'validation_failed', ['type']);
    // Nor does either become a liability ledger or a group: V-19 and V-17 want a final account of its type.
    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$shop->id}", $body($shop, ['type' => 'liability', 'normal_balance' => 'credit',
        'parent_id' => Books::acc('21')->id])), 'validation_failed', ['type']);
    foreach ([$shop, $advances] as $account) {
        refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$account->id}", $body($account, ['is_group' => true])), 'validation_failed', ['is_group']);
    }
    expect(auditRows($owner))->toBe($audit)
        ->and(Books::acc('1108')->currency_id)->toBe(Books::cur('ILS')->id)
        ->and(Books::acc('1106')->type->value)->toBe('asset')
        ->and(Books::acc('1108')->type->value)->toBe('asset')
        ->and([Books::acc('1106')->is_group, Books::acc('1108')->is_group])->toBe([false, false]);

    // Their names still change; a ledger of a cash account is no control account.
    send($owner, 'PUT', "/api/v1/accounts/{$shop->id}", $body($shop, ['name_ar' => 'صندوق المحل الجديد']))->assertOk()
        ->assertJsonPath('data.name_ar', 'صندوق المحل الجديد')->assertJsonPath('data.is_control', false);
    send($owner, 'PUT', "/api/v1/accounts/{$advances->id}", $body($advances, ['name_ar' => 'ذمم العميل']))->assertOk()
        ->assertJsonPath('data.is_control', true);

    // An account with a booked line is refused first with PK-05's account_has_postings (V-03).
    Books::posting()->post(Books::draft([Books::line('1108', '100.00'), Books::line('3101', '0', '100.00')]));
    send($owner, 'PUT', "/api/v1/accounts/{$shop->id}", $body(Books::acc('1108'), ['currency_id' => Books::cur('USD')->id]))->assertStatus(409)
        ->assertJsonPath('code', 'account_has_postings');
});

it('a tree deeper than level 255 is refused with invalid_parent, not a 500', function () {
    $owner = company();
    $group11 = acc($owner, '11');
    inCo($owner, fn () => Account::query()->whereKey($group11->id)->update(['level' => 255]));

    // A child under a group at the last level the column holds (finding 8 of the audit).
    refusedWith(send($owner, 'POST', '/api/v1/accounts', form(['code' => '1199', 'type' => 'asset', 'parent_id' => $group11->id])),
        'invalid_parent', ['parent_id']);

    // A move whose subtree would pass it.
    inCo($owner, fn () => Account::query()->whereKey($group11->id)->update(['level' => 254]));
    $top = send($owner, 'POST', '/api/v1/accounts', form(['code' => '7', 'type' => 'asset', 'is_group' => true]))->assertCreated()->json('data.id');
    $leaf = send($owner, 'POST', '/api/v1/accounts', form(['code' => '7001', 'type' => 'asset', 'parent_id' => $top]))->assertCreated()->json('data.id');
    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$top}", form(['code' => '7', 'type' => 'asset', 'is_group' => true, 'parent_id' => $group11->id])),
        'invalid_parent', ['parent_id']);

    expect(inCo($owner, fn () => Account::query()->whereKey([$top, $leaf])->orderBy('id')->pluck('level', 'id')->all()))->toBe([$top => 1, $leaf => 2])
        ->and(acc($owner, '7')->parent_id)->toBeNull();
});

it('refuses a revenue account limited to USD', function () {
    $owner = company();

    foreach (['equity', 'revenue', 'expense'] as $type) {
        refusedWith(send($owner, 'POST', '/api/v1/accounts', form(['code' => "9{$type}", 'type' => $type, 'currency_id' => usd($owner)])),
            'account_currency_not_allowed', ['currency_id']);
    }
    foreach (['asset' => 'debit', 'liability' => 'credit'] as $type => $side) {
        send($owner, 'POST', '/api/v1/accounts', form(['code' => "9{$type}", 'type' => $type, 'normal_balance' => $side, 'currency_id' => usd($owner)]))
            ->assertCreated()->assertJsonPath('data.currency.code', 'USD');
    }
});

it('refuses a type change that leaves a currency on an equity, revenue or expense account', function () {
    $owner = company();
    $id = send($owner, 'POST', '/api/v1/accounts', form(['code' => '1150', 'type' => 'asset', 'currency_id' => usd($owner)]))->assertCreated()->json('data.id');
    $body = ['code' => '1150', 'name_ar' => 'حساب تجربة', 'type' => 'revenue', 'normal_balance' => 'credit', 'parent_id' => null];

    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$id}", $body), 'account_currency_not_allowed', ['currency_id']);
    send($owner, 'PUT', "/api/v1/accounts/{$id}", $body + ['currency_id' => null])->assertOk()->assertJsonPath('data.currency', null);
});

it('limits a new account to an active currency only, and keeps a switched-off one already set', function () {
    $owner = company();
    $id = send($owner, 'POST', '/api/v1/accounts', form(['code' => '1150', 'type' => 'asset', 'currency_id' => usd($owner)]))->assertCreated()->json('data.id');
    inCo($owner, fn () => Currency::query()->where('code', 'USD')->update(['is_active' => false]));

    refusedWith(send($owner, 'POST', '/api/v1/accounts', form(['code' => '1151', 'type' => 'asset', 'currency_id' => usd($owner)])), 'validation_failed', ['currency_id']);
    send($owner, 'PUT', "/api/v1/accounts/{$id}", form(['code' => '1150', 'name_ar' => 'اسم جديد', 'type' => 'asset', 'currency_id' => usd($owner)]))
        ->assertOk()->assertJsonPath('data.currency.code', 'USD');
});

it('moving a group moves the levels of its subtree', function () {
    $owner = company();
    $banks = acc($owner, '1110');
    $bank = send($owner, 'POST', '/api/v1/accounts', form(['code' => '1111', 'name_ar' => 'بنك فلسطين', 'type' => 'asset', 'parent_id' => $banks->id]))
        ->assertCreated()->json('data.id');
    $branch = send($owner, 'POST', '/api/v1/accounts', form(['code' => '1111A', 'type' => 'asset', 'is_group' => true, 'parent_id' => $banks->id]))->json('data.id');
    send($owner, 'POST', '/api/v1/accounts', form(['code' => '1111A1', 'type' => 'asset', 'parent_id' => $branch]))->assertCreated()->assertJsonPath('data.level', 5);
    $before = auditRows($owner);

    // Under 2 (a liability group) is refused; to the top of the asset type it moves with its subtree.
    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$banks->id}", form(['code' => '1110', 'name_ar' => $banks->name_ar, 'type' => 'asset',
        'is_group' => true, 'parent_id' => acc($owner, '2')->id])), 'invalid_parent', ['parent_id']);
    send($owner, 'PUT', "/api/v1/accounts/{$banks->id}", form(['code' => '1110', 'name_ar' => $banks->name_ar, 'name_en' => $banks->name_en,
        'type' => 'asset', 'is_group' => true]))->assertOk()->assertJsonPath('data.level', 1)->assertJsonPath('data.parent', null);

    expect(inCo($owner, fn () => Account::query()->whereIn('code', ['1110', '1111', '1111A', '1111A1'])->orderBy('code')->pluck('level', 'code')->all()))
        ->toBe(['1110' => 1, '1111' => 2, '1111A' => 2, '1111A1' => 3])
        ->and(acc($owner, '1111')->id)->toBe($bank);

    // One audit row: the moved account's, with its parent and level before and after (decision 83).
    $row = inCo($owner, fn () => AuditLog::query()->latest('id')->first());
    expect(auditRows($owner))->toBe($before + 1)
        ->and([$row->event, $row->auditable_id, $row->old_values, $row->new_values])
        ->toBe(['updated', $banks->id, ['level' => 3, 'parent_id' => acc($owner, '11')->id], ['level' => 1, 'parent_id' => null]]);
});

// Section 2's examples of the account writes.

it('Given account 1101 exists, when the accountant saves a second account 1101, then it is refused with account_code_taken on code, and account 1101 of another company does not matter', function () {
    $owner = company();
    company('owner@other.test');
    $accountant = staff($owner, 'accountant');

    refusedWith(send($accountant, 'POST', '/api/v1/accounts', form(['code' => '1101', 'type' => 'asset', 'parent_id' => acc($owner, '11')->id])),
        'account_code_taken', ['code']);
    send($accountant, 'POST', '/api/v1/accounts', form(['code' => '1108', 'type' => 'asset', 'parent_id' => acc($owner, '11')->id]))->assertCreated();
});

it('Given the revenue group 41, when an asset account is saved under it, then it is refused with invalid_parent; given the seeded group 1110 under 11, when 11 is given 1110 as its parent, then it is refused with invalid_parent (a loop)', function () {
    $owner = company();
    $group11 = acc($owner, '11');

    refusedWith(send($owner, 'POST', '/api/v1/accounts', form(['code' => '4103', 'type' => 'asset', 'parent_id' => acc($owner, '41')->id])),
        'invalid_parent', ['parent_id']);
    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$group11->id}", form(['code' => '11', 'name_ar' => $group11->name_ar, 'type' => 'asset',
        'is_group' => true, 'parent_id' => acc($owner, '1110')->id])), 'invalid_parent', ['parent_id']);
});

it('Given a new revenue account 4203 limited to USD, when it is saved, then it is refused with account_currency_not_allowed', function () {
    $owner = company();

    refusedWith(send($owner, 'POST', '/api/v1/accounts', form(['code' => '4203', 'name_ar' => 'إيرادات بالدولار', 'type' => 'revenue',
        'normal_balance' => 'credit', 'parent_id' => acc($owner, '42')->id, 'currency_id' => usd($owner)])), 'account_currency_not_allowed', ['currency_id']);
    expect(inCo($owner, fn () => Account::query()->where('code', '4203')->exists()))->toBeFalse();
});

it('Given the seeded group 1110 "البنوك" under 11, when final account 1111 "بنك فلسطين" is saved under it, then 1111 has level 4 and 1110 has level 3; when 1110 is moved to the top level, then 1111 has level 2', function () {
    $owner = company();
    $banks = acc($owner, '1110');

    send($owner, 'POST', '/api/v1/accounts', form(['code' => '1111', 'name_ar' => 'بنك فلسطين', 'type' => 'asset', 'parent_id' => $banks->id,
        'currency_id' => usd($owner)]))->assertCreated()->assertJsonPath('data.level', 4)
        ->assertJsonPath('data.parent', ['id' => $banks->id, 'code' => '1110', 'name_ar' => 'البنوك']);
    expect(acc($owner, '1110')->level)->toBe(3);

    send($owner, 'PUT', "/api/v1/accounts/{$banks->id}", form(['code' => '1110', 'name_ar' => 'البنوك', 'type' => 'asset', 'is_group' => true]))->assertOk();
    expect(acc($owner, '1110')->level)->toBe(1)->and(acc($owner, '1111')->level)->toBe(2);
});

it('Given the system account 1102, when it is switched off or deleted, then both are refused with validation_failed; given 5206 that nothing points at, when it is deleted, then it is gone; given group 52, when it is deleted, then it is refused with has_history', function () {
    $owner = company();
    $receivables = acc($owner, '1102');

    refusedWith(send($owner, 'POST', "/api/v1/accounts/{$receivables->id}/deactivate"), 'validation_failed', ['system_key']);
    refusedWith(send($owner, 'DELETE', "/api/v1/accounts/{$receivables->id}"), 'validation_failed', ['system_key']);
    expect(acc($owner, '1102')->is_active)->toBeTrue();

    send($owner, 'DELETE', '/api/v1/accounts/'.acc($owner, '5206')->id)->assertOk()->assertExactJson(['data' => ['deleted' => true]]);
    expect(inCo($owner, fn () => Account::query()->where('code', '5206')->exists()))->toBeFalse();

    send($owner, 'DELETE', '/api/v1/accounts/'.acc($owner, '52')->id)->assertStatus(409)->assertJsonPath('code', 'has_history');
    expect(inCo($owner, fn () => Account::query()->where('code', '52')->exists()))->toBeTrue();
});

// The rest of the contract.

it('a system account keeps its type, normal balance and group flag, and may be renamed', function () {
    $owner = company();
    $receivables = acc($owner, '1102');
    $body = form(['code' => '1102', 'name_ar' => 'ذمم العملاء المحلية', 'type' => 'asset', 'parent_id' => acc($owner, '11')->id]);

    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$receivables->id}", ['normal_balance' => 'credit'] + $body), 'validation_failed', ['normal_balance']);
    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$receivables->id}", ['is_group' => true] + $body), 'validation_failed', ['is_group']);
    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$receivables->id}", ['type' => 'liability', 'parent_id' => null] + $body), 'validation_failed', ['type']);

    send($owner, 'PUT', "/api/v1/accounts/{$receivables->id}", $body)->assertOk()
        ->assertJsonPath('data.name_ar', 'ذمم العملاء المحلية')->assertJsonPath('data.system_key', 'receivables');
});

it('refuses switching off the group flag or changing the type of an account with children', function () {
    $owner = company();
    $group = send($owner, 'POST', '/api/v1/accounts', form(['code' => '6', 'name_ar' => 'حسابات نظامية', 'is_group' => true]))->json('data.id');
    send($owner, 'POST', '/api/v1/accounts', form(['code' => '601', 'parent_id' => $group]))->assertCreated();

    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$group}", form(['code' => '6', 'is_group' => false])), 'validation_failed', ['is_group']);
    refusedWith(send($owner, 'PUT', "/api/v1/accounts/{$group}", form(['code' => '6', 'is_group' => true, 'type' => 'revenue',
        'normal_balance' => 'credit'])), 'validation_failed', ['type']);

    // Without children both change.
    $empty = send($owner, 'POST', '/api/v1/accounts', form(['code' => '7', 'is_group' => true]))->json('data.id');
    send($owner, 'PUT', "/api/v1/accounts/{$empty}", form(['code' => '7', 'type' => 'revenue', 'normal_balance' => 'credit']))
        ->assertOk()->assertJsonPath('data.type', 'revenue')->assertJsonPath('data.is_group', false);
});

it('switches an account off and on, and a second call writes nothing', function () {
    $owner = company();
    $id = acc($owner, '5206')->id;
    $before = auditRows($owner);

    send($owner, 'POST', "/api/v1/accounts/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    send($owner, 'POST', "/api/v1/accounts/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    expect(auditRows($owner))->toBe($before + 1);

    send($owner, 'POST', "/api/v1/accounts/{$id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
    send($owner, 'POST', "/api/v1/accounts/{$id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
    expect(auditRows($owner))->toBe($before + 2);
});

it('each write leaves exactly one audit row', function () {
    $owner = company();
    $rows = fn () => auditRows($owner);

    $before = $rows();
    $id = send($owner, 'POST', '/api/v1/accounts', form())->assertCreated()->json('data.id');
    expect($rows())->toBe($before + 1);
    send($owner, 'PUT', "/api/v1/accounts/{$id}", form(['name_ar' => 'اسم آخر']))->assertOk();
    expect($rows())->toBe($before + 2);
    send($owner, 'POST', "/api/v1/accounts/{$id}/deactivate")->assertOk();
    expect($rows())->toBe($before + 3);
    send($owner, 'POST', "/api/v1/accounts/{$id}/activate")->assertOk();
    expect($rows())->toBe($before + 4);
    send($owner, 'DELETE', "/api/v1/accounts/{$id}")->assertOk();
    expect($rows())->toBe($before + 5)
        ->and(inCo($owner, fn () => AuditLog::query()->where('auditable_type', 'accounts')->where('auditable_id', $id)->pluck('event')->all()))
        ->toBe(['created', 'updated', 'updated', 'updated', 'deleted']);
});

it('answers 201 with the account as GET /api/v1/accounts/{id} gives it, and sets the level from the parent', function () {
    $owner = company();
    $parent = acc($owner, '52');

    $response = send($owner, 'POST', '/api/v1/accounts', form(['code' => '5209', 'name_ar' => 'الضيافة', 'name_en' => 'Hospitality',
        'parent_id' => $parent->id]))->assertCreated();

    expect($response->json('data'))->toBe(send($owner, 'GET', '/api/v1/accounts/'.$response->json('data.id'))->assertOk()->json('data'))
        ->and($response->json('data'))->toMatchArray(['code' => '5209', 'level' => 3, 'is_group' => false, 'is_active' => true,
            'system_key' => null, 'currency' => null, 'children_count' => 0, 'parent' => ['id' => $parent->id, 'code' => '52', 'name_ar' => $parent->name_ar]]);
});

it('validates the form and ignores system_key, level, is_active and tenant_id (SB-04)', function () {
    $owner = company();
    $other = company('owner@other.test');

    refusedWith(send($owner, 'POST', '/api/v1/accounts', []), 'validation_failed', ['code', 'name_ar', 'type', 'normal_balance']);
    refusedWith(send($owner, 'POST', '/api/v1/accounts', form(['code' => str_repeat('1', 21), 'type' => 'other', 'normal_balance' => 'up',
        'is_group' => 'yes'])), 'validation_failed', ['code', 'type', 'normal_balance', 'is_group']);
    // A parent or currency of another company does not exist here (R-08).
    refusedWith(send($owner, 'POST', '/api/v1/accounts', form(['type' => 'asset', 'parent_id' => acc($other, '11')->id])), 'validation_failed', ['parent_id']);
    refusedWith(send($owner, 'POST', '/api/v1/accounts', form(['type' => 'asset', 'currency_id' => usd($other)])), 'validation_failed', ['currency_id']);

    $data = send($owner, 'POST', '/api/v1/accounts', form(['system_key' => 'rounding', 'level' => 9, 'is_active' => false,
        'tenant_id' => $other->tenant_id]))->assertCreated()->json('data');
    expect([$data['system_key'], $data['level'], $data['is_active']])->toBe([null, 1, true])
        ->and(inCo($owner, fn () => Account::query()->whereKey($data['id'])->exists()))->toBeTrue();
});

it('another company\'s account answers 404 on every write', function () {
    $owner = company();
    $other = company('owner@other.test');
    $id = acc($other, '5206')->id;

    send($owner, 'PUT', "/api/v1/accounts/{$id}", form(['code' => '5206']))->assertNotFound();
    send($owner, 'POST', "/api/v1/accounts/{$id}/deactivate")->assertNotFound();
    send($owner, 'POST', "/api/v1/accounts/{$id}/activate")->assertNotFound();
    send($owner, 'DELETE', "/api/v1/accounts/{$id}")->assertNotFound();
    expect(acc($other, '5206')->only(['name_ar', 'is_active']))->toBe(['name_ar' => 'الصيانة', 'is_active' => true]);
});

it('the writes are the owner\'s and the accountant\'s; data entry, a viewer and the platform owner get 403', function () {
    $owner = company();
    $id = acc($owner, '5206')->id;
    $platform = User::forSignIn()->findOrFail(DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true,
        'name' => 'Owner', 'email' => 'owner@platform.test', 'password' => Hash::make('password')]));

    foreach ([staff($owner, 'data_entry'), staff($owner, 'viewer'), $platform] as $user) {
        send($user, 'POST', '/api/v1/accounts', form())->assertForbidden()->assertJsonPath('code', 'forbidden');
        send($user, 'PUT', "/api/v1/accounts/{$id}", form(['code' => '5206']))->assertForbidden();
        send($user, 'POST', "/api/v1/accounts/{$id}/deactivate")->assertForbidden();
        send($user, 'POST', "/api/v1/accounts/{$id}/activate")->assertForbidden();
        send($user, 'DELETE', "/api/v1/accounts/{$id}")->assertForbidden();
    }
    send(staff($owner, 'accountant'), 'POST', "/api/v1/accounts/{$id}/deactivate")->assertOk();
});
