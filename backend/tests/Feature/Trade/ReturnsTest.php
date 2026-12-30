<?php

namespace Tests\Feature\Trade\Returns;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Models\Partner;
use App\Support\Money;
use App\Support\TenantContext;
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
| The returns of S3-11 (docs/packages/PK-07.md section 1, PK-07-P3-06; V-25, rules 4.4, 4.5 and 4.15, decision 159):
| drafts, preview and approval through POST, PUT and DELETE /api/v1/invoices, POST /api/v1/invoices/preview and
| POST /api/v1/invoices/{id}/approve. A return sends its original, a date and a quantity per line; the server copies
| the rest. The company of Books, customers C-001 and C-002, supplier S-001, VAT16 on 2103 and 1105; signed in as its
| owner. An original is approved on 10/03/2026, its return dated 20/03/2026 unless said.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
    Partner::factory()->customer()->create(['code' => 'C-001']);
    Partner::factory()->customer()->create(['code' => 'C-002']);
    Partner::factory()->supplier()->create(['code' => 'S-001']);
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

/** @return array<string, mixed> */
function usd(string $rate): array
{
    return ['currency_id' => Books::cur('USD')->id, 'exchange_rate' => $rate];
}

/**
 * $quantity × $price on $account with VAT16 unless said.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function line(string $account, string $quantity, string $price, array $with = []): array
{
    return Books::item($account, $price, ['quantity' => $quantity, 'tax_id' => vat(), ...$with]);
}

/**
 * An approved sales invoice of C-001.
 *
 * @param  array<int, array<string, mixed>>  $items
 * @param  array<string, mixed>  $head
 */
function sold(array $items, array $head = []): Invoice
{
    return Books::invoices()->approve(Books::invoice('sales', party('C-001'), $items, $head));
}

/**
 * An approved purchase invoice of S-001.
 *
 * @param  array<int, array<string, mixed>>  $items
 * @param  array<string, mixed>  $head
 */
function bought(array $items, array $head = []): Invoice
{
    return Books::invoices()->approve(Books::invoice('purchase', party('S-001'), $items, $head));
}

/**
 * The body of a return of $original: $quantities by the original's line number.
 *
 * @param  array<int, mixed>  $quantities
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function returning(Invoice $original, array $quantities, array $with = []): array
{
    $ids = $original->items()->pluck('id', 'line_no');

    return [...['type' => $original->type->value.'_return', 'original_invoice_id' => $original->id, 'invoice_date' => '2026-03-20',
        'items' => array_map(fn (int $no, mixed $quantity) => ['original_item_id' => $ids[$no], 'quantity' => $quantity], array_keys($quantities), $quantities)], ...$with];
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function call(string $method, string $path, array $body = [], ?User $user = null): TestResponse
{
    Auth::forgetGuards();

    return actingAs($user ?? owner())->json($method, "/api/v1/invoices{$path}", $body);
}

/** @param  array<string, mixed>  $body */
function saved(array $body): Invoice
{
    return Invoice::query()->whereKey(call('POST', '', $body)->assertCreated()->json('data.id'))->sole();
}

function approved(Invoice $draft): Invoice
{
    call('POST', "/{$draft->id}/approve")->assertOk();

    return $draft->refresh();
}

/**
 * What a refused call may not change: every invoice and line, and what the books hold.
 *
 * @return list<mixed>
 */
function state(): array
{
    return [DB::table('invoices')->orderBy('id')->get()->all(), DB::table('invoice_items')->orderBy('id')->get()->all(), JournalEntry::count(), JournalLine::count(),
        AuditLog::count(), DocumentSequence::query()->orderBy('id')->pluck('next_number', 'id')->all()];
}

/**
 * Expects $code whose errors are $fields and nothing written.
 *
 * @param  array<string, mixed>  $body
 * @param  list<string>  $fields
 * @return TestResponse<Response>
 */
function refused(string $method, string $path, array $body, string $code, array $fields, int $status = 422): TestResponse
{
    $before = state();
    $response = call($method, $path, $body)->assertStatus($status)->assertJsonPath('code', $code);
    expect(array_keys((array) $response->json('errors')))->toBe($fields)->and(state())->toEqual($before);

    return $response;
}

/**
 * The entry of $invoice, each line [account code, partner code, currency code, rate, debit, credit, base debit, base credit].
 *
 * @return list<array<int, string|null>>
 */
function entry(Invoice $invoice): array
{
    $codes = DB::table('accounts')->pluck('code', 'id');
    $partners = DB::table('partners')->pluck('code', 'id');
    $currencies = DB::table('currencies')->pluck('code', 'id');

    return array_values(JournalLine::query()->where('journal_entry_id', $invoice->journal_entry_id)->orderBy('line_no')->get()
        ->map(fn (JournalLine $line) => [(string) $codes[$line->account_id], $line->partner_id === null ? null : (string) $partners[$line->partner_id],
            (string) $currencies[$line->currency_id], $line->exchange_rate, $line->debit, $line->credit, $line->base_debit, $line->base_credit])->all());
}

/** @return array<string, mixed> */
function totals(Invoice $invoice): array
{
    return $invoice->only(['subtotal', 'discount_total', 'tax_total', 'total']);
}

/** The base balance (debit − credit) of $party's booked lines on $account. */
function baseBalance(string $party, string $account): string
{
    return Money::format((string) JournalLine::query()->where('partner_id', party($party)->id)->where('account_id', Books::acc($account)->id)
        ->selectRaw('SUM(base_debit) - SUM(base_credit) AS balance')->value('balance'));
}

