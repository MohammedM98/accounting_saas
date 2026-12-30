<?php

namespace Tests\Feature\Trade\Invoices;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;
use Tests\Support\Locks;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
| The draft endpoints of S3-06 and S3-08, the preview (docs/packages/PK-07.md section 1, PK-07-P3-03) and the approval
| (PK-07-P3-04): POST, GET {id}, PUT and DELETE /api/v1/invoices, POST /api/v1/invoices/preview and POST {id}/approve, through
| InvoiceService only. The Form Requests check the shape (the Amount rule, the company's rows by id);
| the line rules answer from the service on items.n.field, the date's year and period on invoice_date.
| The company of section 2: the seeded chart (Books), VAT16, customer C-001 (credit limit 1,000.00,
| payment terms 30 days), suppliers S-001 and S-002, signed in as its owner.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
    Partner::factory()->customer()->create(['code' => 'C-001', 'credit_limit' => '1000.00', 'payment_terms_days' => 30]);
    Partner::factory()->supplier()->create(['code' => 'S-001']);
    Partner::factory()->supplier()->create(['code' => 'S-002']);
});

afterEach(fn () => app(TenantContext::class)->clear());

function owner(): User
{
    return User::query()->where('email', 'owner@amal.test')->firstOrFail();
}

function party(string $code): Partner
{
    return Partner::query()->where('code', $code)->firstOrFail();
}

function vat(): int
{
    return Tax::query()->where('code', 'VAT16')->firstOrFail()->id;
}

/**
 * One line: $quantity × $price on $account with VAT16.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function line(string $account, string $quantity = '1', string $price = '1000.00', array $with = []): array
{
    return [...['description' => 'بند', 'account_id' => Books::acc($account)->id, 'cost_center_id' => null, 'quantity' => $quantity,
        'unit_price' => $price, 'discount_amount' => '0', 'tax_id' => vat()], ...$with];
}

/**
 * A sales invoice of C-001 in ILS dated 10/03/2026 with one line 1 × 1,000.00 on 4101 and VAT16.
 *
 * @param  array<string, mixed>  $with
 * @param  list<array<string, mixed>>|null  $items
 * @return array<string, mixed>
 */
function body(array $with = [], ?array $items = null): array
{
    return [...['type' => 'sales', 'partner_id' => party('C-001')->id, 'invoice_date' => '2026-03-10', 'due_date' => null,
        'currency_id' => Books::cur('ILS')->id, 'exchange_rate' => null, 'prices_include_tax' => false, 'branch_id' => null,
        'reference' => null, 'notes' => null, 'items' => $items ?? [line('4101')]], ...$with];
}

/**
 * A purchase of S-001: one line 1 × 500.00 on 5101 with VAT16.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function buying(array $with = []): array
{
    return body(['type' => 'purchase', 'partner_id' => party('S-001')->id, ...$with], [line('5101', '1', '500.00')]);
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function save(array $body, ?int $id = null, ?User $user = null): TestResponse
{
    Auth::forgetGuards();
    $as = actingAs($user ?? owner());

    return $id === null ? $as->postJson('/api/v1/invoices', $body) : $as->putJson("/api/v1/invoices/{$id}", $body);
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function preview(array $body): TestResponse
{
    Auth::forgetGuards();

    return actingAs(owner())->postJson('/api/v1/invoices/preview', $body);
}

/** @return TestResponse<Response> */
function show(int $id, ?User $user = null): TestResponse
{
    Auth::forgetGuards();

    return actingAs($user ?? owner())->getJson("/api/v1/invoices/{$id}");
}

/** @return TestResponse<Response> */
function remove(int $id): TestResponse
{
    Auth::forgetGuards();

    return actingAs(owner())->deleteJson("/api/v1/invoices/{$id}");
}

/**
 * Expects a 422 with $code whose errors hold $fields, and nothing written.
 *
 * @param  TestResponse<Response>  $response
 * @param  list<string>  $fields
 */
function refused(TestResponse $response, string $code, array $fields, int $status = 422): void
{
    $response->assertStatus($status)->assertJsonPath('code', $code);
    foreach ($fields as $field) {
        expect(array_keys((array) $response->json('errors')))->toContain($field);
    }
}

/** @return TestResponse<Response> */
function approve(int $id, ?User $user = null): TestResponse
{
    Auth::forgetGuards();

    return actingAs($user ?? owner())->postJson("/api/v1/invoices/{$id}/approve");
}

/** A sales invoice of C-001 with one line of $quantity × 100.00 on 4101 with VAT16, saved and approved through the API. */
function approvedInvoice(string $quantity = '5'): Invoice
{
    $id = save(body(items: [line('4101', $quantity, '100.00')]))->assertCreated()->json('data.id');
    approve($id)->assertOk();

    return Invoice::query()->whereKey($id)->sole();
}

/**
 * What an approval writes: entries, lines, audit rows, and the next SI, PI and JV numbers of 2026.
 *
 * @return list<int>
 */
