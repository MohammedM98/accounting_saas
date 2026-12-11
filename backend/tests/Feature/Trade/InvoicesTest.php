<?php

namespace Tests\Feature\Trade\Invoices;

use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
| The draft endpoints of S3-06 and S3-08 and the preview (docs/packages/PK-07.md section 1, PK-07-P3-03):
| POST, GET {id}, PUT and DELETE /api/v1/invoices and POST /api/v1/invoices/preview, through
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

/** An approved sales invoice of C-001 made by the factory (no entry; PK-07-P3-04 approves through the API), with one line of $quantity. */
function approvedInvoice(string $quantity = '5'): Invoice
{
    $invoice = Invoice::factory()->sales()->approved()->create(['partner_id' => party('C-001')->id, 'number' => 'SI-2026-00001',
        'created_by' => owner()->id]);
    $invoice->forceFill(['subtotal' => '500.0000', 'tax_total' => '80.0000', 'total' => '580.0000', 'base_total' => '580.0000'])->save();
    InvoiceItem::factory()->for($invoice)->create(['line_no' => 1, 'account_id' => Books::acc('4101')->id, 'quantity' => $quantity,
        'unit_price' => '100.0000', 'tax_id' => vat(), 'tax_rate' => '16.0000', 'line_subtotal' => '500.0000', 'tax_amount' => '80.0000',
        'line_total' => '580.0000']);

    return $invoice;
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

    // An approved invoice (made by the factory until PK-07-P3-04 approves through the API) is never changed.
    $approved = approvedInvoice();
    save(body(), $approved->id)->assertStatus(409)->assertJsonPath('code', 'document_not_draft');
    remove($approved->id)->assertStatus(409)->assertJsonPath('code', 'document_not_draft');
    show($approved->id)->assertOk()->assertJsonPath('data.can.update', false)->assertJsonPath('data.can.delete', false)
        ->assertJsonPath('data.can.approve', false)->assertJsonPath('data.total', '580.0000');
    expect(InvoiceItem::query()->where('invoice_id', $approved->id)->count())->toBe(1);
});

it('V-24 refuses to edit or delete an invoice approved through POST …/approve')->todo('PK-07-P3-04 approves through the API');

it('GET answers the invoice with can, its items with the returned quantities, and its returns', function () {
    $invoice = approvedInvoice('5');
    $line = $invoice->items()->sole();
    $returned = Invoice::factory()->salesReturn($invoice)->approved()->create(['number' => 'SR-2026-00001', 'invoice_date' => '2026-03-20',
        'created_by' => owner()->id]);
    InvoiceItem::factory()->for($returned)->create(['account_id' => Books::acc('4101')->id, 'original_item_id' => $line->id, 'quantity' => '2']);
    $draft = Invoice::factory()->salesReturn($invoice)->create(['created_by' => owner()->id]);
    InvoiceItem::factory()->for($draft)->create(['account_id' => Books::acc('4101')->id, 'original_item_id' => $line->id, 'quantity' => '1']);
    $returned->forceFill(['total' => '232.0000'])->save();
    $invoice->forceFill(['returned_total' => '232.0000'])->save();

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