it('V-25 returns no more than was sold', function () {
    $draft = Books::invoice('sales', party('C-001'), [line('4101', '5', '100.00')]);
    refused('POST', '', returning($draft, [1 => '1']), 'return_source_invalid', ['original_invoice_id']);

    // Another partner's invoice, a USD invoice in ILS, a purchase returned as a sale.
    $sale = sold([line('4101', '5', '100.00')]);
    refused('POST', '', returning($sale, [1 => '1'], ['partner_id' => party('C-002')->id]), 'return_source_invalid', ['original_invoice_id']);
    $usd = sold([line('4101', '5', '100.00')], usd('3.70'));
    refused('POST', '', returning($usd, [1 => '1'], ['currency_id' => Books::cur('ILS')->id]), 'return_source_invalid', ['original_invoice_id']);
    refused('POST', '', returning(bought([line('5101', '1', '10')]), [1 => '1'], ['type' => 'sales_return']), 'return_source_invalid', ['original_invoice_id']);

    // 3 of 5, then 3 more refused, then 2 accepted.
    $first = approved(saved(returning($sale, [1 => '3'])));
    $response = refused('POST', '', returning($sale, [1 => '3']), 'return_quantity_exceeded', ['items.0.quantity']);
    expect($response->json('errors'))->toBe(['items.0.quantity' => ['الكمية المرتجعة أكبر من الكمية المتبقية في الفاتورة']]);
    refused('POST', '', returning($sale, [1 => '2.0001']), 'return_quantity_exceeded', ['items.0.quantity']);
    approved(saved(returning($sale, [1 => '2'])));
    expect($sale->refresh()->only(['returned_total', 'total']))->toBe(['returned_total' => '580.0000', 'total' => '580.0000'])
        ->and($sale->status->value)->toBe('cancelled');

    // A cancelled invoice and a return are no originals.
    refused('POST', '', returning($sale, [1 => '1']), 'return_source_invalid', ['original_invoice_id']);
    refused('POST', '', returning($first, [1 => '1'], ['type' => 'sales_return']), 'return_source_invalid', ['original_invoice_id']);
});

it('V-25 a second return saved before the first was approved is refused at its approval, and leaves no trace', function () {
    $sale = sold([line('4101', '5', '100.00')]);
    [$first, $second] = [saved(returning($sale, [1 => '3'])), saved(returning($sale, [1 => '3']))];
    approved($first);

    refused('POST', "/{$second->id}/approve", [], 'return_quantity_exceeded', ['items.0.quantity']);

    call('PUT', "/{$second->id}", returning($sale, [1 => '2']))->assertOk();
    expect(approved($second)->number)->toBe('SR-2026-00002')->and($sale->refresh()->status->value)->toBe('cancelled');

    // The original itself is checked again: the first return of everything cancelled it.
    $sale = sold([line('4101', '5', '100.00')]);
    [$first, $second] = [saved(returning($sale, [1 => '5'])), saved(returning($sale, [1 => '5']))];
    approved($first);
    refused('POST', "/{$second->id}/approve", [], 'return_source_invalid', ['original_invoice_id']);
});

it('one original line named by two lines of a return counts both', function () {
    $sale = sold([line('4101', '3', '3.33')]);
    $id = $sale->items()->sole()->id;
    $twice = fn (string $a, string $b) => returning($sale, [], ['items' => [['original_item_id' => $id, 'quantity' => $a], ['original_item_id' => $id, 'quantity' => $b]]]);

    refused('POST', '', $twice('2', '2'), 'return_quantity_exceeded', ['items.1.quantity']);
    $return = approved(saved($twice('1', '2')));
    expect(array_column($return->items()->get()->toArray(), 'tax_amount'))->toBe(['0.5300', '1.0700'])
        ->and(totals($return))->toBe(totals($sale))->and($sale->refresh()->status->value)->toBe('cancelled');
});

it('refuses lines it cannot read and lines of another invoice', function () {
    $sale = sold([line('4101', '5', '100.00')]);
    $other = sold([line('4101', '5', '100.00')]);

    refused('POST', '', returning($sale, []), 'invoice_lines_invalid', ['items']);
    refused('POST', '', returning($sale, [1 => '0']), 'invoice_lines_invalid', ['items.0.quantity']);
    refused('POST', '', returning($sale, [1 => '-1']), 'invoice_lines_invalid', ['items.0.quantity']);
    refused('POST', '', returning($sale, [1 => '1.00001']), 'invalid_amount', ['items.0.quantity']);
    refused('POST', '', returning($sale, [1 => 1]), 'invalid_amount', ['items.0.quantity']);
    refused('POST', '', returning($sale, [1 => '99999999999999']), 'return_quantity_exceeded', ['items.0.quantity']);
    refused('POST', '', returning($sale, [], ['items' => returning($other, [1 => '1'])['items']]), 'return_source_invalid', ['items.0.original_item_id']);
    refused('POST', '', returning($sale, [1 => '1'], ['original_invoice_id' => null]), 'validation_failed', ['original_invoice_id']);
    refused('POST', '', returning($sale, [], ['items' => [['quantity' => '1']]]), 'validation_failed', ['items.0.original_item_id']);
});

it('another company\'s invoice or line answers as one that does not exist', function () {
    $sale = sold([line('4101', '5', '100.00')]);
    $mine = (int) owner()->tenant_id;
    $other = app(RegistrationService::class)->register(['name' => 'شركة أخرى', 'base_currency_code' => 'ILS'],
        ['name' => 'رامي', 'email' => 'owner@other.test', 'password' => 'other2026pass']);
    app(TenantContext::class)->set((int) $other->tenant_id);
    $theirs = Invoice::factory()->sales()->approved()->create(['created_by' => $other->id]);
    $line = InvoiceItem::factory()->for($theirs)->create();
    app(TenantContext::class)->set($mine);

    foreach (['', '/preview'] as $path) {
        $answer = fn (array $with) => call('POST', $path, returning($sale, [1 => '1'], $with))->json();
        expect($answer(['original_invoice_id' => $theirs->id]))->toBe($answer(['original_invoice_id' => 99999999]))
            ->and($answer(['items' => [['original_item_id' => $line->id, 'quantity' => '1']]]))
            ->toBe($answer(['items' => [['original_item_id' => 99999999, 'quantity' => '1']]]));
    }
    refused('POST', '', returning($sale, [1 => '1'], ['original_invoice_id' => $theirs->id]), 'return_source_invalid', ['original_invoice_id']);
    refused('POST', '', returning($sale, [], ['items' => [['original_item_id' => $line->id, 'quantity' => '1']]]), 'return_source_invalid', ['items.0.original_item_id']);
});

// The acceptance examples of S3-11 part 8.

