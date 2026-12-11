<?php

namespace Tests\Feature\Trade\Partners;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\User;
use App\Modules\Core\Queries\AuditLogQuery;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Services\PartnerService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;

/*
| The writes of the parties of S3-01 and S3-02 (docs/packages/PK-06.md section 1, PK-06-P3-03): POST,
| PUT, deactivate, activate and DELETE through PartnerService. V-17: a code unique in the company
| (partner_code_taken), one kind at least (partner_kind_required), a control account that changes
| neither once booked lines name the party under it (partner_has_postings). The company of section 2
| (Books). Until PK-06-P3-06 posting writes no partner_id, so a booked line naming a party is a
| posted line given its partner by raw SQL (book()).
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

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
 * The body of S3-02: customer C-001 with every optional field empty.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function form(array $with = []): array
{
    return $with + ['code' => 'C-001', 'name' => 'شركة النور', 'is_customer' => true, 'is_supplier' => false, 'tax_number' => null,
        'phone' => null, 'email' => null, 'address' => null, 'currency_id' => null, 'receivable_account_id' => null,
        'payable_account_id' => null, 'credit_limit' => null, 'payment_terms_days' => null, 'notes' => null];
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

/**
 * A posted manual entry of 10/03/2026: $account debited $amount against 4202, its line naming $partner
 * (null: no partner). PK-06-P3-06 makes posting write partner_id itself; until then it is set here.
 */
function book(string $account, string $amount, ?Partner $partner = null): JournalLine
{
    $entry = Books::posting()->post(Books::draft([Books::line($account, $amount), Books::line('4202', '0', $amount)]));
    $line = JournalLine::query()->where('journal_entry_id', $entry->id)->where('line_no', 1)->sole();
    if ($partner !== null) {
        DB::table('journal_lines')->where('id', $line->id)->update(['partner_id' => $partner->id]);
    }

    return $line;
}

function partner(string $code): Partner
{
    return Partner::query()->where('code', $code)->sole();
}

it('V-17 keeps codes unique, kinds set and control accounts fixed', function () {
    $owner = Books::company();
    $id = call($owner, 'POST', '/api/v1/partners', form())->assertCreated()->json('data.id');

    // The code is unique in the company, on create and on edit; the party keeps its own code.
    refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['name' => 'آخر'])), 'partner_code_taken', ['code']);
    $other = call($owner, 'POST', '/api/v1/partners', form(['code' => 'C-002']))->assertCreated()->json('data.id');
    refusedOnFields(call($owner, 'PUT', "/api/v1/partners/{$other}", form()), 'partner_code_taken', ['code']);
    call($owner, 'PUT', "/api/v1/partners/{$id}", form(['name' => 'شركة النور الجديدة']))->assertOk()->assertJsonPath('data.code', 'C-001');

    // One kind at least, on is_customer; a kind is a boolean.
    refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['code' => 'X-1', 'is_customer' => false])), 'partner_kind_required', ['is_customer']);
    refusedOnFields(call($owner, 'PUT', "/api/v1/partners/{$id}", form(['is_customer' => false])), 'partner_kind_required', ['is_customer']);
    refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['code' => 'X-1', 'is_customer' => 'yes'])), 'validation_failed', ['is_customer']);

    // Once a booked line names the party on 1102, the account stays; a party with none may change it.
    call($owner, 'PUT', "/api/v1/partners/{$other}", form(['code' => 'C-002', 'receivable_account_id' => Books::acc('1106')->id]))
        ->assertOk()->assertJsonPath('data.receivable_account.code', '1106');
    book('1102', '1000', partner('C-001'));
    call($owner, 'PUT', "/api/v1/partners/{$id}", form(['receivable_account_id' => Books::acc('1106')->id]))
        ->assertStatus(409)->assertJsonPath('code', 'partner_has_postings');
    expect(partner('C-001')->receivable_account_id)->toBe(Books::acc('1102')->id);
    // Every other field still changes, and the empty account read as receivables is no change.
    call($owner, 'PUT', "/api/v1/partners/{$id}", form(['phone' => '0599123456', 'credit_limit' => '800']))->assertOk()
        ->assertJsonPath('data.phone', '0599123456')->assertJsonPath('data.credit_limit', '800.0000')
        ->assertJsonPath('data.receivable_account.code', '1102');

    // Two companies may hold one code.
    $b = Books::company('owner@other.test');
    call($b, 'POST', '/api/v1/partners', form())->assertCreated();
});

