<?php

namespace Tests\Feature\Accounting\JournalEntries;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Http\Resources\JournalEntryListResource;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Accounting\Queries\JournalEntryList;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Services\PartnerService;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;
use Tests\Support\Probe;
use Tests\Support\StarterPlan;

use function Pest\Laravel\actingAs;

/*
| The draft endpoints of S2-06 and the preview (docs/packages/PK-05.md section 1, PK-05-P3-05): POST,
| GET {id}, PUT and DELETE /api/v1/journal-entries and POST /api/v1/journal-entries/preview, through
| PostingService only. The Form Request checks the shape (the Amount rule, the company-scoped exists
| rules); the line rules of LineRules and the date checks answer from the service, on lines.n.field
| and entry_date. A posted entry answers entry_not_draft (R-02). The company of section 2 (Books).
| The parallel reversal of V-16 (PK-05-P6-04) runs real PHP processes (accounting:probe) that must see
| committed rows, so this file truncates instead of using RefreshDatabase's transaction, and empties
| the tables again after each test, as R03Test does.
*/

uses(DatabaseTruncation::class);

beforeEach(function () {
    Notification::fake();
    StarterPlan::restore(); // DatabaseTruncation emptied plans too (decision 96)
});

afterEach(function () {
    app(TenantContext::class)->clear();
    Schema::withoutForeignKeyConstraints(function () {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table !== 'migrations') {
                DB::table($table)->truncate();
            }
        }
    });
    StarterPlan::restore(); // every database has the registration plan (decision 96)
});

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
 * @return TestResponse<Response>
 */
function post(User $user, int $id): TestResponse
{
    return actingAs($user)->postJson("/api/v1/journal-entries/{$id}/post");
}

/**
 * @return TestResponse<Response>
 */
function reverse(User $user, int $id, string $date = '2026-03-20', string $description = 'عكس القيد'): TestResponse
{
    return actingAs($user)->postJson("/api/v1/journal-entries/{$id}/reverse", ['entry_date' => $date, 'description' => $description]);
}

/**
 * GET /api/v1/journal-entries with $query.
 *
 * @param  array<string, mixed>  $query
 * @return TestResponse<Response>
 */
function entries(User $user, array $query = []): TestResponse
{
    return actingAs($user)->getJson('/api/v1/journal-entries'.($query === [] ? '' : '?'.http_build_query($query)));
}

/** A posted manual entry: 1101 debit and 3101 credit $amount, dated $date. */
function booked(string $amount = '100.00', string $date = '2026-03-10'): JournalEntry
{
    return Books::posting()->post(Books::draft([Books::line('1101', $amount), Books::line('3101', '0', $amount)], ['entry_date' => $date]));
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
            'partner' => null, 'cost_center' => null, 'description' => null, 'currency' => ['id' => Books::cur('ILS')->id, 'code' => 'ILS', 'decimal_places' => 2],
            'exchange_rate' => '1.00000000', 'debit' => '100.0000', 'credit' => '0.0000', 'base_debit' => '0.0000', 'base_credit' => '0.0000']);
    // GET answers the same entry.
    actingAs($owner)->getJson("/api/v1/journal-entries/{$id}")->assertOk()->assertExactJson($response->json());
    expect(AuditLog::query()->where('auditable_type', 'journal_entries')->where('auditable_id', $id)->pluck('event')->all())->toBe(['created']);
    // Posting it is R-01's 422 entry_unbalanced (PK-05-P3-06).
    refusedOn(post($owner, $id), 'entry_unbalanced', 'lines');
});

it('V-11 refuses to post the unbalanced draft with entry_unbalanced', function () {
    $owner = Books::company();
    $id = save($owner, body([Books::line('1101', '100.00'), Books::line('3101', '0', '90.00')]))->assertCreated()->json('data.id');

    refusedOn(post($owner, $id), 'entry_unbalanced', 'lines');
    $entry = JournalEntry::query()->sole();
    expect($entry->status->value)->toBe('draft')->and($entry->number)->toBeNull()
        ->and(JournalLine::query()->pluck('base_debit')->all())->toBe(['0.0000', '0.0000']);
});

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

