<?php

namespace Tests\Unit\Trade\InvoiceEntryBuilder;

use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Services\EntryCalculator;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Posting\InvoiceEntryBuilder;
use App\Modules\Trade\Services\InvoiceCalculator;
use App\Support\Money;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Books;

/*
| InvoiceEntryBuilder (docs/packages/PK-07.md section 1, PK-07-P3-04): the entry of rules 4.2 and 4.3 from an
| invoice whose items, their taxes and its partner are already read, with no query (V-23, decision 150 (5)). The
| company of Books, customer C-001, supplier S-001, VAT16 on 2103 and 1105.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
    Partner::factory()->customer()->create(['code' => 'C-001']);
    Partner::factory()->supplier()->create(['code' => 'S-001']);
});

afterEach(fn () => app(TenantContext::class)->clear());

function party(string $code): Partner
{
    return Partner::query()->where('code', $code)->firstOrFail();
}

function vat(): Tax
{
    return Tax::query()->where('code', 'VAT16')->firstOrFail();
}

/**
 * An item on $account: its net and tax amounts as the approval stored them.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function item(string $account, string $net, string $tax = '0', array $with = []): array
{
    return [...['description' => 'بند', 'account_id' => Books::acc($account)->id, 'unit_price' => $net, 'line_subtotal' => $net,
        'tax_amount' => $tax, 'line_total' => $net, 'tax_id' => vat()->id], ...$with];
}

/**
 * A draft of $kind of $total with $items, numbered but not saved so, its relations read, as the approval hands it over.
 *
 * @param  list<array<string, mixed>>  $items
 * @param  array<string, mixed>  $with
 */
function invoice(string $kind, string $total, array $items, array $with = []): Invoice
{
    $invoice = Invoice::factory()->create(['type' => $kind, 'partner_id' => party($kind === 'sales' ? 'C-001' : 'S-001')->id,
        'total' => $total, ...$with]);
    foreach ($items as $n => $item) {
        InvoiceItem::factory()->for($invoice)->create(['line_no' => $n + 1, ...$item]);
    }

    $invoice->refresh()->load(['items.tax', 'partner'])->number = $kind === 'sales' ? 'SI-2026-00001' : 'PI-2026-00001';

    return $invoice;
}

/**
 * The lines built, each [account code, debit, credit].
 *
 * @return list<array{string, string, string}>
 */
function sides(Invoice $invoice): array
{
    $codes = DB::table('accounts')->pluck('code', 'id');

    return array_map(fn (array $line) => [(string) $codes[$line['account_id']], $line['debit'], $line['credit']],
        array_values(app(InvoiceEntryBuilder::class)->build($invoice)->lines));
}

it('rules example 1 gives the three lines', function () {
    $invoice = invoice('sales', '1160.0000', [item('4101', '1000.0000', '160.0000')]);

    $data = app(InvoiceEntryBuilder::class)->build($invoice);

    expect(sides($invoice))->toBe([['1102', '1160.0000', '0.0000'], ['4101', '0.0000', '1000.0000'], ['2103', '0.0000', '160.0000']])
        ->and($data->type)->toBe(JournalEntryType::SalesInvoice)
        ->and($data->entryDate)->toBe('2026-03-10')
        ->and($data->description)->toBe('فاتورة مبيعات SI-2026-00001')
        ->and($data->source)->toBe($invoice)
        ->and([$data->branchId, $data->reference])->toBe([null, null]);
});

it('one line per item keeps its cost center and description', function () {
    $center = CostCenter::query()->where('code', '11')->firstOrFail()->id;
    $invoice = invoice('sales', '348.0000', [item('4101', '100.0000', '16.0000', ['cost_center_id' => $center, 'description' => 'استشارة']),
        item('4101', '200.0000', '32.0000', ['description' => 'تدريب'])]);

    $lines = array_values(app(InvoiceEntryBuilder::class)->build($invoice)->lines);

    // Two items on one account stay two lines; the party's and the tax's line have no center and no description.
    expect(array_column($lines, 'cost_center_id'))->toBe([null, $center, null, null])
        ->and(array_column($lines, 'description'))->toBe([null, 'استشارة', 'تدريب', null])
        ->and(sides($invoice))->toBe([['1102', '348.0000', '0.0000'], ['4101', '0.0000', '100.0000'], ['4101', '0.0000', '200.0000'],
            ['2103', '0.0000', '48.0000']]);
});