function booked(): array
{
    $next = fn (string $type) => (int) DocumentSequence::query()->where('document_type', $type)->where('series', '2026')->value('next_number');

    return [JournalEntry::count(), JournalLine::count(), AuditLog::count(), $next('sales_invoice'), $next('purchase_invoice'), $next('journal_entry')];
}

/**
 * Expects the approval of draft $id refused with $code on $fields, the draft as it was and nothing booked.
 *
 * @param  list<string>  $fields
 */
function refusedApproval(int $id, string $code, array $fields, int $status = 422): void
{
    $row = fn () => (array) DB::table('invoices')->where('id', $id)->first();
    $items = fn () => DB::table('invoice_items')->where('invoice_id', $id)->orderBy('id')->get()->all();
    [$before, $lines, $books] = [$row(), $items(), booked()];
    refused(approve($id), $code, $fields, $status);
    expect($row())->toBe($before)->and($items())->toEqual($lines)->and(booked())->toBe($books);
}

/**
 * The entry's lines, each [account code, debit, credit, base debit, base credit].
 *
 * @return list<array<int, string>>
 */
function entryLines(Invoice $invoice): array
{
    $codes = DB::table('accounts')->pluck('code', 'id');

    return array_values(JournalLine::query()->where('journal_entry_id', $invoice->journal_entry_id)->orderBy('line_no')->get()
        ->map(fn (JournalLine $line) => [(string) $codes[$line->account_id], $line->debit, $line->credit, $line->base_debit, $line->base_credit])->all());
}

it('V-20 refuses empty invoices and bad lines', function () {
    refused(save(body(items: [])), 'invoice_lines_invalid', ['items']);
    refused(save(body(items: [line('4101', '0')])), 'invoice_lines_invalid', ['items.0.quantity']);
    refused(save(body(items: [line('4101', '1', '-1')])), 'invoice_lines_invalid', ['items.0.unit_price']);
    // 10 × 50.00 with a discount of 600.00 is above the line (section 2).
    refused(save(body(items: [line('4101', '10', '50.00', ['discount_amount' => '600.00'])])), 'invoice_lines_invalid', ['items.0.discount_amount']);
    // 250 lines are more than an entry holds (decision 152 (2)), refused before a line is read.
    refused(save(body(items: array_fill(0, 250, line('4101')))), 'invoice_lines_invalid', ['items']);
    // The shape: an amount sent as a number, a quantity of five decimals, a line with no account or no description.
    refused(save(body(items: [line('4101', '1', '10.00', ['unit_price' => 10.5])])), 'invalid_amount', ['items.0.unit_price']);
    refused(save(body(items: [line('4101', '1.00001')])), 'invalid_amount', ['items.0.quantity']);
    refused(save(body(items: [line('4101', '1', '10.00', ['account_id' => null])])), 'validation_failed', ['items.0.account_id']);
    refused(save(body(items: [line('4101', '1', '10.00', ['description' => ''])])), 'validation_failed', ['items.0.description']);

    expect(Invoice::count())->toBe(0);
    // A line of 10 × 50.00 with a discount of 50.00 reads 450.00, 72.00 and 522.00.
    save(body(items: [line('4101', '10', '50.00', ['discount_amount' => '50.00'])]))->assertCreated()
        ->assertJsonPath('data.items.0.line_subtotal', '450.0000')->assertJsonPath('data.items.0.tax_amount', '72.0000')
        ->assertJsonPath('data.items.0.line_total', '522.0000')->assertJsonPath('data.items.0.discount_amount', '50.0000');
});

it('V-21 needs an active customer for sales and an active supplier for purchases', function () {
    refused(save(body(['partner_id' => party('S-001')->id])), 'partner_kind_mismatch', ['partner_id']);
    refused(save(buying(['partner_id' => party('C-001')->id])), 'partner_kind_mismatch', ['partner_id']);
    party('C-001')->forceFill(['is_active' => false])->save();
    refused(save(body()), 'partner_kind_mismatch', ['partner_id']);
    // A party id of another company is no row of this one.
    $other = app(RegistrationService::class)->register(['name' => 'شركة أخرى', 'base_currency_code' => 'ILS'],
        ['name' => 'رامي', 'email' => 'owner@other.test', 'password' => 'other2026pass']);
    $foreign = app(TenantContext::class)->run((int) $other->tenant_id, fn () => Partner::factory()->customer()->create()->id);
    app(TenantContext::class)->set((int) owner()->tenant_id);
    refused(save(body(['partner_id' => $foreign])), 'validation_failed', ['partner_id']);

    save(buying())->assertCreated()->assertJsonPath('data.partner.id', party('S-001')->id);
});

it('V-22 refuses a due date before the invoice date', function () {
    refused(save(body(['due_date' => '2026-03-09'])), 'due_date_before_invoice', ['due_date']);
    refused(save(body(['due_date' => '10/03/2026'])), 'validation_failed', ['due_date']);

    save(body(['due_date' => '2026-03-10']))->assertCreated()->assertJsonPath('data.due_date', '2026-03-10');
});