// The acceptance examples of S3-02 part 8 by name.

it('Given a party with the code C-001, when a second C-001 is saved, then it is refused with partner_code_taken beside the code', function () {
    $owner = Books::company();
    call($owner, 'POST', '/api/v1/partners', form())->assertCreated();

    refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['is_customer' => false, 'is_supplier' => true])), 'partner_code_taken', ['code']);
    expect(Partner::query()->count())->toBe(1);
});

it('Given both kinds switched off, when the form is saved, then it is refused with partner_kind_required beside "عميل"', function () {
    $owner = Books::company();

    refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['is_customer' => false, 'is_supplier' => false])), 'partner_kind_required', ['is_customer']);
    expect(Partner::query()->count())->toBe(0);
});

it('Given a customer with an approved invoice, when the form opens, then the receivable account is disabled, and a PUT with another receivable_account_id is refused with partner_has_postings', function () {
    $owner = Books::company();
    $id = call($owner, 'POST', '/api/v1/partners', form())->assertCreated()->assertJsonPath('data.has_postings', false)->json('data.id');
    // The invoice of PK-07 books a line on the party's receivable account naming it; a manual one stands in for it here.
    book('1102', '1000', partner('C-001'));

    call($owner, 'PUT', "/api/v1/partners/{$id}", form(['name' => 'شركة النور']))->assertOk()->assertJsonPath('data.has_postings', true);
    call($owner, 'PUT', "/api/v1/partners/{$id}", form(['receivable_account_id' => Books::acc('1106')->id]))
        ->assertStatus(409)->assertJsonPath('code', 'partner_has_postings');
    expect(partner('C-001')->receivable_account_id)->toBe(Books::acc('1102')->id);
});

it('Given a new customer saved with an empty receivable account, when it is opened again, then its receivable account is the receivables system account', function () {
    $owner = Books::company();
    $saved = call($owner, 'POST', '/api/v1/partners', form())->assertCreated();

    $receivables = Account::query()->where('system_key', 'receivables')->sole();
    expect($saved->json('data.receivable_account'))->toBe(['id' => $receivables->id, 'code' => '1102', 'name_ar' => $receivables->name_ar])
        ->and(partner('C-001')->receivable_account_id)->toBe($receivables->id);
});

it('Given the form was opened from the partner picker of S3-06, when the new customer is saved, then S3-06 shows again with that customer chosen', function () {
    $owner = Books::company();

    // The screen returns to its returnTo route (PK-06-P4-02); the API answers 201 with the party the picker takes.
    $saved = call($owner, 'POST', '/api/v1/partners', form())->assertCreated();
    expect($saved->json('data.id'))->toBe(partner('C-001')->id)
        ->and($saved->json('data.code'))->toBe('C-001')->and($saved->json('data.name'))->toBe('شركة النور')
        ->and($saved->json('data.is_active'))->toBeTrue();
});

it('fills an empty control account with the system account', function () {
    $owner = Books::company();

    $both = call($owner, 'POST', '/api/v1/partners', form(['code' => 'B-001', 'is_supplier' => true]))->assertCreated();
    expect($both->json('data.receivable_account.code'))->toBe('1102')->and($both->json('data.payable_account.code'))->toBe('2101');
    $supplier = call($owner, 'POST', '/api/v1/partners', form(['code' => 'S-001', 'is_customer' => false, 'is_supplier' => true]))->assertCreated();
    expect($supplier->json('data.receivable_account'))->toBeNull()->and($supplier->json('data.payable_account.code'))->toBe('2101');

    // A picked account is kept; emptied again on edit, it is the system account again.
    $id = call($owner, 'POST', '/api/v1/partners', form(['receivable_account_id' => Books::acc('1106')->id]))->assertCreated()
        ->assertJsonPath('data.receivable_account.code', '1106')->json('data.id');
    call($owner, 'PUT', "/api/v1/partners/{$id}", form())->assertOk()->assertJsonPath('data.receivable_account.code', '1102');
});