it('taxes are summed by tax account', function () {
    $other = Tax::factory()->create(['rate' => '5', 'sales_account_id' => Books::acc('2105')->id, 'purchase_account_id' => vat()->purchase_account_id]);
    $invoice = invoice('sales', '453.0000', [item('4101', '100.0000', '16.0000'), item('4102', '100.0000', '5.0000', ['tax_id' => $other->id]),
        item('4101', '200.0000', '32.0000')]);

    expect(sides($invoice))->toBe([['1102', '453.0000', '0.0000'], ['4101', '0.0000', '100.0000'], ['4102', '0.0000', '100.0000'],
        ['4101', '0.0000', '200.0000'], ['2103', '0.0000', '48.0000'], ['2105', '0.0000', '5.0000']]);
});

it('a zero line is left out', function () {
    // A free item with its zero tax, and an item with no tax: neither gives a line of zero (rules 4.1, V-10).
    $invoice = invoice('sales', '100.0000', [item('4102', '0.0000', '0.0000'), item('4101', '100.0000', '0.0000', ['tax_id' => null])]);

    expect(sides($invoice))->toBe([['1102', '100.0000', '0.0000'], ['4101', '0.0000', '100.0000']]);
});

it('the control line carries the partner', function () {
    $own = Books::acc('1107');
    party('C-001')->forceFill(['receivable_account_id' => $own->id])->save();
    $usd = Books::cur('USD')->id;
    $invoice = invoice('sales', '116.0000', [item('4101', '100.0000', '16.0000')], ['currency_id' => $usd, 'exchange_rate' => '3.7055']);

    $lines = array_values(app(InvoiceEntryBuilder::class)->build($invoice)->lines);

    // The party's own receivable account, with the party on that line only; every line in the invoice's currency at its rate.
    expect(array_column($lines, 'account_id'))->toBe([$own->id, Books::acc('4101')->id, Books::acc('2103')->id])
        ->and(array_column($lines, 'partner_id'))->toBe([party('C-001')->id, null, null])
        ->and(array_column($lines, 'currency_id'))->toBe([$usd, $usd, $usd])
        ->and(array_column($lines, 'exchange_rate'))->toBe(['3.70550000', '3.70550000', '3.70550000']);
});

it('a purchase debits lines and vat_input and credits payables', function () {
    $invoice = invoice('purchase', '580.0000', [item('5101', '500.0000', '80.0000')]);

    $data = app(InvoiceEntryBuilder::class)->build($invoice);

    expect(sides($invoice))->toBe([['5101', '500.0000', '0.0000'], ['1105', '80.0000', '0.0000'], ['2101', '0.0000', '580.0000']])
        ->and(array_column(array_values($data->lines), 'partner_id'))->toBe([null, null, party('S-001')->id])
        ->and($data->type)->toBe(JournalEntryType::PurchaseInvoice)
        ->and($data->description)->toBe('فاتورة مشتريات PI-2026-00001');
});

it('a return mirrors its invoice\'s sides on the same accounts, debits first', function () {
    $sale = invoice('sales', '1160.0000', [item('4101', '1000.0000', '160.0000')]);
    $purchase = invoice('purchase', '580.0000', [item('5101', '500.0000', '80.0000')]);
    foreach ([[$sale, 'salesReturn', 'SR-2026-00001', JournalEntryType::SalesReturn, 'مرتجع مبيعات SR-2026-00001', [['4101', '1000.0000', '0.0000'],
        ['2103', '160.0000', '0.0000'], ['1102', '0.0000', '1160.0000']], [null, null, party('C-001')->id]],
        [$purchase, 'purchaseReturn', 'PR-2026-00001', JournalEntryType::PurchaseReturn, 'مرتجع مشتريات PR-2026-00001', [['2101', '580.0000', '0.0000'],
            ['5101', '0.0000', '500.0000'], ['1105', '0.0000', '80.0000']], [party('S-001')->id, null, null]]] as [$original, $kind, $number, $type, $description, $sides, $partners]) {
        $return = Invoice::factory()->{$kind}($original)->create(['total' => $original->total]);
        $line = $original->items()->sole();
        InvoiceItem::factory()->for($return)->create([...$line->only(['account_id', 'unit_price', 'line_subtotal', 'tax_amount', 'line_total', 'tax_id']), 'original_item_id' => $line->id]);
        $return->refresh()->load(['items.tax', 'partner'])->number = $number;

        $data = app(InvoiceEntryBuilder::class)->build($return);

        expect(sides($return))->toBe($sides)->and(array_column(array_values($data->lines), 'partner_id'))->toBe($partners)
            ->and($data->type)->toBe($type)->and($data->description)->toBe($description)->and($data->source)->toBe($return);
    }
});

