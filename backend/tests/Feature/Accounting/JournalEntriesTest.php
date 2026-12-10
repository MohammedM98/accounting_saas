<?php

namespace Tests\Feature\Accounting\JournalEntries;

use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;

/*
| The draft endpoints of S2-06 and the preview (docs/packages/PK-05.md section 1, PK-05-P3-05): POST,
| GET {id}, PUT and DELETE /api/v1/journal-entries and POST /api/v1/journal-entries/preview, through
| PostingService only. The Form Request checks the shape (the Amount rule, the company-scoped exists
| rules); the line rules of LineRules and the date checks answer from the service, on lines.n.field
| and entry_date. A posted entry answers entry_not_draft (R-02). The company of section 2 (Books).
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/**
 * A request body of S2-06: the head of Books::head() and $lines (a null one for the preview's left-out case).
 *
 * @param  array<int, array<string, mixed>|null>  $lines
 * @param  array<string, mixed>  $head
 * @return array<string, mixed>
 */
function body(array $lines, array $head = []): array
{
    return [...Books::head($head), 'lines' => $lines];
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function save(User $user, array $body, ?int $id = null): TestResponse
{
    return $id === null ? actingAs($user)->postJson('/api/v1/journal-entries', $body) : actingAs($user)->putJson("/api/v1/journal-entries/{$id}", $body);
}

/**
 * Expects a 422 with $code naming $field, and nothing written.
 *
 * @param  TestResponse<Response>  $response
 */
function refusedOn(TestResponse $response, string $code, string $field, int $status = 422): void
{
    $response->assertStatus($status)->assertJsonPath('code', $code)->assertJsonValidationErrors([$field]);
}

it('V-04 refuses an inactive account on a draft line', function () {
    $owner = Books::company();
    $account = Books::acc('5206');
    $account->is_active = false;
    $account->save();

    refusedOn(save($owner, body([Books::line('1101', '100.00'), Books::line('5206', '0', '100.00')])), 'account_inactive', 'lines.1.account_id');
    expect(JournalEntry::count())->toBe(0);
});

it('V-10 refuses a line with both sides, no side or a negative side', function () {
    $owner = Books::company();

    foreach ([['100.00', '100.00'], ['0', '0'], ['-5.00', '0']] as [$debit, $credit]) {
        refusedOn(save($owner, body([Books::line('1101', $debit, $credit)])), 'line_amount_invalid', 'lines.0.debit');
    }
    // More decimals than four, or than the line's currency (decision 95), or an amount sent as a number.
    refusedOn(save($owner, body([Books::line('1101', '10.12345')])), 'invalid_amount', 'lines.0.debit');
    refusedOn(save($owner, body([Books::usd('1111', '10.125', '0', '3.70')])), 'invalid_amount', 'lines.0.debit');
    refusedOn(save($owner, body([Books::line('1101', '0', '0', ['credit' => 10])])), 'invalid_amount', 'lines.0.credit');
    save($owner, body([Books::usd('1111', '10.12', '0', '3.70')]))->assertCreated();
    expect(JournalEntry::count())->toBe(1);
});

it('V-11 saves an unbalanced draft and refuses to post it', function () {
    $owner = Books::company();

    $response = save($owner, body([Books::line('1101', '100.00'), Books::line('3101', '0', '90.00')]))->assertCreated();

    $id = $response->json('data.id');
    expect($response->json('data'))->toMatchArray(['number' => null, 'status' => 'draft', 'type' => 'manual', 'entry_date' => '2026-03-10',
        'description' => 'قيد يدوي', 'period' => null, 'fiscal_year' => null, 'total_debit' => null, 'total_credit' => null,
        'created_by' => ['id' => $owner->id, 'name' => 'سامي'], 'posted_by' => null, 'posted_at' => null,
        'can' => ['update' => true, 'post' => true, 'reverse' => false, 'delete' => true]])
        ->and($response->json('data.lines'))->toHaveCount(2)
        ->and($response->json('data.lines.0'))->toBe(['line_no' => 1,
            'account' => ['id' => Books::acc('1101')->id, 'code' => '1101', 'name_ar' => Books::acc('1101')->name_ar, 'is_control' => false],
            'cost_center' => null, 'description' => null, 'currency' => ['id' => Books::cur('ILS')->id, 'code' => 'ILS', 'decimal_places' => 2],
            'exchange_rate' => '1.00000000', 'debit' => '100.0000', 'credit' => '0.0000', 'base_debit' => '0.0000', 'base_credit' => '0.0000']);
    // GET answers the same entry.
    actingAs($owner)->getJson("/api/v1/journal-entries/{$id}")->assertOk()->assertExactJson($response->json());
    expect(AuditLog::query()->where('auditable_type', 'journal_entries')->where('auditable_id', $id)->pluck('event')->all())->toBe(['created']);
});

it('V-11 refuses to post the unbalanced draft with entry_unbalanced')->todo('PK-05-P3-06');

it('refuses a missing description, a date not Y-m-d and no lines with validation_failed', function () {
    $owner = Books::company();

    refusedOn(save($owner, body([Books::line('1101', '100.00')], ['description' => ''])), 'validation_failed', 'description');
    refusedOn(save($owner, body([Books::line('1101', '100.00')], ['entry_date' => '10/03/2026'])), 'validation_failed', 'entry_date');
    refusedOn(save($owner, body([])), 'validation_failed', 'lines');
    expect(JournalEntry::count())->toBe(0);
});

it('V-13 refuses group, inactive and foreign cost centers and the cheque accounts', function () {
    $other = Books::company('owner@other.test');
    $foreign = CostCenter::query()->where('code', '11')->sole()->id;
    $owner = Books::company();
    $center = fn (string $code) => CostCenter::query()->where('code', $code)->sole();

    refusedOn(save($owner, body([Books::line('11', '100.00')])), 'account_not_postable', 'lines.0.account_id');
    refusedOn(save($owner, body([Books::line('1101', '100.00', '0', ['cost_center_id' => $center('10')->id])])), 'cost_center_not_postable', 'lines.0.cost_center_id');
    foreach (['1103', '1104', '2102'] as $cheque) {
        refusedOn(save($owner, body([Books::line($cheque, '100.00')])), 'account_reserved', 'lines.0.account_id');
    }
    // Another company's center is no row here: the scoped exists rule refuses it before the service.
    refusedOn(save($owner, body([Books::line('1101', '100.00', '0', ['cost_center_id' => $foreign])])), 'validation_failed', 'lines.0.cost_center_id');
    $inactive = $center('11');
    $inactive->is_active = false;
    $inactive->save();
    refusedOn(save($owner, body([Books::line('1101', '100.00', '0', ['cost_center_id' => $inactive->id])])), 'cost_center_not_postable', 'lines.0.cost_center_id');
    expect(JournalEntry::count())->toBe(0)->and($other->tenant_id)->not->toBe($owner->tenant_id);
});

it('V-14 matches the account currency and asks for a rate', function () {
    $owner = Books::company();

    refusedOn(save($owner, body([Books::line('1111', '100.00')])), 'line_currency_mismatch', 'lines.0.currency_id');
    refusedOn(save($owner, body([Books::usd('1111', '100.00', '0', '')])), 'rate_required', 'lines.0.exchange_rate');
    refusedOn(save($owner, body([Books::usd('1111', '100.00', '0', '0')])), 'rate_invalid', 'lines.0.exchange_rate');
    $saved = save($owner, body([Books::usd('1111', '100.00', '0', '3.70'), Books::line('3101', '0', '370.00', ['exchange_rate' => '2'])]))->assertCreated();
    expect($saved->json('data.lines.0.exchange_rate'))->toBe('3.70000000')->and($saved->json('data.lines.1.exchange_rate'))->toBe('1.00000000');
});

it('the preview of USD 100.00 at 3.70 gives base 370.00 and writes nothing', function () {
    $owner = Books::company();

    $response = actingAs($owner)->postJson('/api/v1/journal-entries/preview', body([
        Books::usd('1111', '100.00', '0', '3.70'),
        Books::usd('1111', '5.00', '0', ''), // no rate yet: left out
        Books::line('3101', '0', '370.00'),
    ]))->assertOk();

    $march = Period::query()->where('number', 3)->sole();
    expect($response->json('data'))->toBe([
        'lines' => [['line_no' => 1, 'base_debit' => '370.0000', 'base_credit' => '0.0000'], ['line_no' => 3, 'base_debit' => '0.0000', 'base_credit' => '370.0000']],
        'total_debit' => '370.0000', 'total_credit' => '370.0000', 'difference' => '0.0000', 'rounding_line' => null, 'balanced' => true,
        'period' => ['id' => $march->id, 'name' => $march->name],
    ])->and(JournalEntry::count())->toBe(0)->and(JournalLine::count())->toBe(0);

    // Three credits at 3.7055 give a rounding line of 0.01; a date outside every year has no period.
    $rounded = actingAs($owner)->postJson('/api/v1/journal-entries/preview', body([Books::usd('1111', '100.00', '0', '3.7055'),
        Books::usd('1111', '0', '33.33', '3.7055'), Books::usd('1111', '0', '33.33', '3.7055'), Books::usd('1111', '0', '33.34', '3.7055')],
        ['entry_date' => '2025-12-15']))->assertOk();
    expect($rounded->json('data.difference'))->toBe('0.0100')->and($rounded->json('data.balanced'))->toBeTrue()->and($rounded->json('data.period'))->toBeNull()
        ->and($rounded->json('data.rounding_line'))->toBe(['account_id' => Books::acc('5302')->id, 'base_debit' => '0.0000', 'base_credit' => '0.0100']);

    // A line that is not an object is left out too, never refused.
    actingAs($owner)->postJson('/api/v1/journal-entries/preview', body([null, Books::line('1101', '5.00')]))->assertOk()
        ->assertJsonPath('data.lines', [['line_no' => 2, 'base_debit' => '5.0000', 'base_credit' => '0.0000']]);
    // A base amount past decimal(18,4) is refused with invalid_amount on lines, never a 500.
    actingAs($owner)->postJson('/api/v1/journal-entries/preview', body([Books::usd('1111', '99999999999999', '0', '3.70')]))
        ->assertStatus(422)->assertJsonPath('code', 'invalid_amount')->assertJsonValidationErrors(['lines']);
    actingAs($owner)->postJson('/api/v1/journal-entries/preview', body([Books::line('1101', '99999999999999.9999'), Books::line('1102', '99999999999999.9999')]))
        ->assertStatus(422)->assertJsonPath('code', 'invalid_amount');

    // No line it can read: every figure is still a four-decimal string.
    $none = actingAs($owner)->postJson('/api/v1/journal-entries/preview', body([Books::line('1101', 'abc')]))->assertOk();
    expect($none->json('data'))->toMatchArray(['lines' => [], 'total_debit' => '0.0000', 'total_credit' => '0.0000', 'difference' => '0.0000', 'balanced' => true]);
});

it('another company\'s entry id answers 404', function () {
    Books::company('owner@other.test');
    $theirs = Books::draft([Books::line('1101', '100.00')]);
    $owner = Books::company();

    actingAs($owner)->getJson("/api/v1/journal-entries/{$theirs->id}")->assertNotFound()->assertJsonPath('code', 'not_found');
    save($owner, body([Books::line('1101', '50.00')]), $theirs->id)->assertNotFound();
    actingAs($owner)->deleteJson("/api/v1/journal-entries/{$theirs->id}")->assertNotFound();
    app(TenantContext::class)->run((int) $theirs->tenant_id, fn () => expect(JournalEntry::query()->sole()->description)->toBe('قيد يدوي')
        ->and(JournalLine::query()->sole()->debit)->toBe('100.0000'));
});

it('R-02 PUT and DELETE of a posted entry answer entry_not_draft', function () {
    $owner = Books::company();
    $entry = Books::posting()->post(Books::draft([Books::line('1101', '1000.00'), Books::line('3101', '0', '1000.00')]));

    save($owner, body([Books::line('1101', '5.00'), Books::line('3101', '0', '5.00')]), $entry->id)->assertStatus(409)->assertJsonPath('code', 'entry_not_draft');
    actingAs($owner)->deleteJson("/api/v1/journal-entries/{$entry->id}")->assertStatus(409)->assertJsonPath('code', 'entry_not_draft');

    // The policy answers no for a posted entry; it never throws (a list asks it of every row).
    expect($owner->can('update', $entry))->toBeFalse()->and($owner->can('delete', $entry))->toBeFalse();

    $shown = actingAs($owner)->getJson("/api/v1/journal-entries/{$entry->id}")->assertOk();
    expect($shown->json('data'))->toMatchArray(['number' => 'JV-2026-00001', 'status' => 'posted', 'total_debit' => '1000.0000',
        'can' => ['update' => false, 'post' => false, 'reverse' => true, 'delete' => false]])
        ->and($shown->json('data.period.name'))->toBe(Period::query()->where('number', 3)->sole()->name)
        ->and($shown->json('data.fiscal_year.name'))->toBe('2026')
        ->and($shown->json('data.lines.0.base_debit'))->toBe('1000.0000');
});

it('a post whose base amount does not fit decimal(18,4) is refused with invalid_amount', function () {
    Books::company();
    $draft = Books::draft([Books::usd('1111', '99999999999999', '0', '3.70'), Books::line('3101', '0', '1.00')]);

    Books::refused(fn () => Books::posting()->post($draft), 'invalid_amount', 'lines');
    expect(JournalEntry::query()->sole()->status->value)->toBe('draft');
});

it('drafts_count counts a draft dated in March', function () {
    $owner = Books::company();
    save($owner, body([Books::line('1101', '100.00')], ['entry_date' => '2026-03-15']))->assertCreated();

    $year = Period::query()->where('number', 3)->sole()->fiscal_year_id;
    $periods = actingAs($owner)->getJson('/api/v1/periods?filter[fiscal_year_id]='.$year)->assertOk()->json('data');
    expect(array_column($periods, 'drafts_count', 'number'))->toBe([1 => 0, 2 => 0, 3 => 1, 4 => 0, 5 => 0, 6 => 0, 7 => 0, 8 => 0, 9 => 0, 10 => 0, 11 => 0, 12 => 0]);
});

it('the accountant edits and deletes a draft the owner wrote', function () {
    $owner = Books::company();
    $accountant = User::factory()->role('accountant')->create();
    $id = save($owner, body([Books::line('1101', '100.00')]))->assertCreated()->json('data.id');

    $edited = save($accountant, body([Books::line('1101', '75.00'), Books::line('3101', '0', '75.00')], ['description' => 'قيد معدل']), $id)->assertOk();
    expect($edited->json('data'))->toMatchArray(['id' => $id, 'description' => 'قيد معدل', 'created_by' => ['id' => $owner->id, 'name' => 'سامي']])
        ->and(array_column($edited->json('data.lines'), 'debit'))->toBe(['75.0000', '0.0000']);

    actingAs($accountant)->deleteJson("/api/v1/journal-entries/{$id}")->assertOk()->assertExactJson(['data' => ['deleted' => true]]);
    expect(JournalEntry::count())->toBe(0)->and(JournalLine::count())->toBe(0)
        ->and(AuditLog::query()->where('auditable_type', 'journal_entries')->where('auditable_id', $id)->pluck('user_id', 'event')->all())
        ->toBe(['created' => $owner->id, 'updated' => $accountant->id, 'deleted' => $accountant->id]);
});

it('a data-entry user and a viewer may not write a draft', function () {
    $owner = Books::company();
    $id = save($owner, body([Books::line('1101', '100.00')]))->assertCreated()->json('data.id');

    foreach (['data_entry', 'viewer'] as $role) {
        $user = User::factory()->role($role)->create();
        save($user, body([Books::line('1101', '1.00')]))->assertForbidden()->assertJsonPath('code', 'forbidden');
        save($user, body([Books::line('1101', '1.00')]), $id)->assertForbidden();
        actingAs($user)->deleteJson("/api/v1/journal-entries/{$id}")->assertForbidden();
        actingAs($user)->postJson('/api/v1/journal-entries/preview', body([]))->assertForbidden();
    }
    // The viewer, the loop's last user, reads it, without any action.
    expect(actingAs($user)->getJson("/api/v1/journal-entries/{$id}")->assertOk()->json('data.can'))
        ->toBe(['update' => false, 'post' => false, 'reverse' => false, 'delete' => false]);
});