it('refuses a cheque account, a cash ledger and an account of the wrong type as control account', function () {
    $owner = Books::company();
    CashAccount::factory()->create(['account_id' => Books::acc('1101')->id]);
    Account::create(['parent_id' => Books::acc('21')->id, 'code' => '2106', 'name_ar' => 'ذمم متوقفة', 'type' => 'liability', 'normal_balance' => 'credit', 'level' => 3])
        ->forceFill(['is_active' => false])->save();

    $wrong = [
        'receivable_account_id' => ['1103', '1101', '4101', '2101', '11'], // cheques in hand, a cash ledger, revenue, a liability, a group
        'payable_account_id' => ['2102', '1102', '5201', '2106'], // cheques issued, an asset, an expense, a switched-off account
    ];
    foreach ($wrong as $field => $codes) {
        foreach ($codes as $code) {
            refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['is_supplier' => true, $field => Books::acc($code)->id])), 'validation_failed', [$field]);
        }
    }
    // An id that is no account of the company.
    refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['receivable_account_id' => 999999])), 'validation_failed', ['receivable_account_id']);
    expect(Partner::query()->count())->toBe(0);
    // A final active liability account other than payables is taken.
    call($owner, 'POST', '/api/v1/partners', form(['is_supplier' => true, 'payable_account_id' => Books::acc('2105')->id]))->assertCreated()
        ->assertJsonPath('data.payable_account.code', '2105');
});

it('refuses a control account whose booked lines name no partner', function () {
    $owner = Books::company();
    book('1106', '100'); // an employee advance, no partner

    refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['receivable_account_id' => Books::acc('1106')->id])), 'validation_failed', ['receivable_account_id']);
    expect(app(ControlAccounts::class)->isControl(Books::acc('1106')->id))->toBeFalse();
    // A draft's line does not count, and the system account is a control account already whatever PK-05 booked on it.
    Books::draft([Books::line('1107', '50'), Books::line('4202', '0', '50')]);
    book('1102', '70');
    call($owner, 'POST', '/api/v1/partners', form(['receivable_account_id' => Books::acc('1107')->id]))->assertCreated();
    call($owner, 'POST', '/api/v1/partners', form(['code' => 'C-002']))->assertCreated()->assertJsonPath('data.receivable_account.code', '1102');
    // An account another party names already is a control account: its lines name their party.
    book('1107', '30', partner('C-001'));
    call($owner, 'POST', '/api/v1/partners', form(['code' => 'C-003', 'receivable_account_id' => Books::acc('1107')->id]))->assertCreated();
});

it('refuses turning a kind off once booked lines name the party under it', function () {
    $owner = Books::company();
    $id = call($owner, 'POST', '/api/v1/partners', form(['is_supplier' => true]))->assertCreated()->json('data.id');
    book('1102', '1000', partner('C-001'));

    call($owner, 'PUT', "/api/v1/partners/{$id}", form(['is_customer' => false, 'is_supplier' => true]))
        ->assertStatus(409)->assertJsonPath('code', 'partner_has_postings');
    expect(partner('C-001')->is_customer)->toBeTrue();
    // The supplier side has no line under 2101: it may be turned off, and its account changed before that.
    call($owner, 'PUT', "/api/v1/partners/{$id}", form(['is_supplier' => true, 'payable_account_id' => Books::acc('2105')->id]))->assertOk()
        ->assertJsonPath('data.payable_account.code', '2105');
    call($owner, 'PUT', "/api/v1/partners/{$id}", form())->assertOk()
        ->assertJsonPath('data.is_supplier', false)->assertJsonPath('data.payable_account', null);
    expect(partner('C-001')->payable_account_id)->toBeNull();
});

it('a kind that is off stores its fields empty', function () {
    $owner = Books::company();

    $saved = call($owner, 'POST', '/api/v1/partners', form(['code' => 'S-001', 'is_customer' => false, 'is_supplier' => true,
        'receivable_account_id' => Books::acc('1106')->id, 'credit_limit' => '500.00', 'payment_terms_days' => 30]))->assertCreated();
    expect($saved->json('data.receivable_account'))->toBeNull()->and($saved->json('data.credit_limit'))->toBeNull()
        ->and($saved->json('data.payment_terms_days'))->toBe(30);
    $stored = partner('S-001');
    expect($stored->receivable_account_id)->toBeNull()->and($stored->credit_limit)->toBeNull()
        ->and(app(ControlAccounts::class)->isControl(Books::acc('1106')->id))->toBeFalse();

    // A customer only: its payable account is dropped, even one that would be refused.
    call($owner, 'POST', '/api/v1/partners', form(['payable_account_id' => Books::acc('4101')->id]))->assertCreated()
        ->assertJsonPath('data.payable_account', null);
    // Empty optional texts are stored null.
    call($owner, 'POST', '/api/v1/partners', form(['code' => 'C-002', 'phone' => '', 'email' => '', 'address' => '', 'tax_number' => '', 'notes' => '']))
        ->assertCreated();
    $empty = partner('C-002');
    expect([$empty->phone, $empty->email, $empty->address, $empty->tax_number, $empty->notes])->toBe([null, null, null, null, null]);
});