it('makes no query', function () {
    $invoice = invoice('sales', '1160.0000', [item('4101', '1000.0000', '160.0000'), item('4102', '0.0000')]);
    $return = Invoice::factory()->salesReturn($invoice)->create()->load(['items.tax', 'partner']);

    DB::enableQueryLog();
    app(InvoiceEntryBuilder::class)->build($invoice);
    app(InvoiceEntryBuilder::class)->build($return);
    expect(DB::getQueryLog())->toBe([]);
});

it('an invoice of 249 random lines is never refused for rounding, and no difference passes half a unit a line', function (int $places) {
    // The whole way of an approval but the database: InvoiceCalculator's totals, this builder, EntryCalculator's limit (decision 165).
    $base = (new Currency)->forceFill(['id' => 1, 'code' => 'BAS', 'decimal_places' => $places]);
    $foreign = (new Currency)->forceFill(['id' => 2, 'code' => 'USD', 'decimal_places' => 2]);
    $partner = (new Partner)->forceFill(['id' => 7, 'receivable_account_id' => 1102, 'payable_account_id' => 2101]);
    $taxes = [null, (new Tax)->forceFill(['id' => 1, 'sales_account_id' => 2103, 'purchase_account_id' => 1105]),
        (new Tax)->forceFill(['id' => 2, 'sales_account_id' => 2105, 'purchase_account_id' => 1106])];
    $kinds = ['sales', 'purchase', 'sales_return', 'purchase_return'];
    $above = 0;

    foreach (range(1, 100) as $seed) {
        mt_srand($seed);
        $rate = mt_rand(0, 9).'.'.str_pad((string) mt_rand(1, 99999999), 8, '0', STR_PAD_LEFT);
        // Every third invoice repeats one price, so its lines are all off the same way: the worst that rounding makes.
        $same = $seed % 3 === 0 ? mt_rand(100, 99999) : null;
        $rows = $used = [];
        foreach (range(1, 249) as $no) {
            $used[] = $tax = $same === null ? $taxes[mt_rand(0, 2)] : null;
            $rows[] = ['quantity' => '1', 'unit_price' => bcdiv((string) ($same ?? mt_rand(1, 999999)), '100', 2), 'tax_rate' => [null => null, 1 => '16', 2 => '5'][$tax?->id]];
        }
        $totals = (new InvoiceCalculator)->calculate($rows, $seed % 2 === 0, $foreign, $rate, $base);
        $invoice = (new Invoice)->forceFill(['type' => $kinds[$seed % 4], 'number' => "SI-{$seed}", 'invoice_date' => '2026-03-10', 'currency_id' => 2,
            'exchange_rate' => $rate, 'total' => $totals->total]);
        $invoice->setRelation('partner', $partner)->setRelation('items', collect($totals->lines)->map(fn (array $line, int $n) => (new InvoiceItem)
            ->forceFill(['account_id' => 4101, 'line_subtotal' => $line['line_subtotal'], 'tax_amount' => $line['tax_amount']])->setRelation('tax', $used[$n])));

        $data = (new InvoiceEntryBuilder)->build($invoice);
        $entry = (new EntryCalculator)->calculate(array_values($data->lines), $base, 5302, $data->type);

        $size = str_starts_with($entry->difference, '-') ? Money::negate($entry->difference) : $entry->difference;
        $halves = Money::mul($size, (string) (2 * 10 ** $places)); // the difference counted in halves of the smallest unit
        expect([$seed, $entry->balanced, Money::compare($halves, (string) count($data->lines)) <= 0])->toBe([$seed, true, true])
            ->and($entry->lines[$invoice->type->isReturn() === $invoice->type->isSales() ? count($data->lines) - 1 : 0])->toContain(Money::format($totals->baseTotal));
        $above += Money::compare($size, '0.05') > 0 ? 1 : 0;
    }

    // The old limit would have refused some of them, so the seeds do reach past it.
    expect($above)->toBeGreaterThan(0);
})->with([2, 3]);