it('V-23 ignores client totals and calculates its own', function () {
    $sent = body(['total' => '1.0000', 'subtotal' => '1.0000', 'tax_total' => '0', 'base_total' => '1.0000', 'status' => 'approved',
        'number' => 'SI-2026-09999'], [line('4101', '3', '333.33', ['line_total' => '1.0000', 'tax_rate' => '50'])]);

    $saved = save($sent)->assertCreated();
    expect($saved->json('data'))->toMatchArray(['status' => 'draft', 'number' => null, 'subtotal' => '999.9900', 'tax_total' => '160.0000',
        'total' => '1159.9900', 'base_total' => '1159.9900'])
        ->and($saved->json('data.items.0.tax_rate'))->toBe('16.0000')->and($saved->json('data.items.0.line_total'))->toBe('1159.9900');
    expect(preview($sent)->assertOk()->json('data'))->toMatchArray(['subtotal' => '999.9900', 'tax_total' => '160.0000', 'total' => '1159.9900']);

    // Tax-inclusive prices: 1 × 116.00 reads 100.00, 16.00 and 116.00.
    $inclusive = preview(body(['prices_include_tax' => true], [line('4101', '1', '116.00')]))->assertOk();
    expect($inclusive->json('data.items.0'))->toMatchArray(['line_no' => 1, 'tax_rate' => '16.0000', 'line_subtotal' => '100.0000',
        'tax_amount' => '16.0000', 'line_total' => '116.0000']);
});

it('V-26 refuses the same supplier number twice', function () {
    save(buying(['reference' => 'F-889']))->assertCreated();

    refused(save(buying(['reference' => 'F-889'])), 'supplier_reference_taken', ['reference']);
    save(buying(['reference' => 'F-889', 'partner_id' => party('S-002')->id]))->assertCreated()->assertJsonPath('data.reference', 'F-889');
    // A reference is a purchase's only.
    refused(save(body(['reference' => 'F-890'])), 'validation_failed', ['reference']);
});

it('V-24 refuses to edit or delete an approved invoice', function () {
    $draft = save(body())->assertCreated()->json('data.id');
    save(body(['notes' => 'معدلة'], [line('4101', '2', '100.00')]), $draft)->assertOk()
        ->assertJsonPath('data.notes', 'معدلة')->assertJsonPath('data.total', '232.0000')->assertJsonCount(1, 'data.items');
    show($draft)->assertOk()->assertJsonPath('data.can.update', true)->assertJsonPath('data.can.delete', true)->assertJsonPath('data.can.approve', true);
    remove($draft)->assertOk();
    expect(Invoice::query()->find($draft))->toBeNull()->and(InvoiceItem::count())->toBe(0);
    show($draft)->assertNotFound();

    // An approved invoice is never changed.
    $approved = approvedInvoice();
    save(body(), $approved->id)->assertStatus(409)->assertJsonPath('code', 'document_not_draft');
    remove($approved->id)->assertStatus(409)->assertJsonPath('code', 'document_not_draft');
    show($approved->id)->assertOk()->assertJsonPath('data.can.update', false)->assertJsonPath('data.can.delete', false)
        ->assertJsonPath('data.can.approve', false)->assertJsonPath('data.total', '580.0000');
    expect(InvoiceItem::query()->where('invoice_id', $approved->id)->count())->toBe(1);
});

it('V-24 refuses to edit or delete an invoice approved through POST …/approve', function () {
    $id = save(body())->assertCreated()->json('data.id');
    approve($id)->assertOk()->assertJsonPath('data.can.update', false)->assertJsonPath('data.can.approve', false);
    [$row, $items, $books] = [DB::table('invoices')->find($id), DB::table('invoice_items')->get()->all(), booked()];

    // An edit, a delete and a second approval: each is refused and changes nothing.
    save(body(['notes' => 'بعد الاعتماد']), $id)->assertStatus(409)->assertJsonPath('code', 'document_not_draft');
    remove($id)->assertStatus(409)->assertJsonPath('code', 'document_not_draft');
    approve($id)->assertStatus(409)->assertJsonPath('code', 'document_not_draft');
    expect(DB::table('invoices')->find($id))->toEqual($row)->and(DB::table('invoice_items')->get()->all())->toEqual($items)
        ->and(booked())->toBe($books);

    // Its entry is reversed through the document only (V-16).
    Auth::forgetGuards();
    actingAs(owner())->postJson('/api/v1/journal-entries/'.DB::table('journal_entries')->value('id').'/reverse',
        ['entry_date' => '2026-03-20', 'description' => 'عكس'])->assertStatus(409)->assertJsonPath('code', 'reverse_through_document');
});