it('refuses a switched-off currency and a negative credit limit', function () {
    $owner = Books::company();
    $usd = Books::cur('USD');

    refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['credit_limit' => '-1'])), 'validation_failed', ['credit_limit']);
    refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['credit_limit' => '1.23456'])), 'invalid_amount', ['credit_limit']);
    refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['credit_limit' => 500])), 'invalid_amount', ['credit_limit']);
    call($owner, 'POST', '/api/v1/partners', form(['code' => 'C-000', 'credit_limit' => '0']))->assertCreated()->assertJsonPath('data.credit_limit', '0.0000');

    $id = call($owner, 'POST', '/api/v1/partners', form(['currency_id' => $usd->id]))->assertCreated()
        ->assertJsonPath('data.currency', ['id' => $usd->id, 'code' => 'USD'])->json('data.id');
    $usd->forceFill(['is_active' => false])->save();
    refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['code' => 'C-002', 'currency_id' => $usd->id])), 'validation_failed', ['currency_id']);
    // The party keeps its own currency once it is switched off, and cannot move to it from another.
    call($owner, 'PUT', "/api/v1/partners/{$id}", form(['currency_id' => $usd->id, 'phone' => '0599']))->assertOk();
    refusedOnFields(call($owner, 'PUT', '/api/v1/partners/'.partner('C-000')->id, form(['code' => 'C-000', 'currency_id' => $usd->id])),
        'validation_failed', ['currency_id']);

    // The other limits of the form.
    foreach ([['payment_terms_days' => 366], ['payment_terms_days' => -1], ['code' => str_repeat('C', 21)], ['name' => str_repeat('ن', 151)],
        ['phone' => str_repeat('1', 31)], ['tax_number' => str_repeat('1', 31)], ['email' => 'not-an-email'], ['address' => str_repeat('ع', 501)],
        ['notes' => str_repeat('م', 2001)], ['name' => '']] as $bad) {
        refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['code' => 'C-009', ...$bad])), 'validation_failed', [array_key_first($bad)]);
    }
});