it('Given an invoice line of 5 units with 3 already returned, when the user sends a return of 3, then it is refused with return_quantity_exceeded beside that line; a return of 2 is saved', function () {
    $sale = sold([line('4102', '1', '10.00'), line('4101', '5', '100.00')]);
    approved(saved(returning($sale, [2 => '3'])));

    refused('POST', '', returning($sale, [1 => '1', 2 => '3']), 'return_quantity_exceeded', ['items.1.quantity']);
    call('POST', '', returning($sale, [1 => '1', 2 => '2']))->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.number', null)
        ->assertJsonPath('data.original_invoice.number', $sale->number)->assertJsonPath('data.items.1.quantity', '2.0000')
        ->assertJsonPath('data.items.1.returnable_quantity', null);
});

it('Given a draft sales invoice, when /returns/new?invoice_id=:id opens, then the page shows the message of return_source_invalid and no form', function () {
    $draft = Books::invoice('sales', party('C-001'), [line('4101', '5', '100.00')]);

    expect(call('GET', "/{$draft->id}")->assertOk()->json('data.can.return'))->toBeFalse();
    $answer = refused('POST', '', returning($draft, [1 => '1']), 'return_source_invalid', ['original_invoice_id']);
    expect($answer->json('message'))->toBe('المرتجع يجب أن يكون من فاتورة معتمدة للطرف والعملة نفسيهما');
});

it('Given a line of 10 units with a discount of 50.00, when 4 units are returned, then the preview shows a discount share of 20.00 from the server', function () {
    $sale = sold([line('4101', '10', '50.00', ['discount_amount' => '50.00'])]);
    $before = state();

    $data = call('POST', '/preview', returning($sale, [1 => '4']))->assertOk()->json('data');

    expect($data['items'])->toBe([['line_no' => 1, 'tax_rate' => '16.0000', 'discount_amount' => '20.0000', 'line_subtotal' => '180.0000', 'tax_amount' => '28.8000',
        'line_total' => '208.8000', 'returnable_quantity' => '10.0000']])
        ->and($data)->toMatchArray(['subtotal' => '180.0000', 'discount_total' => '20.0000', 'tax_total' => '28.8000', 'total' => '208.8000',
            'base_total' => '208.8000', 'proposed_due_date' => null, 'partner_balance' => null, 'credit_limit' => null, 'over_credit_limit' => false])
        ->and($data['period']['name'])->not->toBeNull()
        ->and(state())->toEqual($before);
});

it('Given a USD invoice at rate 3.70, when its return is approved, then its entry is at 3.70, whatever today\'s rate, and the invoice\'s open balance falls by the return\'s total', function () {
    $sale = sold([line('4101', '10', '10.00')], usd('3.70'));
    ExchangeRate::factory()->create(['currency_id' => Books::cur('USD')->id, 'rate_date' => '2026-03-20', 'rate' => '3.80', 'created_by' => owner()->id]);

    $return = approved(saved(returning($sale, [1 => '4'], ['exchange_rate' => '3.80', 'currency_id' => $sale->currency_id])));

    expect($return->only(['exchange_rate', 'total', 'base_total']))->toBe(['exchange_rate' => '3.70000000', 'total' => '46.4000', 'base_total' => '171.6800'])
        ->and(entry($return))->toBe([
            ['4101', null, 'USD', '3.70000000', '40.0000', '0.0000', '148.0000', '0.0000'],
            ['2103', null, 'USD', '3.70000000', '6.4000', '0.0000', '23.6800', '0.0000'],
            ['1102', 'C-001', 'USD', '3.70000000', '0.0000', '46.4000', '0.0000', '171.6800'],
        ])->and($sale->refresh()->openBalance())->toBe('69.6000');
});

it('Given a return that covers the whole invoice, when it is approved, then the original invoice\'s state becomes ملغاة بمرتجع (cancelled)', function () {
    $sale = sold([line('4101', '2', '50.00'), line('4102', '1', '0.35', ['tax_id' => null])]);

    $return = approved(saved(returning($sale, [1 => '2', 2 => '1'])));

    expect(totals($return))->toBe(totals($sale))
        ->and($sale->refresh()->only(['returned_total', 'paid_amount']))->toBe(['returned_total' => '116.3500', 'paid_amount' => '0.0000'])
        ->and($sale->status->value)->toBe('cancelled')->and($sale->openBalance())->toBe('0.0000')
        ->and($return->status->value)->toBe('approved')->and($return->openBalance())->toBeNull();
});

// The step's own cases.

it('copies account, cost center, price, tax and rate from the original', function () {
    $center = CostCenter::query()->where('code', '11')->firstOrFail()->id;
    $sale = sold([line('4101', '5', '100.00', ['cost_center_id' => $center, 'description' => 'كابل نحاسي', 'discount_amount' => '5.00']), line('4102', '1', '7.00', ['tax_id' => null])],
        [...usd('3.70'), 'prices_include_tax' => true, 'due_date' => '2026-04-10', 'notes' => 'ملاحظة الأصل']);
    $branch = Branch::query()->firstOrFail()->id;

    // Everything the client may not choose is sent and none of it is read.
    $body = returning($sale, [2 => '1', 1 => '1'], ['branch_id' => $branch, 'notes' => 'بضاعة تالفة', 'due_date' => '2026-01-01', 'exchange_rate' => '9',
        'prices_include_tax' => false, 'total' => '1.0000', 'status' => 'approved', 'number' => 'SR-2026-00099', 'returned_total' => '5']);
    foreach ($body['items'] as $n => $item) {
        $body['items'][$n] = [...$item, 'description' => 'غير ذلك', 'account_id' => Books::acc('4201')->id, 'cost_center_id' => null, 'unit_price' => '999',
            'discount_amount' => '0', 'tax_id' => 99999999, 'tax_rate' => '50', 'line_total' => '1'];
    }
    $return = saved($body);

    expect($return->only(['partner_id', 'currency_id', 'exchange_rate', 'prices_include_tax', 'original_invoice_id', 'branch_id', 'notes', 'reference', 'returned_total', 'number']))
        ->toBe([...$sale->only(['partner_id', 'currency_id', 'exchange_rate', 'prices_include_tax']), 'original_invoice_id' => $sale->id, 'branch_id' => $branch,
            'notes' => 'بضاعة تالفة', 'reference' => null, 'returned_total' => '0.0000', 'number' => null])
        ->and($return->due_date)->toBeNull()->and($return->status->value)->toBe('draft')->and($return->type)->toBe(InvoiceType::SalesReturn);
    $copied = ['description', 'account_id', 'cost_center_id', 'unit_price', 'tax_id', 'tax_rate'];
    [$one, $two] = $sale->items()->get()->all();
    [$first, $second] = $return->items()->get()->all();
    expect($first->only($copied))->toBe($two->only($copied))->and($second->only($copied))->toBe($one->only($copied))
        ->and([$first->line_no, $first->original_item_id, $first->quantity, $second->original_item_id])->toBe([1, $two->id, '1.0000', $one->id])
        // 100.00 less 1.00 of the discount, the tax inside: 99.00, of it 68.28 / 5 = 13.66.
        ->and($second->only(['discount_amount', 'line_subtotal', 'tax_amount', 'line_total']))
        ->toBe(['discount_amount' => '1.0000', 'line_subtotal' => '85.3400', 'tax_amount' => '13.6600', 'line_total' => '99.0000']);
});