it('approves SI-2026-00001 with its entry and audits it', function () {
    $id = save(body())->assertCreated()->json('data.id');
    $last = (int) AuditLog::query()->max('id');

    expect(approve($id)->assertOk()->json('data'))->toMatchArray(['id' => $id, 'number' => 'SI-2026-00001', 'status' => 'approved',
        'subtotal' => '1000.0000', 'tax_total' => '160.0000', 'total' => '1160.0000', 'base_total' => '1160.0000', 'open_balance' => '1160.0000']);

    $invoice = Invoice::query()->whereKey($id)->sole();
    $entry = JournalEntry::query()->sole();
    expect($invoice->journal_entry_id)->toBe($entry->id)->and($invoice->approved_by)->toBe(owner()->id)->and($invoice->approved_at)->not->toBeNull()
        ->and($entry->only(['number', 'type', 'status', 'description', 'reference', 'source_type', 'source_id', 'total_debit', 'total_credit']))
        ->toBe(['number' => 'JV-2026-00001', 'type' => JournalEntryType::SalesInvoice, 'status' => JournalEntryStatus::Posted,
            'description' => 'فاتورة مبيعات SI-2026-00001', 'reference' => null, 'source_type' => 'invoices', 'source_id' => $id,
            'total_debit' => '1160.0000', 'total_credit' => '1160.0000'])
        ->and($entry->entry_date->toDateString())->toBe('2026-03-10')
        ->and(entryLines($invoice))->toBe([['1102', '1160.0000', '0.0000', '1160.0000', '0.0000'], ['4101', '0.0000', '1000.0000', '0.0000', '1000.0000'],
            ['2103', '0.0000', '160.0000', '0.0000', '160.0000']])
        ->and($entry->lines()->pluck('partner_id')->all())->toBe([party('C-001')->id, null, null]);

    // One audit row of the approval on the invoice, with its number and state; its unchanged line leaves none.
    $logs = AuditLog::query()->where('id', '>', $last)->get();
    $log = $logs->where('auditable_type', 'invoices')->sole();
    expect($log->event)->toBe('approved')->and($log->auditable_id)->toBe($id)
        ->and($log->new_values)->toMatchArray(['status' => 'approved', 'number' => 'SI-2026-00001', 'journal_entry_id' => $entry->id])
        ->and($logs->where('auditable_type', 'invoice_items')->count())->toBe(0);

    // The next one takes the next number, one on invoices.approve only.
    $next = save(body())->assertCreated()->json('data.id');
    approve($next, User::factory()->role('viewer')->create())->assertForbidden();
    approve($next)->assertOk()->assertJsonPath('data.number', 'SI-2026-00002');
});

it('approves PI-2026-00001 with the purchase entry', function () {
    $id = save(buying(['reference' => 'F-889']))->assertCreated()->json('data.id');

    approve($id)->assertOk()->assertJsonPath('data.number', 'PI-2026-00001')->assertJsonPath('data.reference', 'F-889')
        ->assertJsonPath('data.total', '580.0000');
    $entry = JournalEntry::query()->sole();
    expect(entryLines(Invoice::query()->whereKey($id)->sole()))->toBe([['5101', '500.0000', '0.0000', '500.0000', '0.0000'],
        ['1105', '80.0000', '0.0000', '80.0000', '0.0000'], ['2101', '0.0000', '580.0000', '0.0000', '580.0000']])
        ->and($entry->type)->toBe(JournalEntryType::PurchaseInvoice)->and($entry->description)->toBe('فاتورة مشتريات PI-2026-00001')
        ->and($entry->lines()->pluck('partner_id')->all())->toBe([null, null, party('S-001')->id]);
});

it('V-20 refuses to approve a zero total', function () {
    $free = save(body(items: [line('4101', '1', '0')]))->assertCreated()->json('data.id');
    refusedApproval($free, 'invoice_lines_invalid', ['items']);

    // A discount that takes the whole line is a zero total too; a free line beside a priced one is not, and books no line.
    $discounted = save(body(items: [line('4101', '1', '50.00', ['discount_amount' => '50.00'])]))->assertCreated()->json('data.id');
    refusedApproval($discounted, 'invoice_lines_invalid', ['items']);
    $mixed = save(body(items: [line('4102', '1', '0'), line('4101', '1', '100.00')]))->assertCreated()->json('data.id');
    approve($mixed)->assertOk()->assertJsonPath('data.number', 'SI-2026-00001');
    expect(array_column(entryLines(Invoice::query()->whereKey($mixed)->sole()), 0))->toBe(['1102', '4101', '2103']);
});

it('refuses to approve an invoice worth nothing in the base currency', function () {
    // 1.00 at 0.004 is 0.004 ILS, 0.00 on its two places: an entry of zero totals, which the books cannot hold.
    $id = save(body(['currency_id' => Books::cur('USD')->id, 'exchange_rate' => '0.004'], [line('4101', '1', '1.00', ['tax_id' => null])]))
        ->assertCreated()->assertJsonPath('data.base_total', '0.0000')->json('data.id');

    refusedApproval($id, 'invoice_lines_invalid', ['items']);
});

it('an invoice whose prices include tax keeps its totals at approval', function () {
    $id = save(body(['prices_include_tax' => true], [line('4101', '1', '116.00')]))->assertCreated()->json('data.id');

    approve($id)->assertOk()->assertJsonPath('data.subtotal', '100.0000')->assertJsonPath('data.total', '116.0000');
    expect(entryLines(Invoice::query()->whereKey($id)->sole()))->toBe([['1102', '116.0000', '0.0000', '116.0000', '0.0000'],
        ['4101', '0.0000', '100.0000', '0.0000', '100.0000'], ['2103', '0.0000', '16.0000', '0.0000', '16.0000']]);
});