it('R-01 a post whose base amounts all round to 0.00 is refused on lines, never a 500', function () {
    $owner = Books::company();
    $draft = Books::draft([Books::usd('1111', '0.01', '0', '0.30'), Books::usd('3101', '0', '0.01', '0.30')]);

    refusedOn(post($owner, $draft->id), 'validation_failed', 'lines');
    expect(JournalEntry::query()->sole()->status->value)->toBe('draft')->and(JournalEntry::query()->sole()->number)->toBeNull();

    // One side above zero is booked, with its rounding line.
    $rounded = Books::draft([Books::usd('1111', '0.02', '0', '0.30'), Books::usd('3101', '0', '0.01', '0.30'), Books::usd('3101', '0', '0.01', '0.30')]);
    post($owner, $rounded->id)->assertOk()->assertJsonPath('data.total_debit', '0.0100');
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

// PK-05-P3-06: the list, posting and reversing.

it('posts JV-2026-00001 and audits it', function () {
    $owner = Books::company();
    $id = save($owner, body([Books::usd('1111', '100.00', '0', '3.70'), Books::line('3101', '0', '370.00')]))->assertCreated()->json('data.id');

    $posted = post($owner, $id)->assertOk();
    expect($posted->json('data'))->toMatchArray(['id' => $id, 'number' => 'JV-2026-00001', 'status' => 'posted', 'total_debit' => '370.0000',
        'total_credit' => '370.0000', 'posted_by' => ['id' => $owner->id, 'name' => 'سامي'],
        'can' => ['update' => false, 'post' => false, 'reverse' => true, 'delete' => false]])
        ->and($posted->json('data.period.id'))->toBe(Period::query()->where('number', 3)->sole()->id)
        ->and($posted->json('data.posted_at'))->not->toBeNull()
        ->and(array_column($posted->json('data.lines'), 'base_debit'))->toBe(['370.0000', '0.0000']);
    expect(AuditLog::query()->where('auditable_type', 'journal_entries')->where('auditable_id', $id)->pluck('user_id', 'event')->all())
        ->toBe(['created' => $owner->id, 'posted' => $owner->id]);

    // Posted once: again is entry_not_draft (someone posted it meanwhile), and the number is not taken twice.
    post($owner, $id)->assertStatus(409)->assertJsonPath('code', 'entry_not_draft');
    // Without journal.post, 403 before anything is read; a data-entry user reads no entry either.
    $draft = Books::draft([Books::line('1101', '5.00'), Books::line('3101', '0', '5.00')]);
    foreach (['data_entry', 'viewer'] as $role) {
        post(User::factory()->role($role)->create(), $draft->id)->assertForbidden()->assertJsonPath('code', 'forbidden');
    }
    expect($draft->refresh()->status->value)->toBe('draft');
    $second = post(User::factory()->role('accountant')->create(), $draft->id)->assertOk();
    expect($second->json('data.number'))->toBe('JV-2026-00002');
});

it('V-12 refuses dates outside any year and in a closed year', function () {
    $owner = Books::company();
    $lines = [Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')];
    // A draft whose date left the year after it was saved (the guard lets a test write the row).
    $before = Books::draft($lines);
    JournalWriteGuard::run(fn () => $before->forceFill(['entry_date' => '2025-12-15'])->save());
    refusedOn(post($owner, $before->id), 'date_outside_fiscal_year', 'entry_date');

    $december = Books::draft($lines, ['entry_date' => '2026-12-20']);
    FiscalYear::query()->sole()->forceFill(['status' => FiscalYearStatus::Closed, 'closed_at' => now(), 'closed_by' => $owner->id])->save();
    refusedOn(post($owner, $december->id), 'year_closed', 'entry_date', 409);

    expect(JournalEntry::query()->pluck('status')->map->value->all())->toBe(['draft', 'draft'])
        ->and(JournalEntry::query()->whereNotNull('number')->count())->toBe(0);
});

it('V-16 reverses once and never a document\'s entry', function () {
    $owner = Books::company();
    $entry = booked('250.00');

    $reversed = reverse($owner, $entry->id, '2026-03-20', 'عكس القيد JV-2026-00001')->assertCreated();
    expect($reversed->json('data'))->toMatchArray(['number' => 'JV-2026-00002', 'type' => 'reversal', 'status' => 'posted', 'entry_date' => '2026-03-20',
        'description' => 'عكس القيد JV-2026-00001', 'total_debit' => '250.0000', 'reversal_of' => ['id' => $entry->id, 'number' => 'JV-2026-00001'],
        'can' => ['update' => false, 'post' => false, 'reverse' => false, 'delete' => false]])
        ->and(array_column($reversed->json('data.lines'), 'credit'))->toBe(['250.0000', '0.0000']);
    expect($entry->refresh()->status->value)->toBe('reversed')->and($entry->reversed_by_id)->toBe($reversed->json('data.id'))
        ->and(AuditLog::query()->where('auditable_type', 'journal_entries')->where('auditable_id', $entry->id)->orderByDesc('id')->value('event'))->toBe('reversed');

    // Once only.
    reverse($owner, $entry->id)->assertStatus(409)->assertJsonPath('code', 'already_reversed');
    // The entry's state answers before the date: an early date on a reversed entry is still already_reversed.
    reverse($owner, $entry->id, '2026-03-01')->assertStatus(409)->assertJsonPath('code', 'already_reversed');
    // A document's entry, through its document only.
    $invoice = Books::posting()->postNew(new EntryData(JournalEntryType::SalesInvoice, '2026-03-10', 'فاتورة مبيعات',
        [Books::line('1101', '50.00'), Books::line('4101', '0', '50.00')], source: document('invoices', 7)));
    reverse($owner, $invoice->id)->assertStatus(409)->assertJsonPath('code', 'reverse_through_document');
    reverse($owner, $invoice->id, '2026-03-01')->assertStatus(409)->assertJsonPath('code', 'reverse_through_document');
    // A real one: an approved invoice's entry and its return's, which also offer no reversal.
    $sale = Books::invoices()->approve(Books::invoice('sales', Partner::factory()->customer()->create(), [Books::item('4101', '60.00')]));
    $return = Books::invoices()->approve(Books::returnOf($sale, [1 => '1']));
    foreach ([$sale, $return] as $document) {
        reverse($owner, (int) $document->journal_entry_id)->assertStatus(409)->assertJsonPath('code', 'reverse_through_document');
        actingAs($owner)->getJson("/api/v1/journal-entries/{$document->journal_entry_id}")->assertOk()
            ->assertJsonPath('data.status', 'posted')->assertJsonPath('data.can.reverse', false);
    }
    // A date before the original's is validation_failed on entry_date, from the request; a locked period is period_locked.
    $march = booked('80.00', '2026-03-15');
    refusedOn(reverse($owner, $march->id, '2026-03-14'), 'validation_failed', 'entry_date');
    refusedOn(actingAs($owner)->postJson("/api/v1/journal-entries/{$march->id}/reverse", ['entry_date' => '2026-03-20']), 'validation_failed', 'description');
    Books::lockThrough(3);
    refusedOn(reverse($owner, $march->id, '2026-03-20'), 'period_locked', 'entry_date', 409);
    // A data-entry user and a viewer hold no journal.reverse: 403.
    foreach (['data_entry', 'viewer'] as $role) {
        reverse(User::factory()->role($role)->create(), $march->id, '2026-04-02')->assertForbidden()->assertJsonPath('code', 'forbidden');
    }
    expect($march->refresh()->status->value)->toBe('posted')->and(JournalEntry::query()->where('type', 'reversal')->count())->toBe(1);
});

it('V-16 two reversals at once make one', function () {
    $owner = Books::company();
    $entry = booked('250.00');

    // Two processes reverse the same entry at the same moment; each keeps its transaction 1,000 ms after its write.
    $startAt = (int) (microtime(true) * 1000) + 5000;
    $database = DB::connection()->getDatabaseName();
    $results = Process::pool(function (Pool $pool) use ($owner, $entry, $startAt, $database) {
        foreach ([1, 2] as $_) {
            $pool->path(base_path())->timeout(60)->env(['DB_DATABASE' => $database])->command([
                PHP_BINARY, 'artisan', 'accounting:probe', 'reverse', (string) $owner->tenant_id, (string) $entry->id, '2026-03-20',
                '--hold=1000', "--start-at={$startAt}",
            ]);
        }
    })->start()->wait();
    $outcomes = array_map(function ($result) {
        if (! $result->successful() || preg_match('/^(reversed|refused) (\S+) (\d+)$/m', $result->output(), $line) !== 1) {
            throw new RuntimeException('accounting:probe failed: '.$result->errorOutput().$result->output());
        }

        return [$line[1].' '.$line[2], (int) $line[3]];
    }, array_values($results->collect()->all()));
    $waited = array_column($outcomes, 1, 0);
    ksort($waited);

    // One reverses; the other waits for it (at least half its hold, so the two overlapped), then reads the entry reversed.
    expect(array_keys($waited))->toBe(['refused already_reversed', 'reversed JV-2026-00002'])
        ->and($waited['refused already_reversed'])->toBeGreaterThanOrEqual(500);
    $reversals = JournalEntry::query()->where('type', 'reversal')->get();
    expect($reversals)->toHaveCount(1)
        ->and($entry->refresh()->status->value)->toBe('reversed')
        ->and($entry->reversed_by_id)->toBe($reversals->sole()->id)
        ->and(JournalLine::query()->where('journal_entry_id', $reversals->sole()->id)->count())->toBe(2)
        ->and(AuditLog::query()->where('auditable_type', 'journal_entries')->where('event', 'reversed')->count())->toBe(1)
        ->and(DB::table('document_sequences')->where('document_type', 'journal_entry')->where('series', '2026')->value('next_number'))->toBe(3);
});

it('the status filter shows only drafts', function () {
    $owner = Books::company();
    $posted = booked();
    $draft = Books::draft([Books::line('1101', '40.00')], ['description' => 'مسودة إيجار', 'reference' => 'R-7']);
    $branch = Branch::query()->sole();

    $drafts = entries($owner, ['filter' => ['status' => 'draft']])->assertOk();
    expect($drafts->json('data'))->toBe([['id' => $draft->id, 'number' => null, 'entry_date' => '2026-03-10', 'type' => 'manual', 'status' => 'draft',
        'description' => 'مسودة إيجار', 'reference' => 'R-7', 'total_debit' => null, 'total_credit' => null, 'lines_count' => 1,
        'branch' => ['id' => $branch->id, 'name' => $branch->name], 'created_by' => ['id' => $owner->id, 'name' => 'سامي'],
        'posted_at' => null, 'source_type' => null, 'source_id' => null]])
        ->and($drafts->json('meta'))->toBe(['page' => 1, 'per_page' => 25, 'total' => 1, 'currency_code' => 'ILS']);

    $booked = entries($owner, ['filter' => ['status' => 'posted']])->assertOk();
    expect(array_column($booked->json('data'), 'id'))->toBe([$posted->id])
        ->and($booked->json('data.0'))->toMatchArray(['number' => 'JV-2026-00001', 'total_debit' => '100.0000', 'total_credit' => '100.0000', 'lines_count' => 2])
        ->and($booked->json('data.0.posted_at'))->toBe($posted->posted_at?->toJSON());

    // Both without a filter; an unknown status or sort is validation_failed.
    expect(entries($owner)->assertOk()->json('meta.total'))->toBe(2);
    // An empty filter (the table's "all") is no filter.
    expect(entries($owner, ['search' => '', 'filter' => ['status' => '', 'type' => '', 'branch_id' => '', 'account_id' => '', 'date_from' => '', 'date_to' => '']])
        ->assertOk()->json('meta.total'))->toBe(2);
    refusedOn(entries($owner, ['filter' => ['status' => 'open']]), 'validation_failed', 'filter.status');
    refusedOn(entries($owner, ['sort' => 'description']), 'validation_failed', 'sort');
    // A data-entry user has no journal.view.
    entries(User::factory()->role('data_entry')->create())->assertForbidden()->assertJsonPath('code', 'forbidden');
});

it('26 March entries page as 25 and 1', function () {
    $owner = Books::company();
    foreach (range(1, 26) as $day) {
        Books::draft([Books::line('1101', '1.00')], ['entry_date' => sprintf('2026-03-%02d', $day), 'description' => "قيد {$day}"]);
    }
    Books::draft([Books::line('1101', '1.00')], ['entry_date' => '2026-04-01']);
    $march = ['filter' => ['date_from' => '2026-03-01', 'date_to' => '2026-03-31']];

    $first = entries($owner, $march)->assertOk();
    expect($first->json('data'))->toHaveCount(25)->and($first->json('meta.total'))->toBe(26)
        ->and($first->json('data.0.entry_date'))->toBe('2026-03-26')->and($first->json('data.24.entry_date'))->toBe('2026-03-02');
    $second = entries($owner, [...$march, 'page' => 2])->assertOk();
    expect(array_column($second->json('data'), 'entry_date'))->toBe(['2026-03-01']);
    // Oldest first, and a search on the description.
    expect(entries($owner, [...$march, 'sort' => 'entry_date', 'per_page' => 1])->json('data.0.entry_date'))->toBe('2026-03-01')
        ->and(array_column(entries($owner, ['search' => 'قيد 1'])->json('data'), 'description'))
        ->toBe(['قيد 19', 'قيد 18', 'قيد 17', 'قيد 16', 'قيد 15', 'قيد 14', 'قيد 13', 'قيد 12', 'قيد 11', 'قيد 10', 'قيد 1']);
    refusedOn(entries($owner, ['filter' => ['date_from' => '2026-03-31', 'date_to' => '2026-03-01']]), 'validation_failed', 'filter.date_to');
});

it('filters by account and type, searches the number and sorts by amount', function () {
    $owner = Books::company();
    $small = booked('10.00');
    $large = booked('900.00');
    $cash = Books::posting()->post(Books::draft([Books::line('1106', '50.00'), Books::line('3101', '0', '50.00')]));
    Books::draft([Books::line('1106', '7.00')]);

    expect(array_column(entries($owner, ['filter' => ['account_id' => Books::acc('1106')->id, 'status' => 'posted']])->json('data'), 'id'))->toBe([$cash->id])
        ->and(array_column(entries($owner, ['filter' => ['status' => 'posted'], 'sort' => '-total_debit'])->json('data'), 'id'))->toBe([$large->id, $cash->id, $small->id])
        ->and(array_column(entries($owner, ['search' => 'JV-2026-00002'])->json('data'), 'id'))->toBe([$large->id])
        ->and(entries($owner, ['filter' => ['type' => 'opening']])->json('data'))->toBe([])
        ->and(entries($owner, ['filter' => ['type' => 'manual']])->json('meta.total'))->toBe(4);
});

it('a page of 25 entries takes at most 3 queries', function () {
    $owner = Books::company();
    foreach (range(1, 30) as $n) {
        booked('1.00');
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $list = app(JournalEntryList::class);
    $page = $list->page(['sort' => '-entry_date', 'page' => 1, 'per_page' => 25]);
    $rows = JournalEntryListResource::collection($page->items())->resolve();
    $code = $list->currencyCode();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queries)->toBeLessThanOrEqual(3)->and($rows)->toHaveCount(25)->and($code)->toBe('ILS')
        ->and($rows[0])->toMatchArray(['lines_count' => 2, 'created_by' => ['id' => $owner->id, 'name' => 'سامي']])
        ->and($rows[0]['branch']['name'])->toBe(Branch::query()->sole()->name);
});

it('an account or branch of another company in a filter answers 422', function () {
    Books::company('owner@other.test');
    booked();
    $account = Books::acc('1101')->id;
    $branch = Branch::query()->sole()->id;
    $owner = Books::company();

    refusedOn(entries($owner, ['filter' => ['account_id' => $account]]), 'validation_failed', 'filter.account_id');
    refusedOn(entries($owner, ['filter' => ['branch_id' => $branch]]), 'validation_failed', 'filter.branch_id');
    // Another company's posted entry is in no list of this one.
    expect(entries($owner)->assertOk()->json('data'))->toBe([])
        ->and(entries($owner, ['filter' => ['branch_id' => Branch::query()->sole()->id]])->assertOk()->json('meta.total'))->toBe(0);
});

// PK-06-P3-06: the partner on journal lines (V-15).

/**
 * Customer C-001 on 1107 (so 1107 becomes a control account) and supplier S-001 on payables (2101).
 *
 * @return array{Partner, Partner}
 */
function parties(): array
{
    return [Partner::factory()->create(['code' => 'C-001', 'name' => 'شركة النور', 'receivable_account_id' => Books::acc('1107')->id]),
        Partner::factory()->supplier()->create(['code' => 'S-001', 'name' => 'مورد الشمال'])];
}

/**
 * An ILS line naming $partner.
 *
 * @return array<string, mixed>
 */
function partnerLine(string $account, string $debit, string $credit, ?Partner $partner): array
{
    return Books::line($account, $debit, $credit, ['partner_id' => $partner?->id]);
}

it('V-15 asks for the partner on control accounts', function () {
    $owner = Books::company();
    [$customer, $supplier] = parties();

    // A line on receivables with no partner.
    refusedOn(save($owner, body([Books::line('1102', '100.00'), Books::line('4202', '0', '100.00')])), 'partner_required', 'lines.0.partner_id');
    // A line on receivables naming a supplier whose control account is payables.
    refusedOn(save($owner, body([partnerLine('1102', '100.00', '0', $supplier), Books::line('4202', '0', '100.00')])), 'partner_account_mismatch', 'lines.0.partner_id');
    // A partner on a line whose account is not a control account.
    refusedOn(save($owner, body([Books::line('5201', '100.00'), partnerLine('4202', '0', '100.00', $customer)])), 'partner_account_mismatch', 'lines.1.partner_id');
    // An account a partner names is a control account too; every refused field is named at once, the shared code kept.
    $all = save($owner, body([Books::line('1107', '10.00'), partnerLine('1102', '10.00', '0', $customer), Books::line('2101', '0', '20.00')]));
    refusedOn($all, 'validation_failed', 'lines.0.partner_id');
    expect(array_keys((array) $all->json('errors')))->toBe(['lines.0.partner_id', 'lines.1.partner_id', 'lines.2.partner_id'])
        ->and($all->json('errors')['lines.2.partner_id'][0])->toBe(__('errors.partner_required', [], 'ar'));
    // A line whose account was refused is not judged for its partner; another company's partner does not exist.
    $inactive = Books::acc('1102');
    $inactive->forceFill(['is_active' => false])->save();
    $refused = save($owner, body([Books::line('1102', '5.00'), Books::line('4202', '0', '5.00')]));
    refusedOn($refused, 'account_inactive', 'lines.0.account_id');
    expect(array_keys((array) $refused->json('errors')))->toBe(['lines.0.account_id']);
    $inactive->forceFill(['is_active' => true])->save();
    expect(JournalEntry::count())->toBe(0);

    // Each line on its partner's own account: saved, posted, and shown with the partner.
    $id = save($owner, body([partnerLine('1107', '100.00', '0', $customer), partnerLine('2101', '0', '60.00', $supplier), Books::line('4202', '0', '40.00')]))
        ->assertCreated()->json('data.id');
    $posted = post($owner, $id)->assertOk();
    expect($posted->json('data.lines.0.partner'))->toBe(['id' => $customer->id, 'code' => 'C-001', 'name' => 'شركة النور'])
        ->and($posted->json('data.lines.0.account.is_control'))->toBeTrue()
        ->and($posted->json('data.lines.1.partner.code'))->toBe('S-001')
        ->and($posted->json('data.lines.2.partner'))->toBeNull()
        ->and($posted->json('data.lines.2.account.is_control'))->toBeFalse()
        ->and(JournalLine::query()->where('journal_entry_id', $id)->orderBy('line_no')->pluck('partner_id')->all())->toBe([$customer->id, $supplier->id, null]);
    // The form refuses another company's partner, or a partner that does not exist, before the service.
    refusedOn(save($owner, body([Books::line('1107', '1.00', '0', ['partner_id' => 999999]), Books::line('4202', '0', '1.00')])), 'validation_failed', 'lines.0.partner_id');
});

it('V-15 postNew checks the partner too', function () {
    Books::company();
    [$customer, $supplier] = parties();
    $opening = fn (array $lines) => Books::posting()->postNew(new EntryData(JournalEntryType::Opening, '2026-01-01', 'أرصدة افتتاحية', $lines));

    Books::refused(fn () => $opening([Books::line('1102', '100.00'), Books::line('3101', '0', '100.00')]), 'partner_required', 'lines.0.partner_id');
    Books::refused(fn () => $opening([partnerLine('2101', '100.00', '0', $customer), Books::line('3101', '0', '100.00')]), 'partner_account_mismatch', 'lines.0.partner_id');
    Books::refused(fn () => $opening([Books::line('1101', '100.00'), partnerLine('3101', '0', '100.00', $supplier)]), 'partner_account_mismatch', 'lines.1.partner_id');
    // A partner that does not exist is refused, not written.
    Books::refused(fn () => $opening([Books::line('1107', '100.00', '0', ['partner_id' => 999999]), Books::line('3101', '0', '100.00')]), 'validation_failed', 'lines.0.partner_id');

    // A switched-off partner on a document's or the import's entry is taken: only a manual line refuses it.
    $customer->forceFill(['is_active' => false])->save();
    $entry = $opening([partnerLine('1107', '100.00', '0', $customer), Books::line('3101', '0', '100.00')]);
    expect(JournalLine::query()->where('journal_entry_id', $entry->id)->where('line_no', 1)->value('partner_id'))->toBe($customer->id);
});

it('V-15 a switched-off partner cannot be named on a manual line', function () {
    $owner = Books::company();
    [$customer] = parties();
    $lines = [partnerLine('1107', '100.00', '0', $customer), Books::line('4202', '0', '100.00')];
    $draft = save($owner, body($lines))->assertCreated()->json('data.id');

    $customer->forceFill(['is_active' => false])->save();

    refusedOn(save($owner, body($lines)), 'validation_failed', 'lines.0.partner_id');
    // A draft saved before the switch is refused at posting, and stays a draft.
    refusedOn(post($owner, $draft), 'validation_failed', 'lines.0.partner_id');
    expect(JournalEntry::query()->whereKey($draft)->sole()->status->value)->toBe('draft');
});

it('a PK-05 entry on receivables with no partner can still be reversed', function () {
    $owner = Books::company();
    [$customer] = parties();
    // PK-05 booked lines on receivables with no partner; posting refuses one now, so the line is moved there by raw SQL.
    $old = Books::moveLine(Books::posting()->post(Books::draft([Books::line('1106', '300.00'), Books::line('4202', '0', '300.00')])), 1, '1102');

    $reversal = reverse($owner, $old->id)->assertCreated();
    expect($reversal->json('data.lines.0.account.code'))->toBe('1102')
        ->and($reversal->json('data.lines.0.credit'))->toBe('300.0000')
        ->and($reversal->json('data.lines.0.partner'))->toBeNull();

    // A reversal copies each line's partner.
    $named = Books::posting()->post(Books::draft([partnerLine('1107', '80.00', '0', $customer), Books::line('4202', '0', '80.00')]));
    $customer->forceFill(['is_active' => false])->save(); // switched off since: the reversal is never refused
    $back = reverse($owner, $named->id)->assertCreated();
    expect(JournalLine::query()->where('journal_entry_id', $back->json('data.id'))->orderBy('line_no')->pluck('partner_id')->all())->toBe([$customer->id, null]);
});

it('filter[partner_id] lists the entries with a line naming the party', function () {
    Books::company('owner@other.test');
    $theirs = Partner::factory()->create(['code' => 'C-009']);
    $owner = Books::company();
    [$customer, $supplier] = parties();
    $sale = Books::posting()->post(Books::draft([partnerLine('1107', '100.00', '0', $customer), Books::line('4202', '0', '100.00')]));
    $draft = Books::draft([partnerLine('1107', '5.00', '0', $customer), Books::line('4202', '0', '5.00')]);
    Books::posting()->post(Books::draft([Books::line('5201', '40.00'), partnerLine('2101', '0', '40.00', $supplier)]));
    booked();

    expect(array_column(entries($owner, ['filter' => ['partner_id' => $customer->id]])->assertOk()->json('data'), 'id'))->toBe([$sale->id, $draft->id])
        ->and(array_column(entries($owner, ['filter' => ['partner_id' => $customer->id, 'status' => 'posted']])->json('data'), 'id'))->toBe([$sale->id])
        ->and(entries($owner, ['filter' => ['partner_id' => '']])->json('meta.total'))->toBe(4);
    refusedOn(entries($owner, ['filter' => ['partner_id' => $theirs->id]]), 'validation_failed', 'filter.partner_id');
    // The export takes the same filter.
    actingAs($owner)->getJson('/api/v1/journal-entries/export?'.http_build_query(['format' => 'xlsx', 'filter' => ['partner_id' => $theirs->id]]))
        ->assertUnprocessable()->assertJsonValidationErrors('filter.partner_id');
});

// PK-06-P6-01: V-15 from the doors the cases above leave out: the service, PUT, the post of a draft gone wrong, a document's
// entry and its reversal, the model and raw SQL, and a party saved while an entry is posted.

/** A saved document of $table, the source of a document's entry. */
function document(string $table, int $id): Model
{
    $source = (new class extends Model {})->setTable($table)->forceFill(['id' => $id]);
    $source->exists = true;

    return $source;
}

it('V-15 refuses at the draft, the post and postNew', function () {
    Books::company('owner@other.test');
    $theirs = Partner::factory()->create(['code' => 'C-009']);
    $owner = Books::company();
    [$customer, $supplier] = parties();
    $against = Books::line('4202', '0', '100.00');
    $refused = [
        'partner_required' => [Books::line('1102', '100.00'), Books::line('1107', '100.00'), Books::line('2101', '100.00')],
        'partner_account_mismatch' => [partnerLine('1107', '100.00', '0', $supplier), partnerLine('1102', '100.00', '0', $customer), partnerLine('5201', '100.00', '0', $customer)],
        'validation_failed' => [partnerLine('1102', '100.00', '0', $theirs)],
    ];

    // The draft, a new one and an edit, by the service on its own and by PUT; the draft keeps its lines.
    $draft = Books::draft([partnerLine('1107', '100.00', '0', $customer), $against]);
    foreach ($refused as $code => $lines) {
        foreach ($lines as $line) {
            Books::refused(fn () => Books::draft([$line, $against]), $code, 'lines.0.partner_id');
            Books::refused(fn () => Books::posting()->saveDraft(Books::head(), [$line, $against], $draft), $code, 'lines.0.partner_id');
            refusedOn(save($owner, body([$line, $against]), $draft->id), $code, 'lines.0.partner_id');
            // A document's entry, on either side.
            foreach ([JournalEntryType::SalesInvoice, JournalEntryType::PurchaseInvoice] as $type) {
                Books::refused(fn () => Books::posting()->postNew(new EntryData($type, '2026-03-10', 'فاتورة', [$line, $against], source: document('invoices', 7))),
                    $code, 'lines.0.partner_id');
            }
        }
    }
    expect($draft->lines()->orderBy('line_no')->pluck('partner_id')->all())->toBe([$customer->id, null]);

    // Drafts that were right when saved: a party now names 1106, and C-001 moved there from 1107.
    $unnamed = Books::draft([Books::line('1106', '100.00'), $against]);
    $form = ['code' => 'C-001', 'name' => 'شركة النور', 'is_customer' => true, 'is_supplier' => false, 'receivable_account_id' => Books::acc('1106')->id];
    app(PartnerService::class)->update($customer, $form);
    foreach ([[$unnamed, 'partner_required'], [$draft, 'partner_account_mismatch']] as [$entry, $code]) {
        Books::refused(fn () => Books::posting()->post($entry), $code, 'lines.0.partner_id');
        refusedOn(post($owner, $entry->id), $code, 'lines.0.partner_id');
        expect($entry->refresh()->status->value)->toBe('draft')->and($entry->number)->toBeNull();
    }
});

it('V-15 a reversal copies the original\'s partner', function () {
    Books::company();
    [$customer, $supplier] = parties();
    $lines = [partnerLine('1107', '100.00', '0', $customer), partnerLine('2101', '0', '60.00', $supplier), Books::line('4202', '0', '40.00')];
    $opening = Books::posting()->postNew(new EntryData(JournalEntryType::Opening, '2026-03-10', 'أرصدة افتتاحية', $lines));
    $invoice = Books::posting()->postNew(new EntryData(JournalEntryType::SalesInvoice, '2026-03-10', 'فاتورة مبيعات', $lines, source: document('invoices', 7)));

    // Both parties switched off since: neither the journal's reversal nor the document's is refused.
    foreach ([$customer, $supplier] as $party) {
        app(PartnerService::class)->deactivate($party);
    }
    $reversals = [Books::posting()->reverse($opening, '2026-03-10', 'عكس'),
        Books::posting()->reverseForDocument($invoice, '2026-03-20', 'عكس', document('invoices', 8))];

    foreach ($reversals as $reversal) {
        expect($reversal->lines()->orderBy('line_no')->get()->map->only(['account_id', 'partner_id', 'debit', 'credit'])->all())->toBe([
            ['account_id' => Books::acc('1107')->id, 'partner_id' => $customer->id, 'debit' => '0.0000', 'credit' => '100.0000'],
            ['account_id' => Books::acc('2101')->id, 'partner_id' => $supplier->id, 'debit' => '60.0000', 'credit' => '0.0000'],
            ['account_id' => Books::acc('4202')->id, 'partner_id' => null, 'debit' => '40.0000', 'credit' => '0.0000'],
        ]);
    }
});

it('V-15 the database refuses a new line naming another company\'s partner', function () {
    Books::company('owner@other.test');
    $theirs = Partner::factory()->create(['code' => 'C-009']);
    Books::company();
    $draft = Books::draft([Books::line('1101', '100.00')]);
    $line = ['journal_entry_id' => $draft->id, 'line_no' => 2, 'account_id' => Books::acc('1102')->id, 'partner_id' => $theirs->id,
        'currency_id' => Books::cur('ILS')->id, 'exchange_rate' => '1', 'debit' => '0', 'credit' => '100', 'base_debit' => '0', 'base_credit' => '0'];

    // The model inside the guard, past PostingService's checks, and raw SQL. (A raw update: PartnerModelTest.)
    expect(fn () => JournalWriteGuard::run(fn () => (new JournalLine)->forceFill($line)->save()))->toThrow(QueryException::class, 'journal_lines_tenant_id_partner_id_foreign')
        ->and(fn () => DB::table('journal_lines')->insert(['tenant_id' => $draft->tenant_id, ...$line]))->toThrow(QueryException::class, 'journal_lines_tenant_id_partner_id_foreign')
        ->and($draft->lines()->count())->toBe(1);
});

it('V-15 a draft posted while a party names its account leaves no line without its partner', function () {
    Books::company();
    $draft = Books::draft([Books::line('1106', '100.00'), Books::line('4202', '0', '100.00')]);
    $later = Books::draft([Books::line('1107', '100.00'), Books::line('4202', '0', '100.00')]);
    $name = fn () => app(PartnerService::class)->create(['code' => 'C-001', 'name' => 'شركة النور', 'is_customer' => true,
        'is_supplier' => false, 'receivable_account_id' => Books::acc('1106')->id]);

    Books::crowd($later);

    // The post first, kept open 1,500 ms: the party's save waits for it, then finds a booked line on 1106 with no partner.
    [$posted, $waited] = Probe::beside('post', [(string) $draft->id],
        fn () => Books::refused($name, 'validation_failed', 'receivable_account_id'));
    expect($posted)->toBe('posted JV-2026-00001')->and($waited)->toBeGreaterThan(200)->and(Partner::count())->toBe(0);

    // The party first, kept open 1,500 ms: the post waits for it, then reads 1107 as a control account.
    [$created, $waited] = Probe::beside('create-partner', ['C-002', '1107'],
        fn () => Books::refused(fn () => Books::posting()->post($later), 'partner_required', 'lines.0.partner_id'));
    expect($created)->toStartWith('created ')->and($waited)->toBeGreaterThan(200)
        ->and($later->refresh()->status->value)->toBe('draft');
});

it('V-15 a post a deadlock rolled back reads the control accounts again', function () {
    Books::company();
    $party = Partner::factory()->create();
    $draft = Books::draft([Books::line('1106', '100.00'), Books::line('4202', '0', '100.00')]);
    config(['database.connections.elsewhere' => config('database.connections.'.DB::getDefaultConnection())]);
    $attempts = 0;
    Event::listen('eloquent.updated: '.JournalLine::class, function () use (&$attempts, $party) {
        if (++$attempts === 1) {
            // Another request makes 1106 the party's account and commits; then MySQL rolls this attempt back.
            DB::connection('elsewhere')->table('partners')->where('id', $party->id)->update(['receivable_account_id' => Books::acc('1106')->id]);
            throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    Books::refused(fn () => Books::posting()->post($draft), 'partner_required', 'lines.0.partner_id');
    expect($attempts)->toBe(1)->and($draft->refresh()->status->value)->toBe('draft');
});

// PK-07-P3-08: the number of the document behind an entry (S2-07, "المستند المصدر").

it('source_number names the invoice of an entry, and is null without one', function () {
    $owner = Books::company();
    [$customer, $supplier] = [Partner::factory()->customer()->create(), Partner::factory()->supplier()->create()];
    $approve = fn (Invoice $draft) => Books::invoices()->approve($draft);
    $sale = $approve(Books::invoice('sales', $customer, [Books::item('4101', '100.00')]));
    $purchase = $approve(Books::invoice('purchase', $supplier, [Books::item('5201', '80.00')], ['reference' => 'S-77']));
    $documents = [[$sale, 'SI-2026-00001'], [$purchase, 'PI-2026-00001'],
        [$approve(Books::returnOf($sale, [1 => '1'])), 'SR-2026-00001'], [$approve(Books::returnOf($purchase, [1 => '1'])), 'PR-2026-00001']];
    $source = function (int $id) use ($owner) {
        $data = (array) actingAs($owner)->getJson("/api/v1/journal-entries/{$id}")->assertOk()->json('data');

        return [$data['source_type'], $data['source_id'], $data['source_number']];
    };

    foreach ($documents as [$document, $number]) {
        expect($source((int) $document->journal_entry_id))->toBe(['invoices', $document->id, $number]);
    }

    // A draft, a manual entry, its reversal and an opening entry have no document.
    $draft = Books::draft([Books::line('1101', '5.00'), Books::line('3101', '0', '5.00')]);
    $manual = booked();
    $reversal = reverse($owner, $manual->id)->assertCreated()->assertJsonPath('data.source_number', null)->json('data.id');
    $opening = Books::posting()->postNew(new EntryData(JournalEntryType::Opening, '2026-03-10', 'أرصدة افتتاحية',
        [Books::line('1101', '30.00'), Books::line('3101', '0', '30.00')]));
    foreach ([$draft->id, $manual->id, $reversal, $opening->id] as $id) {
        expect($source($id))->toBe([null, null, null]);
    }

    // A closing entry's source is its year, not the invoice that has the year's id.
    $year = FiscalYear::query()->sole();
    expect($year->id)->toBe($sale->id);
    $closing = Books::posting()->postClosing($year, [Books::line('4101', '1.00'), Books::line('3103', '0', '1.00')]);
    expect($source($closing->id))->toBe(['fiscal_years', $year->id, null]);
});

it('source_number never names another company\'s invoice', function () {
    Books::company('owner@other.test');
    $theirs = Books::invoices()->approve(Books::invoice('sales', Partner::factory()->customer()->create(), [Books::item('4101', '100.00')]));
    $owner = Books::company();

    // An entry of this company whose source is the other's invoice, as no service writes it.
    $entry = Books::posting()->postNew(new EntryData(JournalEntryType::SalesInvoice, '2026-03-10', 'فاتورة مبيعات',
        [Books::line('1101', '50.00'), Books::line('4101', '0', '50.00')], source: $theirs));
    actingAs($owner)->getJson("/api/v1/journal-entries/{$entry->id}")->assertOk()->assertJsonPath('data.source_id', $theirs->id)
        ->assertJsonPath('data.source_number', null);
});

it('a list of invoices\' entries takes at most 3 queries too', function () {
    Books::company();
    $customer = Partner::factory()->customer()->create();
    $ids = array_map(fn () => Books::invoices()->approve(Books::invoice('sales', $customer, [Books::item('4101', '1.00')]))->id, range(1, 6));

    DB::flushQueryLog();
    DB::enableQueryLog();
    $list = app(JournalEntryList::class);
    $rows = JournalEntryListResource::collection($list->page(['sort' => '-entry_date', 'page' => 1, 'per_page' => 25])->items())->resolve();
    $list->currencyCode();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    // The row gives the source's type and id; its description names the document, and the entry itself gives source_number (S2-05, S2-07).
    expect($queries)->toBeLessThanOrEqual(3)->and(array_column($rows, 'source_id'))->toEqualCanonicalizing($ids)
        ->and($rows[0])->not->toHaveKey('source_number')
        ->and(array_column($rows, 'description'))->toContain('فاتورة مبيعات SI-2026-00001');
});