it('a return of 4 of 10 takes a discount share of 20.00', function () {
    $sale = sold([line('4101', '10', '50.00', ['discount_amount' => '50.00'])]);

    $return = approved(saved(returning($sale, [1 => '4'])));

    expect($return->number)->toBe('SR-2026-00001')
        ->and(totals($return))->toBe(['subtotal' => '180.0000', 'discount_total' => '20.0000', 'tax_total' => '28.8000', 'total' => '208.8000'])
        ->and($sale->refresh()->only(['returned_total']))->toBe(['returned_total' => '208.8000'])
        ->and($sale->openBalance())->toBe('313.2000')->and($sale->status->value)->toBe('approved');
});

it('a sales return credits receivables and debits the lines and vat_output', function () {
    $center = CostCenter::query()->where('code', '11')->firstOrFail()->id;
    $sale = sold([line('4101', '10', '50.00', ['discount_amount' => '50.00', 'cost_center_id' => $center, 'description' => 'استشارة']), line('4102', '1', '20.00')]);
    $draft = saved(returning($sale, [1 => '4', 2 => '1']));

    $answer = call('POST', "/{$draft->id}/approve")->assertOk();

    $return = $draft->refresh();
    expect(entry($return))->toBe([
        ['4101', null, 'ILS', '1.00000000', '180.0000', '0.0000', '180.0000', '0.0000'],
        ['4102', null, 'ILS', '1.00000000', '20.0000', '0.0000', '20.0000', '0.0000'],
        ['2103', null, 'ILS', '1.00000000', '32.0000', '0.0000', '32.0000', '0.0000'],
        ['1102', 'C-001', 'ILS', '1.00000000', '0.0000', '232.0000', '0.0000', '232.0000'],
    ]);
    $entry = JournalEntry::query()->findOrFail($return->journal_entry_id);
    expect([$entry->type->value, $entry->source_type, (int) $entry->source_id, $entry->entry_date->toDateString(), $entry->description, $entry->number])
        ->toBe(['sales_return', 'invoices', $return->id, '2026-03-20', 'مرتجع مبيعات SR-2026-00001', 'JV-2026-00002'])
        ->and(JournalLine::query()->where('journal_entry_id', $entry->id)->orderBy('line_no')->first(['cost_center_id', 'description'])?->only(['cost_center_id', 'description']))
        ->toBe(['cost_center_id' => $center, 'description' => 'استشارة'])
        ->and($answer->json('data.original_invoice'))->toBe(['id' => $sale->id, 'number' => 'SI-2026-00001', 'invoice_date' => '2026-03-10'])
        ->and($return->approved_by)->toBe(owner()->id)->and($return->approved_at)->not->toBeNull()
        // One row for the return, one for what it changed on its invoice.
        ->and(AuditLog::query()->where('auditable_type', 'invoices')->where('auditable_id', $return->id)->pluck('event')->all())->toBe(['created', 'approved'])
        ->and(AuditLog::query()->where('auditable_type', 'invoices')->where('auditable_id', $sale->id)->orderByDesc('id')->first()?->only(['event', 'new_values']))
        ->toBe(['event' => 'updated', 'new_values' => ['returned_total' => '232.0000']]);
});

it('a purchase return mirrors it', function () {
    $bought = bought([line('5101', '5', '100.00'), line('1107', '1', '50.00')], ['reference' => 'F-889']);

    $return = approved(saved(returning($bought, [1 => '2', 2 => '1'], ['reference' => 'CN-7'])));

    expect([$return->number, $return->reference])->toBe(['PR-2026-00001', 'CN-7'])
        ->and(entry($return))->toBe([
            ['2101', 'S-001', 'ILS', '1.00000000', '290.0000', '0.0000', '290.0000', '0.0000'],
            ['5101', null, 'ILS', '1.00000000', '0.0000', '200.0000', '0.0000', '200.0000'],
            ['1107', null, 'ILS', '1.00000000', '0.0000', '50.0000', '0.0000', '50.0000'],
            ['1105', null, 'ILS', '1.00000000', '0.0000', '40.0000', '0.0000', '40.0000'],
        ])
        ->and(JournalEntry::query()->findOrFail($return->journal_entry_id)->description)->toBe('مرتجع مشتريات PR-2026-00001')
        ->and($bought->refresh()->only(['returned_total']))->toBe(['returned_total' => '290.0000'])->and($bought->status->value)->toBe('approved');
});

it('V-26 a supplier\'s credit-note number is entered once, and never on a sales return', function () {
    $bought = bought([line('5101', '5', '100.00')], ['reference' => 'F-889']);
    saved(returning($bought, [1 => '1'], ['reference' => 'CN-7']));
    refused('POST', '', returning($bought, [1 => '1'], ['reference' => 'CN-7']), 'supplier_reference_taken', ['reference']);
    saved(returning($bought, [1 => '1'], ['reference' => 'F-889'])); // the invoice's own number is of another kind

    refused('POST', '', returning(sold([line('4101', '1', '10.00')]), [1 => '1'], ['reference' => 'CN-8']), 'validation_failed', ['reference']);
});