it('approves an invoice of 249 lines in a number of queries that grows with its lines only', function () {
    $id = save(body(items: array_fill(0, 249, line('4101', '1', '10.00'))))->assertCreated()->json('data.id');
    Auth::setUser(owner());

    DB::enableQueryLog();
    $invoice = Books::invoices()->approve(Invoice::query()->whereKey($id)->sole());
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    // A line per item, the tax and the party (decision 152 (2)); PostingService writes each with its guard and its audit row, three queries.
    expect(JournalLine::query()->where('journal_entry_id', $invoice->journal_entry_id)->count())->toBe(251)
        ->and($invoice->total)->toBe('2888.4000')
        ->and($queries)->toBeLessThan(3 * 251 + 60);
});

it('the tax rate is copied again at approval', function () {
    $id = save(body(items: [line('4101'), line('4102', '1', '100.00', ['tax_id' => null])]))->assertCreated()->assertJsonPath('data.total', '1260.0000')->json('data.id');
    Tax::query()->whereKey(vat())->sole()->forceFill(['rate' => '17'])->save();

    $data = approve($id)->assertOk()->json('data');

    expect($data)->toMatchArray(['tax_total' => '170.0000', 'total' => '1270.0000', 'base_total' => '1270.0000'])
        ->and($data['items'][0])->toMatchArray(['tax_rate' => '17.0000', 'tax_amount' => '170.0000', 'line_total' => '1170.0000'])
        ->and(entryLines(Invoice::query()->whereKey($id)->sole())[0])->toBe(['1102', '1270.0000', '0.0000', '1270.0000', '0.0000']);
    // The line whose rate changed leaves its own row; the other none.
    $changed = AuditLog::query()->where('auditable_type', 'invoice_items')->where('event', 'updated')->sole();
    expect($changed->auditable_id)->toBe($data['items'][0]['id'])->and($changed->new_values)->toMatchArray(['tax_rate' => '17.0000']);

    // A tax switched off since is refused on its line.
    $off = save(body())->assertCreated()->json('data.id');
    Tax::query()->whereKey(vat())->sole()->forceFill(['is_active' => false])->save();
    refusedApproval($off, 'validation_failed', ['items.0.tax_id']);
});

it('V-14 is checked again at approval', function () {
    $id = save(body(items: [line('4101'), line('4102')]))->assertCreated()->json('data.id');
    $usd = Books::cur('USD')->id;

    // The line's account, then the party's, then the tax's, limited to USD after the save of an ILS invoice.
    foreach ([['4102', 'items.1.account_id'], ['1102', 'partner_id'], ['2103', 'items.0.tax_id']] as [$code, $field]) {
        DB::table('accounts')->where('id', Books::acc($code)->id)->update(['currency_id' => $usd]);
        refusedApproval($id, 'line_currency_mismatch', [$field]);
        DB::table('accounts')->where('id', Books::acc($code)->id)->update(['currency_id' => null]);
    }

    // The invoice's currency switched off since.
    $foreign = save(body(['currency_id' => $usd, 'exchange_rate' => '3.7055']))->assertCreated()->json('data.id');
    DB::table('currencies')->where('id', $usd)->update(['is_active' => false]);
    refusedApproval($foreign, 'validation_failed', ['currency_id']);

    approve($id)->assertOk();
});

it('an account switched off after the save is refused on its item', function () {
    $id = save(body(items: [line('4101'), line('4102')]))->assertCreated()->json('data.id');
    Books::acc('4102')->forceFill(['is_active' => false])->save();

    refusedApproval($id, 'account_inactive', ['items.1.account_id']);
});

it('an account that became a control account since the save is refused, whatever was read before', function () {
    $id = save(body(['type' => 'purchase', 'partner_id' => party('S-001')->id], [line('1107')]))->assertCreated()->json('data.id');
    $control = app(ControlAccounts::class);
    expect($control->isControl(Books::acc('1107')->id))->toBeFalse(); // read and kept for the request
    DB::table('partners')->where('code', 'S-002')->update(['payable_account_id' => Books::acc('1107')->id]); // another request

    // The service alone, on the instance that has read the old list: the approval reads it again.
    Auth::setUser(owner());
    Books::refused(fn () => Books::invoices()->approve(Invoice::query()->whereKey($id)->sole()), 'validation_failed', 'items.0.account_id');
});

it('V-21 and R-03 are checked again at approval', function () {
    $id = save(body(['invoice_date' => '2026-03-15']))->assertCreated()->json('data.id');
    party('C-001')->forceFill(['is_active' => false])->save();
    refusedApproval($id, 'partner_kind_mismatch', ['partner_id']);
    party('C-001')->forceFill(['is_active' => true])->save();

    Books::lockThrough(3);
    refusedApproval($id, 'period_locked', ['invoice_date'], 409);
});