it('deactivate keeps the balance', function () {
    $owner = Books::company();
    $id = call($owner, 'POST', '/api/v1/partners', form())->assertCreated()->json('data.id');
    $line = book('1102', '1000', partner('C-001'));

    call($owner, 'POST', "/api/v1/partners/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.has_postings', true);
    call($owner, 'POST', "/api/v1/partners/{$id}/deactivate")->assertOk(); // already off: nothing written
    // Its booked line still names it, so its balance on 1102 stays 1,000.00.
    expect(JournalLine::query()->where('partner_id', $id)->sum('base_debit'))->toEqual('1000.0000')
        ->and(JournalLine::query()->whereKey($line->id)->value('partner_id'))->toBe($id);
    call($owner, 'POST', "/api/v1/partners/{$id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
    // Nothing with history is deleted (R-12); a party nothing points at is.
    call($owner, 'DELETE', "/api/v1/partners/{$id}")->assertStatus(409)->assertJsonPath('code', 'has_history');
    $free = call($owner, 'POST', '/api/v1/partners', form(['code' => 'C-002']))->assertCreated()->json('data.id');
    call($owner, 'DELETE', "/api/v1/partners/{$free}")->assertOk();
    expect(Partner::query()->pluck('code')->all())->toBe(['C-001']);

    // Each write is audited on its record; a switch is updated with is_active (section 1, Events).
    $rows = AuditLog::query()->where('auditable_type', 'partners')->where('auditable_id', $id)->orderBy('id')->get();
    expect($rows->map(fn (AuditLog $row) => [$row->event, $row->old_values, $row->new_values])->slice(1)->values()->all())->toBe([
        ['updated', ['is_active' => true], ['is_active' => false]],
        ['updated', ['is_active' => false], ['is_active' => true]],
    ])->and($rows->first()?->event)->toBe('created');
    expect(AuditLog::query()->where('auditable_type', 'partners')->where('auditable_id', $free)->pluck('event')->all())->toBe(['created', 'deleted']);
    // S1-13 labels a party's rows by its code and name.
    expect(AuditLogQuery::LABELS['partners'])->toBe([Partner::class, ['code', 'name']]);
    $logged = call($owner, 'GET', '/api/v1/audit-logs', ['filter' => ['date_from' => now()->subDay()->toDateString(), 'date_to' => now()->addDay()->toDateString(),
        'auditable_type' => 'partners', 'auditable_id' => $id]])->assertOk();
    expect(array_unique(array_column((array) $logged->json('data'), 'label')))->toBe(['C-001-شركة النور']);

    // Data entry reads parties for its pickers (PK-06-P3-04) and writes none.
    $clerk = User::factory()->role('data_entry')->create();
    call($clerk, 'POST', '/api/v1/partners', form(['code' => 'C-003']))->assertForbidden()->assertJsonPath('code', 'forbidden');
    call($clerk, 'POST', "/api/v1/partners/{$id}/deactivate")->assertForbidden();
});

it('another company\'s party answers 404', function () {
    Books::company();
    $id = Partner::factory()->create(['code' => 'C-001'])->id;
    $theirs = Books::acc('1106')->id;
    $other = Books::company('owner@other.test');

    call($other, 'PUT', "/api/v1/partners/{$id}", form())->assertNotFound()->assertJsonPath('code', 'not_found');
    foreach (['deactivate', 'activate'] as $action) {
        call($other, 'POST', "/api/v1/partners/{$id}/{$action}")->assertNotFound()->assertJsonPath('code', 'not_found');
    }
    call($other, 'DELETE', "/api/v1/partners/{$id}")->assertNotFound()->assertJsonPath('code', 'not_found');
    // Another company's account does not exist here, and its code is still free here.
    refusedOnFields(call($other, 'POST', '/api/v1/partners', form(['receivable_account_id' => $theirs])), 'validation_failed', ['receivable_account_id']);
    call($other, 'POST', '/api/v1/partners', form())->assertCreated();
    expect(Partner::withoutGlobalScopes()->whereKey($id)->value('name'))->not->toBe('شركة النور');
});

it('a party whose control account was switched off since is still edited on that account', function () {
    $owner = Books::company();
    $id = call($owner, 'POST', '/api/v1/partners', form(['receivable_account_id' => Books::acc('1106')->id]))->assertCreated()->json('data.id');
    Books::acc('1106')->forceFill(['is_active' => false])->save();

    // V-17 keeps the account; it is not judged again while it stays. A new party cannot take it.
    call($owner, 'PUT', "/api/v1/partners/{$id}", form(['receivable_account_id' => Books::acc('1106')->id, 'phone' => '0599']))->assertOk()
        ->assertJsonPath('data.phone', '0599')->assertJsonPath('data.receivable_account.code', '1106');
    refusedOnFields(call($owner, 'POST', '/api/v1/partners', form(['code' => 'C-002', 'receivable_account_id' => Books::acc('1106')->id])),
        'validation_failed', ['receivable_account_id']);
});

it('PartnerService empties the fields of a kind that is off when called directly', function () {
    Books::company();

    $partner = app(PartnerService::class)->create(['code' => 'C-001', 'name' => 'شركة النور', 'is_customer' => true, 'is_supplier' => false,
        'payable_account_id' => Books::acc('4101')->id]);
    $supplier = app(PartnerService::class)->create(['code' => 'S-001', 'name' => 'مورد', 'is_customer' => false, 'is_supplier' => true,
        'receivable_account_id' => Books::acc('4101')->id, 'credit_limit' => '500.0000']);

    expect($partner->payable_account_id)->toBeNull()->and($supplier->receivable_account_id)->toBeNull()->and($supplier->credit_limit)->toBeNull()
        ->and(app(ControlAccounts::class)->isControl(Books::acc('4101')->id))->toBeFalse();
});