it('a full return makes the original cancelled', function () {
    $sale = sold([line('4101', '2', '50.00')]);
    approved(saved(returning($sale, [1 => '1'])));
    expect($sale->refresh()->status->value)->toBe('approved');
    approved(saved(returning($sale, [1 => '1'])));

    expect($sale->refresh()->status->value)->toBe('cancelled')->and($sale->returned_total)->toBe($sale->total)
        ->and(baseBalance('C-001', '1102'))->toBe('0.0000');
});

it('three returns of one unit of 3 × 3.33 at 16% take tax 0.53, 0.54 and 0.53 and cancel the invoice', function () {
    $sale = sold([line('4101', '3', '3.33')]);
    expect(totals($sale))->toMatchArray(['subtotal' => '9.9900', 'tax_total' => '1.6000', 'total' => '11.5900']);

    $returns = array_map(fn () => approved(saved(returning($sale, [1 => '1']))), [1, 2, 3]);

    expect(array_map(fn (Invoice $return) => [$return->tax_total, $return->total], $returns))
        ->toBe([['0.5300', '3.8600'], ['0.5400', '3.8700'], ['0.5300', '3.8600']])
        ->and($sale->refresh()->returned_total)->toBe('11.5900')->and($sale->status->value)->toBe('cancelled');
});

it('a return keeps the original\'s tax rate after the tax changed', function () {
    $sale = sold([line('4101', '2', '100.00')]);
    Tax::query()->whereKey(vat())->update(['rate' => '17', 'is_active' => false]);

    $draft = saved(returning($sale, [1 => '1']));
    $return = approved($draft);

    expect($return->items()->sole()->only(['tax_rate', 'tax_amount']))->toBe(['tax_rate' => '16.0000', 'tax_amount' => '16.0000'])
        ->and($return->total)->toBe('116.0000');
});

it('a return saved before another one was approved takes its share at approval', function () {
    $sale = sold([line('4101', '3', '3.33')]);
    [$first, $second] = [saved(returning($sale, [1 => '1'])), saved(returning($sale, [1 => '1']))];
    expect($second->total)->toBe('3.8600');
    approved($first);
    // Whatever the draft holds, its amounts are calculated again from the locked original.
    DB::table('invoices')->where('id', $second->id)->update(['total' => '999', 'subtotal' => '999', 'exchange_rate' => '5']);
    DB::table('invoice_items')->where('invoice_id', $second->id)->update(['line_total' => '999', 'unit_price' => '999', 'account_id' => Books::acc('4102')->id]);

    approved($second);

    expect($second->only(['subtotal', 'tax_total', 'total', 'base_total', 'exchange_rate']))->toBe(['subtotal' => '3.3300', 'tax_total' => '0.5400', 'total' => '3.8700',
        'base_total' => '3.8700', 'exchange_rate' => '1.00000000'])
        ->and($second->items()->sole()->only(['unit_price', 'line_total', 'account_id']))->toBe(['unit_price' => '3.3300', 'line_total' => '3.8700', 'account_id' => Books::acc('4101')->id])
        ->and($sale->refresh()->returned_total)->toBe('7.7300');
});

it('gross less the discount share is the net on every return line', function () {
    foreach ([false, true] as $include) {
        $sale = sold([line('4101', '7', '9.99', ['discount_amount' => '10.00'])], ['prices_include_tax' => $include]);
        foreach (['2', '4', '1'] as $quantity) {
            $item = approved(saved(returning($sale, [1 => $quantity])))->items()->sole();
            $gross = Money::mul('9.99', $quantity, 2);
            expect(Money::sub($gross, $item->discount_amount))->toBe($include ? $item->line_total : $item->line_subtotal)
                ->and(Money::add($item->line_subtotal, $item->tax_amount))->toBe($item->line_total);
        }
        expect($sale->refresh()->returned_total)->toBe($sale->total);
    }
});

it('returns of fractional quantities add up to the line', function () {
    // Two halves of 0.33 round to 0.17 each; the second takes the 0.16 left (decision 159 (1)).
    $sale = sold([line('4101', '1', '0.33', ['tax_id' => null])]);
    $totals = array_map(fn () => approved(saved(returning($sale, [1 => '0.5'])))->total, [1, 2]);
    expect($totals)->toBe(['0.1700', '0.1600'])->and($sale->refresh()->status->value)->toBe('cancelled');

    // Thirty lines of any price, discount and quantity, returned in four parts each: never below zero, and exact at the end.
    mt_srand(159);
    foreach ([false, true] as $include) {
        $amount = fn (int $units, int $places) => bcdiv((string) $units, bcpow('10', (string) $places), $places);
        $items = [];
        foreach (range(1, 30) as $n) {
            [$quantity, $price] = [$amount(mt_rand(4, 90000), mt_rand(0, 4)), $amount(mt_rand(1, 99999), mt_rand(2, 4))];
            $limit = Money::mul($quantity, $price);
            $discount = Money::share($limit, (string) mt_rand(0, 100), '100', 2);
            $discount = Money::compare($discount, $limit) > 0 ? '0' : $discount;
            $items[] = line($n % 2 === 0 ? '4101' : '4102', $quantity, $price, ['discount_amount' => $discount, ...($n % 5 === 0 ? ['tax_id' => null] : [])]);
        }
        $sale = sold($items, [...usd('1'), 'currency_id' => Books::cur('ILS')->id, 'prices_include_tax' => $include]);
        $left = array_column($items, 'quantity');
        foreach (range(1, 4) as $part) {
            $quantities = [];
            foreach ($left as $n => $quantity) {
                $take = $part === 4 ? $quantity : Money::mul($quantity, '0.'.str_pad((string) mt_rand(0, 60), 2, '0', STR_PAD_LEFT));
                if (bccomp($take, '0', 4) > 0) {
                    $quantities[$n + 1] = $take;
                    $left[$n] = bcsub($quantity, $take, 4);
                }
            }
            $return = Books::invoices()->approve(Books::returnOf($sale, $quantities));
            foreach ($return->items()->get() as $item) {
                foreach (['discount_amount', 'line_subtotal', 'tax_amount', 'line_total'] as $column) {
                    expect(Money::compare($item->{$column}, '0'))->toBeGreaterThanOrEqual(0);
                }
            }
        }
        $sums = InvoiceItem::query()->whereHas('invoice', fn ($q) => $q->where('original_invoice_id', $sale->id))->groupBy('original_item_id')->orderBy('original_item_id')
            ->selectRaw('SUM(quantity) quantity, SUM(discount_amount) discount_amount, SUM(line_subtotal) line_subtotal, SUM(tax_amount) tax_amount, SUM(line_total) line_total')->toBase()->get();
        $sold = DB::table('invoice_items')->where('invoice_id', $sale->id)->orderBy('id')->get(['quantity', 'discount_amount', 'line_subtotal', 'tax_amount', 'line_total']);
        expect($sums->all())->toEqual($sold->all())->and($sale->refresh()->returned_total)->toBe($sale->total)->and($sale->status->value)->toBe('cancelled');
    }
});