it('the USD invoice adds a rounding line of 0.01', function () {
    $usd = ['currency_id' => Books::cur('USD')->id, 'exchange_rate' => '3.7055'];
    $id = save(body($usd, array_map(fn (string $price) => line('4101', '1', $price, ['tax_id' => null]), ['33.33', '33.33', '33.34'])))
        ->assertCreated()->json('data.id');

    approve($id)->assertOk()->assertJsonPath('data.total', '100.0000')->assertJsonPath('data.base_total', '370.5500');

    $entry = JournalEntry::query()->sole();
    expect(entryLines(Invoice::query()->whereKey($id)->sole()))->toBe([['1102', '100.0000', '0.0000', '370.5500', '0.0000'],
        ['4101', '0.0000', '33.3300', '0.0000', '123.5000'], ['4101', '0.0000', '33.3300', '0.0000', '123.5000'],
        ['4101', '0.0000', '33.3400', '0.0000', '123.5400'], ['5302', '0.0000', '0.0100', '0.0000', '0.0100']])
        ->and([$entry->total_debit, $entry->total_credit])->toBe(['370.5500', '370.5500'])
        ->and($entry->lines()->pluck('currency_id')->all())->toBe([...array_fill(0, 4, $usd['currency_id']), Books::cur('ILS')->id]);
});

it('an entry posting refuses as a whole is answered on items', function () {
    // The total is 99,999,999,999,999.99 in ILS, the most an amount holds; its lines, each rounded up (1.00 at 1.005 is 1.01), pass it by 0.02.
    // Rounding alone no longer refuses an invoice (decision 165), so the base sum past decimal(18,4) shows it (decision 156).
    $usd = ['currency_id' => Books::cur('USD')->id, 'exchange_rate' => '1.005'];
    $huge = save(body($usd, [line('4101', '1', '99502487562185.04', ['tax_id' => null]), ...array_fill(0, 4, line('4101', '1', '1.00', ['tax_id' => null]))]))
        ->assertCreated()->assertJsonPath('data.base_total', '99999999999999.9900')->json('data.id');

    refusedApproval($huge, 'invalid_amount', ['items']);
});

it('20 lines of 33.33 USD at 3.7055 are approved with 0.09 on the rounding account', function () {
    $usd = ['currency_id' => Books::cur('USD')->id, 'exchange_rate' => '3.7055'];
    $id = save(body($usd, array_fill(0, 20, line('4101', '1', '33.33', ['tax_id' => null]))))->assertCreated()->json('data.id');

    approve($id)->assertOk()->assertJsonPath('data.total', '666.6000')->assertJsonPath('data.base_total', '2470.0900');

    // 666.60 × 3.7055 = 2,470.0863; 33.33 × 3.7055 = 123.504315, and 20 × 123.50 = 2,470.00. The 21 lines allow 0.105 (decision 165).
    $entry = JournalEntry::query()->sole();
    expect(entryLines(Invoice::query()->whereKey($id)->sole()))->toBe([['1102', '666.6000', '0.0000', '2470.0900', '0.0000'],
        ...array_fill(0, 20, ['4101', '0.0000', '33.3300', '0.0000', '123.5000']), ['5302', '0.0000', '0.0900', '0.0000', '0.0900']])
        ->and([$entry->total_debit, $entry->total_credit])->toBe(['2470.0900', '2470.0900'])
        ->and($entry->lines()->get()->last()?->only(['line_no', 'partner_id', 'currency_id', 'exchange_rate']))
        ->toBe(['line_no' => 22, 'partner_id' => null, 'currency_id' => Books::cur('ILS')->id, 'exchange_rate' => '1.00000000'])
        ->and(JournalLine::query()->where('partner_id', party('C-001')->id)->selectRaw('SUM(debit - credit) AS own, SUM(base_debit - base_credit) AS base')->toBase()->first())
        ->toEqual((object) ['own' => '666.6000', 'base' => '2470.0900'])
        ->and(Artisan::call('books:check'))->toBe(0);
});

it('a long invoice in the base currency gets no rounding line', function () {
    $id = save(body(items: array_fill(0, 20, line('4101', '1', '33.33'))))->assertCreated()->json('data.id');

    approve($id)->assertOk()->assertJsonPath('data.base_total', '773.2000'); // 20 × (33.33 + 5.33)
    expect(array_count_values(array_column(entryLines(Invoice::query()->whereKey($id)->sole()), 0)))->toBe(['1102' => 1, '4101' => 20, '2103' => 1]);
});

it('a base total past decimal(18,4) is refused on items, never a 500', function () {
    $usd = ['currency_id' => Books::cur('USD')->id, 'exchange_rate' => '3.7055'];
    refused(save(body($usd, [line('4101', '1', '50000000000000.00', ['tax_id' => null])])), 'invalid_amount', ['items']);
    expect(Invoice::count())->toBe(0);
});

it('an approval takes its locks in decision 94\'s order', function () {
    $id = save(body())->assertCreated()->json('data.id');
    Auth::setUser(owner());

    $locks = Locks::during(fn () => Books::invoices()->approve(Invoice::query()->whereKey($id)->sole()));

    Locks::assertCompanyFirst($locks, 'invoices');
    $tables = array_map(fn (string $sql) => preg_match('/from `(\w+)`/', $sql, $m) === 1 ? $m[1].(str_ends_with($sql, 'for update') ? ' x' : ' s') : '', $locks);
    expect(array_values(array_unique(array_diff($tables, ['cost_centers s']))))
        // Then the new entry's own row, which no other transaction can hold (the models' guard of R-02), and the party's,
        // which the entry's lines hold already (their foreign key).
        ->toBe(['tenants s', 'invoices x', 'fiscal_years s', 'periods x', 'document_sequences x', 'journal_entries x', 'partners s']);
});

it('GET answers the invoice with can, its items with the returned quantities, and its returns', function () {
    $invoice = approvedInvoice('5');
    $line = $invoice->items()->sole();
    $returned = Books::invoices()->approve(Books::returnOf($invoice, [1 => '2']));
    $draft = Books::returnOf($invoice, [1 => '1']);

    $data = show($invoice->id)->assertOk()->json('data');

    expect($data)->toMatchArray(['id' => $invoice->id, 'type' => 'sales', 'number' => 'SI-2026-00001', 'status' => 'approved',
        'invoice_date' => '2026-03-10', 'total' => '580.0000', 'paid_amount' => '0.0000', 'returned_total' => '232.0000',
        'open_balance' => '348.0000', 'is_overdue' => true, 'prices_include_tax' => false])
        ->and($data['partner'])->toMatchArray(['id' => party('C-001')->id, 'code' => 'C-001'])
        ->and($data['currency'])->toMatchArray(['code' => 'ILS', 'decimal_places' => 2])
        ->and($data['can'])->toBe(['update' => false, 'approve' => false, 'delete' => false, 'return' => true, 'settle' => true])
        ->and($data['items'][0])->toMatchArray(['line_no' => 1, 'quantity' => '5.0000', 'returned_quantity' => '2.0000', 'returnable_quantity' => '3.0000',
            'tax_rate' => '16.0000', 'line_total' => '580.0000'])
        ->and($data['items'][0]['account'])->toMatchArray(['code' => '4101'])
        ->and(array_column($data['returns'], 'id'))->toBe([$returned->id, $draft->id])
        ->and($data['returns'][0])->toMatchArray(['number' => 'SR-2026-00001', 'invoice_date' => '2026-03-20', 'total' => '232.0000', 'status' => 'approved']);

    // A draft has no open balance and nothing returnable; a viewer reads it with every action false.
    $draftId = save(body())->assertCreated()->json('data.id');
    $viewer = User::factory()->role('viewer')->create();
    $read = show($draftId, $viewer)->assertOk()->json('data');
    expect($read['open_balance'])->toBeNull()->and($read['is_overdue'])->toBeFalse()
        ->and($read['items'][0]['returned_quantity'])->toBeNull()->and($read['items'][0]['returnable_quantity'])->toBeNull()
        ->and($read['can'])->toBe(['update' => false, 'approve' => false, 'delete' => false, 'return' => false, 'settle' => false]);
});

it('R-03 refuses a draft dated in a locked period on invoice_date', function () {
    Books::lockThrough(3);

    refused(save(body(['invoice_date' => '2026-03-15'])), 'period_locked', ['invoice_date'], 409);
    refused(save(body(['invoice_date' => '2027-01-05'])), 'date_outside_fiscal_year', ['invoice_date']);
    expect(Invoice::count())->toBe(0);
});

it('the preview proposes the due date from the payment terms', function () {
    expect(preview(body())->assertOk()->json('data'))->toMatchArray(['proposed_due_date' => '2026-04-09',
        'period' => ['id' => Period::query()->where('number', 3)->value('id'), 'name' => Period::query()->where('number', 3)->value('name')]]);

    // A party without terms proposes none; a date outside every year has no period.
    expect(preview(buying())->assertOk()->json('data'))->toMatchArray(['proposed_due_date' => null])
        ->and(preview(body(['invoice_date' => '2030-01-01']))->json('data'))->toMatchArray(['proposed_due_date' => '2030-01-31', 'period' => null])
        ->and(preview(body(['invoice_date' => 'غداً']))->assertOk()->json('data'))->toMatchArray(['proposed_due_date' => null, 'period' => null]);

    // A supplier with terms proposes one too (S3-08 fills the purchase form's due date from it).
    party('S-001')->update(['payment_terms_days' => 15]);
    expect(preview(buying())->json('data'))->toMatchArray(['proposed_due_date' => '2026-03-25']);
});

it('the preview warns over the credit limit and blocks nothing', function () {
    // C-001 owes 900.00: a posted manual line naming it on its receivable account (decision 141 (10)).
    Books::posting()->post(Books::draft([Books::line('1102', '900.00', '0', ['partner_id' => party('C-001')->id]), Books::line('3101', '0', '900.00')]));
    $draft = body(items: [line('4101', '1', '200.00', ['tax_id' => null])]);

    expect(preview($draft)->assertOk()->json('data'))->toMatchArray(['total' => '200.0000', 'base_total' => '200.0000',
        'partner_balance' => '1100.0000', 'credit_limit' => '1000.0000', 'over_credit_limit' => true]);
    // Exactly at the limit is not over it.
    expect(preview(body(items: [line('4101', '1', '100.00', ['tax_id' => null])]))->json('data'))
        ->toMatchArray(['partner_balance' => '1000.0000', 'over_credit_limit' => false]);
    // A purchase has no warning.
    expect(preview(buying())->json('data'))->toMatchArray(['partner_balance' => null, 'credit_limit' => null, 'over_credit_limit' => false]);

    save($draft)->assertCreated()->assertJsonPath('data.status', 'draft');
});