it('a line worth a cent never returns a negative amount', function () {
    // 1.0149 less 1.01: the discount's share is rounded up before the gross is, which alone would give −0.01.
    $sale = sold([line('4101', '100', '0.0101', ['discount_amount' => '1.00', 'tax_id' => null]), line('4102', '10', '10.00', ['tax_id' => null])]);
    foreach (['49', '0.9', '1', '49.1'] as $n => $quantity) {
        $item = approved(saved(returning($sale, [1 => $quantity, 2 => $n === 3 ? '7' : '1'])))->items()->firstOrFail();
        expect(Money::compare($item->line_subtotal, '0'))->toBeGreaterThanOrEqual(0);
    }
    expect($sale->refresh()->only(['returned_total', 'total']))->toBe(['returned_total' => '100.0100', 'total' => '100.0100']);

    // Worth 0.00 on its own, it is no document (V-20).
    $free = sold([line('4101', '100', '0.01')]);
    $draft = saved(returning($free, [1 => '0.1']));
    refused('POST', "/{$draft->id}/approve", [], 'invoice_lines_invalid', ['items']);
});

it('the base amounts of partial returns round per entry', function () {
    // One return of the whole invoice mirrors its entry line for line, the rounding line included.
    $three = [line('4101', '1', '33.33', ['tax_id' => null]), line('4101', '1', '33.33', ['tax_id' => null]), line('4101', '1', '33.34', ['tax_id' => null])];
    $sale = sold($three, usd('3.7055'));
    $return = approved(saved(returning($sale, [1 => '1', 2 => '1', 3 => '1'])));
    $swap = fn (array $line) => [$line[0], $line[1], $line[2], $line[3], $line[5], $line[4], $line[7], $line[6]];
    $sorted = fn (array $lines) => collect($lines)->sortBy(fn (array $line) => implode('|', $line))->values()->all();
    expect($sorted(entry($return)))->toBe($sorted(array_map($swap, entry($sale))))
        ->and(entry($return))->toContain(['5302', null, 'ILS', '1.00000000', '0.0100', '0.0000', '0.0100', '0.0000'])
        ->and(baseBalance('C-001', '1102'))->toBe('0.0000');

    // Three parts of 100.00 USD take back 123.50, 123.50 and 123.54 of 370.55: exact in USD, 0.01 ILS stays on the customer (decision 159 (10)).
    $sale = sold([line('4101', '1', '100.00', ['tax_id' => null])], usd('3.7055'));
    $bases = array_map(fn (string $quantity) => approved(saved(returning($sale, [1 => $quantity])))->base_total, ['0.3333', '0.3333', '0.3334']);
    expect($bases)->toBe(['123.5000', '123.5000', '123.5400'])->and($sale->refresh()->returned_total)->toBe('100.0000')
        ->and($sale->status->value)->toBe('cancelled')->and(baseBalance('C-001', '1102'))->toBe('0.0100');
});

it('a partial return of a long foreign invoice is never refused for rounding', function () {
    // At 3.7055, 33.33 USD is 123.504315 (123.50) and 66.67 is 247.045685 (247.05): 14 of each are 5,187.70 on both sides.
    $sale = sold([...array_fill(0, 14, line('4101', '1', '33.33', ['tax_id' => null])), ...array_fill(0, 14, line('4101', '1', '66.67', ['tax_id' => null]))], usd('3.7055'));
    expect($sale->base_total)->toBe('5187.7000')->and(array_column(entry($sale), 0))->not->toContain('5302');

    // The 14 lines of 33.33: 466.62 USD is 1,729.06, against 14 × 123.50 = 1,729.00. The 0.06 is rounding: 15 lines allow 0.075.
    $first = approved(saved(returning($sale, array_fill(1, 14, '1'))));
    expect(entry($first))->toBe([...array_fill(0, 14, ['4101', null, 'USD', '3.70550000', '33.3300', '0.0000', '123.5000', '0.0000']),
        ['1102', 'C-001', 'USD', '3.70550000', '0.0000', '466.6200', '0.0000', '1729.0600'], ['5302', null, 'ILS', '1.00000000', '0.0600', '0.0000', '0.0600', '0.0000']])
        ->and(baseBalance('C-001', '1102'))->toBe('3458.6400');

    // The rest, 933.38 USD, is 3,458.64 against 14 × 247.05 = 3,458.70: 0.06 on the other side, and the party owes nothing.
    $second = approved(saved(returning($sale, array_fill(15, 14, '1'))));
    expect(array_slice(entry($second), 14))->toBe([['1102', 'C-001', 'USD', '3.70550000', '0.0000', '933.3800', '0.0000', '3458.6400'],
        ['5302', null, 'ILS', '1.00000000', '0.0000', '0.0600', '0.0000', '0.0600']])
        ->and(baseBalance('C-001', '1102'))->toBe('0.0000')->and($sale->refresh()->status->value)->toBe('cancelled');
});

it('a return to a customer switched off since is approved', function () {
    $sale = sold([line('4101', '2', '100.00')]);
    party('C-001')->forceFill(['is_active' => false, 'is_customer' => false, 'is_supplier' => true,
        'payable_account_id' => Books::acc('2101')->id])->save();

    expect(approved(saved(returning($sale, [1 => '1'])))->number)->toBe('SR-2026-00001');
});