it('the preview writes nothing', function () {
    $rows = fn () => [Invoice::count(), InvoiceItem::count(), AuditLog::count(), DB::table('journal_entries')->count()];
    $before = $rows();

    $answer = preview(body(items: [line('4101', '3', '333.33'), ['description' => 'غير مقروء'], line('4101', '1', '10.00', ['tax_id' => 999999]),
        line('4101', '0'), line('4101', '2', '50.00', ['discount_amount' => '200.00']), line('4101', '1', '100.00', ['tax_id' => null])]))->assertOk();

    // The lines it cannot read are left out of the totals: no fields, an unknown tax, quantity 0, a discount above the line.
    expect(array_column((array) $answer->json('data.items'), 'line_no'))->toBe([1, 6])
        ->and($answer->json('data'))->toMatchArray(['subtotal' => '1099.9900', 'tax_total' => '160.0000', 'total' => '1259.9900'])
        ->and($rows())->toBe($before);
    // A foreign currency without a usable rate reads no line; a body that is no invoice still answers.
    expect(preview(body(['currency_id' => Books::cur('USD')->id]))->assertOk()->json('data'))->toMatchArray(['items' => [], 'total' => '0.0000']);
    // Lines that fit one by one but whose base total passes decimal(18,4) are left out too, as the user types.
    expect(preview(body(['currency_id' => Books::cur('USD')->id, 'exchange_rate' => '3.7055'], [line('4101', '1', '50000000000000.00', ['tax_id' => null])]))
        ->assertOk()->json('data'))->toMatchArray(['items' => [], 'total' => '0.0000', 'base_total' => '0.0000']);
    preview(['items' => 'لا'])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    expect(preview(['items' => []])->assertOk()->json('data.total'))->toBe('0.0000');
});

it('another company\'s invoice answers 404', function () {
    $form = body(); // read in this company: each call below sets the context of the user who calls
    $tenant = (int) owner()->tenant_id;
    $mine = save($form)->assertCreated()->json('data.id');
    $other = app(RegistrationService::class)->register(['name' => 'شركة أخرى', 'base_currency_code' => 'ILS'],
        ['name' => 'رامي', 'email' => 'owner@other.test', 'password' => 'other2026pass']);
    app(TenantContext::class)->set((int) owner()->tenant_id);

    show($mine, $other)->assertNotFound();
    save($form, $mine, $other)->assertNotFound();
    Auth::forgetGuards();
    actingAs($other)->deleteJson("/api/v1/invoices/{$mine}")->assertNotFound();
    app(TenantContext::class)->set($tenant);
    expect(Invoice::query()->whereKey($mine)->sole()->status->value)->toBe('draft');
});

it('drafts_count counts a draft invoice dated in March', function () {
    save(body(['invoice_date' => '2026-03-15']))->assertCreated();
    approvedInvoice(); // dated 10/03/2026 and approved: not a draft

    $year = Period::query()->where('number', 3)->sole()->fiscal_year_id;
    Auth::forgetGuards();
    $periods = actingAs(owner())->getJson('/api/v1/periods?filter[fiscal_year_id]='.$year)->assertOk()->json('data');
    expect(array_column($periods, 'drafts_count', 'number'))->toBe([1 => 0, 2 => 0, 3 => 1, 4 => 0, 5 => 0, 6 => 0, 7 => 0, 8 => 0, 9 => 0, 10 => 0, 11 => 0, 12 => 0]);
});

it('a draft invoice\'s audit row is labelled by its id and an approved one by its number', function () {
    travelTo('2026-03-10 09:00:00');
    $draft = save(body())->assertCreated()->json('data.id');
    $approved = approvedInvoice();

    Auth::forgetGuards();
    $logs = fn (string $type) => actingAs(owner())->getJson('/api/v1/audit-logs?'.http_build_query(['filter' => ['date_from' => '2026-03-10',
        'date_to' => '2026-03-10', 'auditable_type' => $type]]))->assertOk()->json('data');

    expect(array_column($logs('invoices'), 'label', 'auditable_id'))->toEqual([$draft => (string) $draft, $approved->id => 'SI-2026-00001']);
    $items = $logs('invoice_items');
    $approvedItem = $approved->items()->sole()->id;
    expect(array_column($items, 'label', 'auditable_id')[$approvedItem])->toBe('SI-2026-00001-1')
        ->and(array_column($items, 'label', 'auditable_id')[InvoiceItem::query()->where('invoice_id', $draft)->sole()->id])->toBe('1');
});