/**
 * POST $path is refused with $code on $fields while row $id of $table holds $change; the row is put back after.
 *
 * @param  array<string, mixed>  $change
 * @param  list<string>  $fields
 */
function refusedDuring(string $path, string $table, int $id, array $change, string $code, array $fields): void
{
    $was = (array) DB::table($table)->where('id', $id)->first(array_keys($change));
    DB::table($table)->where('id', $id)->update($change);
    refused('POST', $path, [], $code, $fields);
    DB::table($table)->where('id', $id)->update($was);
}

it('a return to an account switched off since is refused with account_inactive', function () {
    $sale = sold([line('4101', '2', '100.00'), line('4102', '2', '100.00')]);
    $draft = saved(returning($sale, [1 => '1', 2 => '1']));
    $path = "/{$draft->id}/approve";
    refusedDuring($path, 'accounts', Books::acc('4102')->id, ['is_active' => false], 'account_inactive', ['items.1.account_id']);
    refusedDuring($path, 'accounts', Books::acc('4101')->id, ['is_group' => true], 'account_not_postable', ['items.0.account_id']);
    refusedDuring($path, 'accounts', Books::acc('2103')->id, ['is_active' => false], 'account_inactive', ['items.0.tax_id', 'items.1.tax_id']);
    // The tax's account is read when the return posts, so its currency is checked again (decision 104).
    refusedDuring($path, 'accounts', Books::acc('2103')->id, ['currency_id' => Books::cur('USD')->id], 'line_currency_mismatch', ['items.0.tax_id', 'items.1.tax_id']);
    refusedDuring($path, 'accounts', Books::acc('1102')->id, ['is_active' => false], 'account_inactive', ['partner_id']);
    // An account that became a control account since would need a partner on the line.
    refusedDuring($path, 'partners', party('C-002')->id, ['receivable_account_id' => Books::acc('4101')->id], 'validation_failed', ['items.0.account_id']);

    approved($draft);

    // The invoice's currency too: an entry is never in a currency switched off.
    $usd = sold([line('4101', '2', '100.00')], usd('3.70'));
    $path = '/'.saved(returning($usd, [1 => '1']))->id.'/approve';
    refusedDuring($path, 'currencies', $usd->currency_id, ['is_active' => false], 'validation_failed', ['currency_id']);
});

it('a return takes the tax back on the account its tax names now', function () {
    $sale = sold([line('4101', '1', '100.00')]);
    Tax::query()->whereKey(vat())->update(['sales_account_id' => Books::acc('2104')->id]);

    expect(entry(approved(saved(returning($sale, [1 => '1']))))[1])->toBe(['2104', null, 'ILS', '1.00000000', '16.0000', '0.0000', '16.0000', '0.0000']);
});

it('PUT of a return naming another original is refused', function () {
    [$sale, $other] = [sold([line('4101', '5', '100.00')]), sold([line('4101', '5', '100.00')])];
    $draft = saved(returning($sale, [1 => '1']));

    refused('PUT', "/{$draft->id}", returning($other, [1 => '1']), 'return_source_invalid', ['original_invoice_id']);

    // Its own original, or none named, is the same return; the lines replace the old ones and the type is not read.
    call('PUT', "/{$draft->id}", returning($sale, [1 => '2'], ['type' => 'sales']))->assertOk()->assertJsonPath('data.total', '232.0000')->assertJsonPath('data.type', 'sales_return');
    call('PUT', "/{$draft->id}", returning($sale, [1 => '3'], ['original_invoice_id' => null]))->assertOk()->assertJsonPath('data.total', '348.0000')
        ->assertJsonPath('data.original_invoice.id', $sale->id);
    expect($draft->items()->count())->toBe(1);

    approved($draft);
    refused('PUT', "/{$draft->id}", returning($sale, [1 => '1']), 'document_not_draft', [], 409);
    refused('DELETE', "/{$draft->id}", [], 'document_not_draft', [], 409);
});

it('a draft return is deleted and counts nowhere', function () {
    $sale = sold([line('4101', '5', '100.00')]);
    $draft = saved(returning($sale, [1 => '5']));
    expect(call('GET', "/{$sale->id}")->json('data.items.0.returnable_quantity'))->toBe('5.0000')
        ->and($sale->refresh()->returned_total)->toBe('0.0000');

    call('DELETE', "/{$draft->id}")->assertOk();
    expect(Invoice::query()->whereKey($draft->id)->exists())->toBeFalse()->and(InvoiceItem::query()->where('invoice_id', $draft->id)->exists())->toBeFalse();
});

it('can.return is false once every quantity is returned', function () {
    $sale = sold([line('4101', '5', '100.00'), line('4102', '1', '0', ['tax_id' => null])]);
    $read = fn (): array => (array) call('GET', "/{$sale->id}")->assertOk()->json('data');
    approved(saved(returning($sale, [1 => '3', 2 => '1'])));
    $data = $read();
    expect($data['can']['return'])->toBeTrue()
        ->and(array_map(fn (array $item) => [$item['returned_quantity'], $item['returnable_quantity']], $data['items']))->toBe([['3.0000', '2.0000'], ['1.0000', '0.0000']])
        ->and($data)->toMatchArray(['returned_total' => '348.0000', 'open_balance' => '232.0000', 'status' => 'approved']);

    $return = approved(saved(returning($sale, [1 => '2'])));
    $data = $read();
    expect($data['can'])->toMatchArray(['return' => false, 'settle' => false])->and($data)->toMatchArray(['open_balance' => '0.0000', 'status' => 'cancelled', 'is_overdue' => false])
        ->and(array_column($data['returns'], 'number'))->toBe(['SR-2026-00001', 'SR-2026-00002'])
        ->and(call('GET', "/{$return->id}")->json('data.can.return'))->toBeFalse();
});

it('a return above the open balance leaves a credit', function () {
    $sale = sold([line('4101', '10', '100.00')]);
    DB::table('invoices')->where('id', $sale->id)->update(['paid_amount' => '1000', 'status' => 'partially_paid']); // PK-08 pays it

    approved(saved(returning($sale, [1 => '5'])));
    expect($sale->refresh()->status->value)->toBe('paid')->and($sale->openBalance())->toBe('-420.0000');

    approved(saved(returning($sale, [1 => '5'])));
    expect($sale->refresh()->status->value)->toBe('cancelled')->and($sale->openBalance())->toBe('-1000.0000');
});

it('a return is dated on or after its invoice, in an open period of a year', function () {
    $sale = sold([line('4101', '5', '100.00')]);
    $answer = refused('POST', '', returning($sale, [1 => '1'], ['invoice_date' => '2026-03-09']), 'validation_failed', ['invoice_date']);
    expect($answer->json('errors.invoice_date'))->toBe(['تاريخ المرتجع قبل تاريخ الفاتورة الأصلية']);
    refused('POST', '', returning($sale, [1 => '1'], ['invoice_date' => '2027-01-05']), 'date_outside_fiscal_year', ['invoice_date']);
    $sameDay = saved(returning($sale, [1 => '1'], ['invoice_date' => '2026-03-10']));

    Books::lockThrough(3);
    refused('POST', '', returning($sale, [1 => '1']), 'period_locked', ['invoice_date'], 409);
    refused('POST', "/{$sameDay->id}/approve", [], 'period_locked', ['invoice_date'], 409);
    expect(approved(saved(returning($sale, [1 => '1'], ['invoice_date' => '2026-04-01'])))->number)->toBe('SR-2026-00001');
});

it('the preview of a return leaves out what it cannot read', function () {
    $sale = sold([line('4101', '5', '100.00'), line('4102', '1', '10.00')]);
    approved(saved(returning($sale, [1 => '3'])));
    $other = sold([line('4101', '5', '100.00')]);
    $lines = [...returning($sale, [1 => '3', 2 => '1'])['items'], ...returning($other, [1 => '1'])['items'], 'x', ['quantity' => '1'],
        ['original_item_id' => $sale->items()->firstOrFail()->id, 'quantity' => '']];

    $data = call('POST', '/preview', returning($sale, [], ['items' => $lines]))->assertOk()->json('data');
    expect(array_column($data['items'], 'line_no'))->toBe([2])->and($data['total'])->toBe('11.6000')->and($data['items'][0]['returnable_quantity'])->toBe('1.0000');

    // What cannot be returned shows no line: a draft, no original, a purchase as a sale, a date before the invoice still previews.
    $draft = Books::invoice('sales', party('C-001'), [line('4101', '5', '100.00')]);
    foreach ([returning($draft, [1 => '1']), returning($sale, [1 => '1'], ['original_invoice_id' => null]), returning($sale, [1 => '1'], ['type' => 'purchase_return'])] as $body) {
        expect(call('POST', '/preview', $body)->assertOk()->json('data'))->toMatchArray(['items' => [], 'total' => '0.0000']);
    }
    expect(call('POST', '/preview', returning($sale, [1 => '2'], ['invoice_date' => null]))->assertOk()->json('data'))
        ->toMatchArray(['total' => '232.0000', 'period' => null]);
});

it('the preview and the saved return of a foreign invoice agree', function () {
    $sale = sold([line('4101', '3', '33.3333', ['discount_amount' => '1.00'])], usd('3.7055'));
    $body = returning($sale, [1 => '1.5']);

    $preview = call('POST', '/preview', $body)->assertOk()->json('data');
    $return = saved($body);

    expect(array_intersect_key($preview, array_flip(['subtotal', 'discount_total', 'tax_total', 'total', 'base_total'])))
        ->toBe($return->only(['subtotal', 'discount_total', 'tax_total', 'total', 'base_total']));
});

it('an approval of a return locks in the order of decision 94, the original and the draft in one read', function () {
    $sale = sold([line('4101', '5', '100.00')]);
    approved(saved(returning($sale, [1 => '1'])));
    $draft = saved(returning($sale, [1 => '1']));

    $locks = Locks::during(fn () => Books::invoices()->approve(Invoice::query()->whereKey($draft->id)->sole()));

    Locks::assertCompanyFirst($locks, 'invoices');
    expect($locks[1])->toContain('order by `id` asc');
    $tables = array_map(fn (string $sql) => preg_match('/from `(\w+)`/', $sql, $m) === 1 ? $m[1].(str_ends_with($sql, 'for update') ? ' x' : ' s') : '', $locks);
    $tables = array_values(array_diff($tables, ['cost_centers s']));
    // One line where a table is locked again right after itself (the new entry's own row, once per line it gets).
    expect(array_values(array_filter($tables, fn (string $lock, int $n) => $lock !== ($tables[$n - 1] ?? null), ARRAY_FILTER_USE_BOTH)))->toBe(['tenants s', 'invoices x', 'fiscal_years s', 'periods x',
        'invoices s', 'invoice_items s', // the approved returns and their lines, read current under the original's lock (decision 159 (8))
        'document_sequences x', 'tenants s', 'fiscal_years s', 'periods x', 'journal_entries x', 'document_sequences x', 'journal_entries x', 'partners s']);
    // A save locks its original too, so it waits for an approval in flight.
    $saving = Locks::during(fn () => Books::returnOf($sale, [1 => '1']));
    Locks::assertCompanyFirst($saving, 'invoices');
    // And so does a delete, which would otherwise meet the approval's read of the returns in a deadlock (decision 159 (8)).
    $other = Books::returnOf($sale, [1 => '1']);
    $deleting = Locks::during(fn () => Books::invoices()->deleteDraft($other));
    expect($deleting)->toHaveCount(1)->and($deleting[0])->toContain("in ({$other->id}, {$sale->id})")->toContain('order by `id` asc');
});

it('data entry saves and approves a return; a viewer only reads', function () {
    $sale = sold([line('4101', '5', '100.00')]);
    [$entry, $viewer] = [User::factory()->role('data_entry')->create(), User::factory()->role('viewer')->create()];
    call('POST', '', returning($sale, [1 => '1']), $viewer)->assertForbidden();

    $id = call('POST', '', returning($sale, [1 => '1']), $entry)->assertCreated()->json('data.id');
    call('POST', "/{$id}/approve", [], $viewer)->assertForbidden();
    call('POST', "/{$id}/approve", [], $entry)->assertOk()->assertJsonPath('data.number', 'SR-2026-00001');
    call('GET', "/{$id}", [], $viewer)->assertOk()->assertJsonPath('data.can.return', false);
});
