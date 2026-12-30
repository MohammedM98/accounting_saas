<?php

namespace Tests\Feature\Trade\InvoicesList;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Http\Resources\InvoiceListResource;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Queries\InvoiceList;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
| The invoice lists of S3-05, S3-07 and S3-10 with their statistics, and the list's Excel file (docs/packages/PK-07.md section 1,
| PK-07-P3-05). Invoices are approved by InvoiceService; a paid part is written raw until PK-08, and a return is of
| one line's units at 1.00 each. The company of section 2 (Books), on 15/03/2026 in Asia/Hebron.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    travelTo('2026-03-15 10:00:00');
});
afterEach(fn () => app(TenantContext::class)->clear());

/**
 * @param  array<string, mixed>  $query
 * @return TestResponse<Response>
 */
function call(User $user, string $method, string $uri, array $query = []): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs($user, 'web')->json($method, $uri, $query);
}

/**
 * The list of $type.
 *
 * @param  array<string, mixed>  $filter
 * @param  array<string, mixed>  $query
 * @return TestResponse<Response>
 */
function invoices(User $user, array $filter = [], array $query = [], string $type = 'sales'): TestResponse
{
    return call($user, 'GET', '/api/v1/invoices', ['filter' => ['type' => $type] + $filter] + $query);
}

/** @param  array<string, mixed>  $with */
function customer(string $code = 'C-001', array $with = []): Partner
{
    return Partner::query()->where('code', $code)->first() ?? Partner::factory()->customer()->create($with + ['code' => $code, 'name' => "عميل {$code}"]);
}

function supplier(string $code = 'S-001'): Partner
{
    return Partner::query()->where('code', $code)->first() ?? Partner::factory()->supplier()->create(['code' => $code, 'name' => "مورد {$code}"]);
}

/**
 * An approved sales invoice of C-001 for $total without tax; $paid of it written raw with its state.
 *
 * @param  array<string, mixed>  $head
 */
function sold(string $total, string $date = '2026-03-10', array $head = [], ?string $paid = null, ?Partner $partner = null): Invoice
{
    $invoice = Books::invoices()->approve(Books::invoice('sales', $partner ?? customer(), [Books::item('4101', '1', ['quantity' => $total])], ['invoice_date' => $date, ...$head]));

    return $paid === null ? $invoice : paid($invoice, $paid);
}

function paid(Invoice $invoice, string $amount, string $status = 'partially_paid'): Invoice
{
    DB::table('invoices')->where('id', $invoice->id)->update(['paid_amount' => $amount, 'status' => $status]);

    return $invoice->refresh();
}

/** @param  array<string, mixed>  $head */
function bought(string $total, string $date = '2026-03-10', array $head = []): Invoice
{
    return Books::invoices()->approve(Books::invoice('purchase', supplier(), [Books::item('5101', '1', ['quantity' => $total])], ['invoice_date' => $date, ...$head]));
}

/** An approved return of $total of $original, whose line is $total units at 1.00. */
function returned(Invoice $original, string $total, string $date): Invoice
{
    return Books::invoices()->approve(Books::returnOf($original, [1 => $total], ['invoice_date' => $date]));
}

/** @return array{value: int|string, previous: int|string|null, change: string|null} */
function figure(int|string $value, int|string|null $previous = null, ?string $change = null): array
{
    return ['value' => $value, 'previous' => $previous, 'change' => $change];
}

/**
 * @param  TestResponse<Response>  $response
 * @return list<int>
 */
function ids(TestResponse $response): array
{
    return array_column((array) $response->assertOk()->json('data'), 'id');
}

/** @return list<list<Cell>> the cells of the first sheet of an Excel file */
function sheet(string $xlsx): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($path, $xlsx);
    try {
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_values($row->cells);
            }
            break;
        }
        $reader->close();

        return $rows;
    } finally {
        unlink($path);
    }
}

/** @return list<list<mixed>> */
function values(string $xlsx): array
{
    return array_map(fn (array $cells) => array_map(fn (Cell $cell) => $cell->getValue(), $cells), sheet($xlsx));
}

// The acceptance examples of S3-05, S3-07 and S3-10 part 8 by name: what the API gives of each; the rest is the screens' (PK-07-P4-01, P4-02, P4-08).

it('Given an approved invoice due 10/03/2026 with 400.00 of 1,160.00 paid, when the list opens on 15/03/2026, then the row shows مدفوعة جزئياً with the badge متأخرة and an open balance of 760.00, all from the API', function () {
    $owner = Books::company();
    $branch = Branch::query()->sole();
    $invoice = sold('1160.00', '2026-03-01', ['due_date' => '2026-03-10', 'branch_id' => $branch->id], paid: '400');

    $list = invoices($owner)->assertOk();

    expect($list->json('data'))->toBe([[
        'id' => $invoice->id,
        'type' => 'sales',
        'number' => 'SI-2026-00001',
        'status' => 'partially_paid',
        'invoice_date' => '2026-03-01',
        'due_date' => '2026-03-10',
        'partner' => ['id' => customer()->id, 'code' => 'C-001', 'name' => 'عميل C-001'],
        'currency' => ['id' => Books::cur('ILS')->id, 'code' => 'ILS', 'decimal_places' => 2],
        'exchange_rate' => '1.00000000',
        'total' => '1160.0000',
        'paid_amount' => '400.0000',
        'returned_total' => '0.0000',
        'open_balance' => '760.0000',
        'base_total' => '1160.0000',
        'base_open_balance' => '760.0000',
        'is_overdue' => true,
        'days_overdue' => 5,
        'reference' => null,
        'original_invoice' => null,
        'branch' => ['id' => $branch->id, 'name' => $branch->name],
        'created_by' => ['id' => $owner->id, 'name' => 'سامي'],
        'approved_at' => $invoice->approved_at?->toJSON(),
    ]])->and($list->json('meta'))->toBe(['page' => 1, 'per_page' => 25, 'total' => 1, 'currency_code' => 'ILS', 'stats' => [
        'count' => figure(1), 'invoiced' => figure('1160.0000'), 'collected' => figure('400.0000'), 'overdue' => figure('760.0000'), 'overdue_count' => figure(1)]]);
});

it('Given two drafts and one approved invoice ticked, when the bulk bar shows, then "حذف المسودات" is disabled; a direct DELETE of the approved one is refused with document_not_draft', function () {
    $owner = Books::company();
    $drafts = [Books::invoice('sales', customer(), [Books::item('4101', '10')])->id, Books::invoice('sales', customer(), [Books::item('4101', '20')])->id];
    $approved = sold('30');

    // The states the bulk bar reads.
    expect(array_count_values(array_column((array) invoices($owner, ['ids' => [...$drafts, $approved->id]])->json('data'), 'status')))
        ->toBe(['approved' => 1, 'draft' => 2]);
    call($owner, 'DELETE', "/api/v1/invoices/{$approved->id}")->assertConflict()->assertJsonPath('code', 'document_not_draft');
    expect(Invoice::query()->count())->toBe(3);
});

it('Given the filtered range is March, when the strip loads, then "إجمالي المفوتر" compares March with February under "عن الفترة السابقة"; the March stats compare with February', function () {
    $owner = Books::company();
    sold('100', '2026-01-31');
    sold('400', '2026-02-01', paid: '100');
    sold('400', '2026-02-28');
    sold('1000', '2026-03-01', paid: '250');
    sold('200', '2026-03-31');
    sold('55', '2026-04-01');
    Books::invoice('sales', customer(), [Books::item('4101', '999')]); // a draft never counts
    bought('70'); // nor another type

    $march = ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'];
    expect(invoices($owner, $march)->json('meta.stats'))->toBe([
        'count' => figure(2, 2, '0.00'),
        'invoiced' => figure('1200.0000', '800.0000', '50.00'),
        'collected' => figure('250.0000', '100.0000', '150.00'),
        'overdue' => figure('750.0000'), // the invoice of 01/03 alone: 31/03 is after today
        'overdue_count' => figure(1),
    ]);
    // The status filter, the page and the sort leave the strip alone; the other filters do not.
    expect(invoices($owner, $march + ['status' => 'draft'], ['per_page' => 1, 'sort' => 'total'])->json('meta.stats.invoiced'))->toBe(figure('1200.0000', '800.0000', '50.00'))
        ->and(invoices($owner, $march, ['search' => 'nothing'])->json('meta.stats.invoiced'))->toBe(figure('0.0000', '0.0000'));
    // A range of whole months against as many whole months: January holds 100, December of 2025 nothing.
    expect(invoices($owner, ['date_from' => '2026-02-01', 'date_to' => '2026-03-31'])->json('meta.stats.invoiced'))->toBe(figure('2000.0000', '100.0000', '1900.00'));
    // Any other range against the same number of days just before: 11/02 to 28/02 before 01/03 to 18/03.
    expect(invoices($owner, ['date_from' => '2026-03-01', 'date_to' => '2026-03-18'])->json('meta.stats.invoiced'))->toBe(figure('1000.0000', '400.0000', '150.00'));
    // A fall, rounded half up to two places: (55 - 1200) / 1200.
    expect(invoices($owner, ['date_from' => '2026-04-01', 'date_to' => '2026-04-30'])->json('meta.stats.invoiced'))->toBe(figure('55.0000', '1200.0000', '-95.42'));
    // Nothing before it: no change; an open range: no comparison.
    expect(invoices($owner, ['date_from' => '2026-01-01', 'date_to' => '2026-01-31'])->json('meta.stats.invoiced'))->toBe(figure('100.0000', '0.0000'))
        ->and(invoices($owner, ['date_from' => '2026-03-01'])->json('meta.stats.invoiced'))->toBe(figure('1255.0000'));
});

it('Given an approved invoice, when its row is clicked, then S3-09 opens, never S3-06; Given a viewer, when the list opens, then print and export are there', function () {
    Books::company();
    $invoice = sold('100');
    $viewer = User::factory()->role('viewer')->create();

    // The row says it is no draft; the viewer reads it and its file, and writes nothing.
    expect(invoices($viewer)->assertOk()->json('data.0.status'))->toBe('approved');
    expect(call($viewer, 'GET', "/api/v1/invoices/{$invoice->id}")->assertOk()->json('data.can'))
        ->toBe(['update' => false, 'approve' => false, 'delete' => false, 'return' => false, 'settle' => false]);
    call($viewer, 'GET', '/api/v1/invoices/export', ['format' => 'xlsx', 'filter' => ['type' => 'sales']])->assertOk();
    call($viewer, 'DELETE', "/api/v1/invoices/{$invoice->id}")->assertForbidden();
});

it('Given a purchase invoice with the supplier\'s number F-889, when the search is F-889, then that invoice shows', function () {
    $owner = Books::company();
    $wanted = bought('580', head: ['reference' => 'F-889']);
    bought('100', head: ['reference' => 'F-900']);

    $list = invoices($owner, query: ['search' => 'F-889'], type: 'purchase');

    expect(ids($list))->toBe([$wanted->id])->and($list->json('data.0.reference'))->toBe('F-889')
        // By number and by the party's name too; a wildcard is a character.
        ->and(ids(invoices($owner, query: ['search' => (string) $wanted->number], type: 'purchase')))->toBe([$wanted->id])
        ->and(ids(invoices($owner, query: ['search' => 'مورد S-001'], type: 'purchase')))->toHaveCount(2)
        ->and(ids(invoices($owner, query: ['search' => '%'], type: 'purchase')))->toBe([]);
});

it('Given an approved purchase invoice with an open balance, when its row menu opens, then it has "تسجيل سند صرف" and no "تسجيل سند قبض"', function () {
    $owner = Books::company();
    bought('580');

    expect(invoices($owner, type: 'purchase')->json('data.0'))->toMatchArray(['type' => 'purchase', 'status' => 'approved', 'open_balance' => '580.0000']);
});

it('Given an approved invoice ticked alone, when "حذف المسودات" is pressed through a direct DELETE, then it is refused with document_not_draft', function () {
    $owner = Books::company();
    $approved = bought('580');

    call($owner, 'DELETE', "/api/v1/invoices/{$approved->id}")->assertConflict()->assertJsonPath('code', 'document_not_draft');
});

it('Given two invoices due in the next 7 days, when the strip loads, then "المستحق خلال 7 أيام" shows their base open balance and no comparison', function () {
    $owner = Books::company();
    bought('100', head: ['due_date' => '2026-03-15']); // today
    paid(bought('50', head: ['due_date' => '2026-03-22', 'currency_id' => Books::cur('USD')->id, 'exchange_rate' => '3.7']), '10'); // 40 × 3.7
    bought('7', head: ['due_date' => '2026-03-23']);
    bought('9', head: ['due_date' => '2026-03-14']);
    bought('11'); // no due date: nothing falls due

    expect(invoices($owner, type: 'purchase')->json('meta.stats'))->toBe(['count' => figure(5), 'invoiced' => figure('312.0000'),
        'collected' => figure('37.0000'), 'due_soon' => figure('248.0000')]);
});

it('Given two approved sales returns in March, when /returns?type=sales_return is filtered to March, then both show with their original invoice\'s number linked, and the strip shows their count and base total', function () {
    $owner = Books::company();
    $original = sold('1000', '2026-02-10');
    $other = sold('500', '2026-02-11');
    $first = returned($original, '208.80', '2026-03-12');
    $second = returned($original, '100', '2026-03-13');
    returned($other, '40', '2026-02-20');

    $list = invoices($owner, ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'], type: 'sales_return');

    expect(ids($list))->toBe([$second->id, $first->id])
        ->and(array_column((array) $list->json('data'), 'original_invoice'))->toBe(array_fill(0, 2, ['id' => $original->id, 'number' => 'SI-2026-00001']))
        ->and($list->json('meta.stats'))->toBe(['count' => figure(2, 1, '100.00'), 'returned' => figure('308.8000', '40.0000', '672.00')])
        // A return is never paid nor overdue.
        ->and($list->json('data.0'))->toMatchArray(['open_balance' => null, 'base_open_balance' => null, 'is_overdue' => false, 'days_overdue' => 0])
        // The returns of one invoice, and the search by the original's number.
        ->and(ids(invoices($owner, ['original_invoice_id' => $original->id], type: 'sales_return')))->toBe([$second->id, $first->id])
        ->and(ids(invoices($owner, query: ['search' => 'SI-2026-00002'], type: 'sales_return')))->toHaveCount(1);
});

it('Given "مرتجع جديد" and a customer whose only invoice is a draft, when the dialog lists invoices, then it shows "لا فواتير معتمدة لهذا الطرف"', function () {
    $owner = Books::company();
    Books::invoice('sales', customer(), [Books::item('4101', '10')]);
    $sold = sold('30', partner: customer('C-002'));
    $filter = fn (string $code) => ['partner_id' => customer($code)->id, 'status' => 'approved,partially_paid,paid'];

    expect(ids(invoices($owner, $filter('C-001'))))->toBe([])->and(ids(invoices($owner, $filter('C-002'))))->toBe([$sold->id]);
});

it('Given an approved return, when a direct DELETE is sent for it, then it is refused with document_not_draft; Given a viewer, when the list opens, then it only reads', function () {
    $owner = Books::company();
    $return = returned(sold('100'), '10', '2026-03-12');

    call($owner, 'DELETE', "/api/v1/invoices/{$return->id}")->assertConflict()->assertJsonPath('code', 'document_not_draft');
    expect(ids(invoices(User::factory()->role('viewer')->create(), type: 'sales_return')))->toBe([$return->id]);
});

// The step's own cases.

it('filter[type] is required', function () {
    $owner = Books::company();

    foreach (['/api/v1/invoices' => [], '/api/v1/invoices/export' => ['format' => 'xlsx']] as $uri => $query) {
        call($owner, 'GET', $uri, $query)->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('filter.type');
        call($owner, 'GET', $uri, $query + ['filter' => ['type' => 'quote']])->assertUnprocessable()->assertJsonValidationErrors('filter.type');
    }
});

it('refuses a filter, a sort or a page it does not know', function (array $query, string $field) {
    $owner = Books::company();

    call($owner, 'GET', '/api/v1/invoices', array_replace_recursive(['filter' => ['type' => 'sales']], $query))
        ->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors($field);
})->with([
    'status' => [['filter' => ['status' => 'approved,open']], 'filter.status'],
    'an empty state in the list' => [['filter' => ['status' => 'approved,']], 'filter.status'],
    'overdue' => [['filter' => ['overdue' => '0']], 'filter.overdue'],
    'open' => [['filter' => ['open' => 'yes']], 'filter.open'],
    'date order' => [['filter' => ['date_from' => '2026-03-02', 'date_to' => '2026-03-01']], 'filter.date_to'],
    'partner' => [['filter' => ['partner_id' => 999999]], 'filter.partner_id'],
    'original' => [['filter' => ['original_invoice_id' => 999999]], 'filter.original_invoice_id'],
    '101 ids' => [['filter' => ['ids' => range(1, 101)]], 'filter.ids'],
    'an unknown filter' => [['filter' => ['number' => 'SI']], 'filter'],
    'sort' => [['sort' => 'base_open_balance'], 'sort'],
    'per_page' => [['per_page' => 101], 'per_page'],
]);

it('says a range that ends before it starts in Arabic, beside its dates', function () {
    invoices(Books::company(), ['date_from' => '2026-03-02', 'date_to' => '2026-03-01'])->assertUnprocessable()
        ->assertJsonPath('errors', ['filter.date_to' => ['تاريخ النهاية قبل تاريخ البداية']]);
});

it('a range whose comparison falls before the first date of the database, or whose change is too large, has none', function () {
    $owner = Books::company();
    sold('0.01', '2026-02-10');
    sold('50000000000', '2026-03-10');

    foreach ([['2000-01-01', '9999-12-31'], ['0002-01-01', '2026-12-31']] as [$from, $to]) {
        expect(invoices($owner, ['date_from' => $from, 'date_to' => $to])->assertOk()->json('meta.stats.invoiced'))->toBe(figure('50000000000.0100'));
    }
    // Five million million times as much: no percentage fits an amount's 14 digits.
    expect(invoices($owner, ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'])->assertOk()->json('meta.stats.invoiced'))
        ->toBe(figure('50000000000.0000', '0.0100'));
});

it('overdue is calculated in Asia/Hebron', function () {
    $owner = Books::company();
    $due = sold('100', '2026-03-01', ['due_date' => '2026-03-14']);
    $undated = sold('60', '2026-03-13'); // no due date: overdue from the day after its own date
    $paid = paid(sold('70', '2026-03-01'), '70', 'paid');
    Books::invoice('sales', customer(), [Books::item('4101', '10')], ['invoice_date' => '2026-03-01']); // a draft is never overdue

    // 21:30 UTC on the 14th is 23:30 there, still the due day; 22:30 UTC is 00:30 of the 15th.
    travelTo('2026-03-14 21:30:00');
    expect(ids(invoices($owner, ['overdue' => '1'])))->toBe([$undated->id])
        ->and(invoices($owner)->json('meta.stats.overdue'))->toBe(figure('60.0000'));
    travelTo('2026-03-14 22:30:00');
    $list = invoices($owner, ['overdue' => '1']);
    expect(ids($list))->toBe([$undated->id, $due->id])
        ->and(array_column((array) $list->json('data'), 'days_overdue'))->toBe([2, 1])
        ->and($list->json('meta.stats'))->toMatchArray(['overdue' => figure('160.0000'), 'overdue_count' => figure(2), 'count' => figure(2)])
        ->and(array_column((array) invoices($owner)->json('data'), 'is_overdue', 'id')[$paid->id])->toBeFalse();
});

it('filter[open] gives the oldest due date first and never a return', function () {
    $owner = Books::company();
    $april = sold('100', '2026-03-01', ['due_date' => '2026-04-10']);
    $undated = sold('20', '2026-03-12');
    $march = sold('300', '2026-03-02', ['due_date' => '2026-03-20'], paid: '100');
    $settled = sold('40', '2026-03-01');
    DB::table('invoices')->where('id', $settled->id)->update(['returned_total' => '40']); // nothing left open
    paid(sold('50', '2026-03-01'), '50', 'paid');
    Books::invoice('sales', customer(), [Books::item('4101', '10')]);
    returned($april, '10', '2026-03-12');

    expect(ids(invoices($owner, ['open' => '1'])))->toBe([$undated->id, $march->id, $april->id])
        ->and(ids(invoices($owner, ['open' => '1'], ['sort' => '-total'])))->toBe([$march->id, $april->id, $undated->id])
        ->and(ids(invoices($owner, ['open' => '1'], type: 'sales_return')))->toBe([]);
});

it('the open balance, overdue and the strip follow a partial and a full return', function () {
    $owner = Books::company();
    $usd = ['currency_id' => Books::cur('USD')->id, 'exchange_rate' => '3.7055'];
    [$part, $full, $foreign] = [sold('100', '2026-03-01'), sold('40', '2026-03-01'), sold('100', '2026-03-01', $usd)];
    [$soon, $gone] = [bought('30', '2026-03-10', ['due_date' => '2026-03-18']), bought('20', '2026-03-10', ['due_date' => '2026-03-18'])];
    $march = ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'];
    expect(invoices($owner, $march)->json('meta.stats'))->toMatchArray(['invoiced' => figure('510.5500', '0.0000'), 'overdue' => figure('510.5500'), 'overdue_count' => figure(3)])
        ->and(invoices($owner, type: 'purchase')->json('meta.stats.due_soon'))->toBe(figure('50.0000'));

    Books::company('again@amal.test'); // the rows of another company change nothing
    app(TenantContext::class)->set((int) $owner->tenant_id);
    Auth::setUser($owner);
    foreach ([[$part, '30'], [$full, '40'], [$foreign, '50'], [$soon, '10'], [$gone, '20']] as [$original, $total]) {
        returned($original, $total, '2026-03-12');
    }

    $list = invoices($owner, $march, ['sort' => 'number']);
    expect(array_map(fn (array $row) => [$row['status'], $row['returned_total'], $row['open_balance'], $row['base_open_balance'], $row['is_overdue']], (array) $list->json('data')))->toBe([
        ['approved', '30.0000', '70.0000', '70.0000', true],
        ['cancelled', '40.0000', '0.0000', '0.0000', false],
        ['approved', '50.0000', '50.0000', '185.2800', true],
    ])
        // What was invoiced stays; what is overdue is what is still open.
        ->and($list->json('meta.stats'))->toMatchArray(['count' => figure(3, 0), 'invoiced' => figure('510.5500', '0.0000'), 'overdue' => figure('255.2800'), 'overdue_count' => figure(2)])
        ->and(ids(invoices($owner, ['overdue' => '1'])))->not->toContain($full->id)->toHaveCount(2)
        ->and(ids(invoices($owner, ['open' => '1'])))->toBe([$part->id, $foreign->id])
        ->and(ids(invoices($owner, ['status' => 'cancelled'])))->toBe([$full->id])
        ->and(invoices($owner, type: 'purchase')->json('meta.stats.due_soon'))->toBe(figure('20.0000'))
        ->and(invoices($owner, $march, type: 'sales_return')->json('meta.stats'))->toBe(['count' => figure(3, 0), 'returned' => figure('255.2800', '0.0000')]);
});

it('a USD invoice counts in base at its own rate, and a credit is below zero', function () {
    $owner = Books::company();
    $usd = sold('100', head: ['currency_id' => Books::cur('USD')->id, 'exchange_rate' => '3.7055'], paid: '33.33');
    $credit = paid(sold('100'), '60');
    DB::table('invoices')->where('id', $credit->id)->update(['returned_total' => '58']);

    $list = invoices($owner, query: ['sort' => 'open_balance']);

    expect(ids($list))->toBe([$credit->id, $usd->id])
        ->and($list->json('data.0'))->toMatchArray(['open_balance' => '-18.0000', 'base_open_balance' => '-18.0000', 'is_overdue' => false])
        ->and($list->json('data.1'))->toMatchArray(['open_balance' => '66.6700', 'base_open_balance' => '247.0500', 'base_total' => '370.5500'])
        // 33.33 × 3.7055 = 123.504315
        ->and($list->json('meta.stats.collected'))->toBe(figure('183.5000'))
        ->and($list->json('meta.stats.overdue'))->toBe(figure('247.0500'));
});

it('sorts by every column of the contract, newest first by default, and filters by currency, branch and ids', function () {
    $owner = Books::company();
    $branch = Branch::query()->sole();
    $a = sold('300', '2026-03-05', ['due_date' => '2026-03-30'], partner: customer('C-009', ['name' => 'باسم']));
    $b = sold('100', '2026-03-10', ['due_date' => '2026-03-20', 'branch_id' => $branch->id], partner: customer('C-008', ['name' => 'أحمد']));
    $c = sold('90', '2026-03-10', ['due_date' => '2026-03-25', 'currency_id' => Books::cur('USD')->id, 'exchange_rate' => '3.7'], partner: customer('C-007', ['name' => 'تامر']));
    $draft = Books::invoice('sales', customer('C-008'), [Books::item('4101', '5')], ['invoice_date' => '2026-03-01']);
    $sorted = fn (string $sort) => ids(invoices($owner, query: ['sort' => $sort]));

    expect(ids(invoices($owner)))->toBe([$c->id, $b->id, $a->id, $draft->id])
        ->and($sorted('invoice_date'))->toBe([$draft->id, $a->id, $b->id, $c->id])
        ->and($sorted('-number'))->toBe([$c->id, $b->id, $a->id, $draft->id])
        ->and($sorted('due_date'))->toBe([$draft->id, $b->id, $c->id, $a->id])
        ->and($sorted('-total'))->toBe([$a->id, $b->id, $c->id, $draft->id])
        ->and($sorted('-base_total'))->toBe([$c->id, $a->id, $b->id, $draft->id])
        ->and($sorted('-open_balance'))->toBe([$a->id, $b->id, $c->id, $draft->id])
        ->and($sorted('partner_name'))->toBe([$draft->id, $b->id, $a->id, $c->id])
        ->and(ids(invoices($owner, ['currency_id' => Books::cur('USD')->id])))->toBe([$c->id])
        ->and(ids(invoices($owner, ['branch_id' => $branch->id])))->toBe([$b->id])
        ->and(ids(invoices($owner, ['ids' => [$a->id, $draft->id]])))->toBe([$a->id, $draft->id])
        // A draft has no number, and no base amount before its approval fixes the rate.
        ->and(invoices($owner, ['status' => 'draft'])->json('data.0'))->toMatchArray(['number' => null, 'total' => '5.0000', 'base_total' => null,
            'open_balance' => null, 'base_open_balance' => null, 'approved_at' => null]);
});

it('never counts another company\'s invoices', function () {
    $other = Books::company('owner@other.test');
    $theirs = sold('777', head: ['due_date' => '2026-03-11']);
    $owner = Books::company();
    $ours = sold('100');

    $list = invoices($owner, ['ids' => [$theirs->id, $ours->id]]);
    expect(ids($list))->toBe([$ours->id])
        ->and($list->json('meta.total'))->toBe(1)
        ->and(invoices($owner)->json('meta.stats'))->toBe(['count' => figure(1), 'invoiced' => figure('100.0000'), 'collected' => figure('0.0000'),
            'overdue' => figure('100.0000'), 'overdue_count' => figure(1)])
        ->and(ids(invoices($other)))->toBe([$theirs->id]);
    invoices($owner, ['partner_id' => $theirs->partner_id])->assertUnprocessable()->assertJsonValidationErrors('filter.partner_id');
    invoices($owner, ['original_invoice_id' => $theirs->id], type: 'sales_return')->assertUnprocessable()->assertJsonValidationErrors('filter.original_invoice_id');
    expect(array_column(values(call($owner, 'GET', '/api/v1/invoices/export', ['format' => 'xlsx', 'filter' => ['type' => 'sales', 'ids' => [$theirs->id, $ours->id]]])
        ->assertOk()->streamedContent()), 5))->toBe(['الإجمالي (بعملة الفاتورة)', '100.0000']);
});

it('a page of 25 invoices takes at most 3 queries', function () {
    $owner = Books::company();
    foreach (range(1, 30) as $n) {
        sold((string) $n, head: ['branch_id' => Branch::query()->value('id')], partner: customer(sprintf('C-%03d', $n)));
    }
    returned(Invoice::query()->firstOrFail(), '1', '2026-03-12');
    $filters = ['type' => 'sales', 'date' => '2026-03-15', 'sort' => '-invoice_date', 'page' => 1, 'per_page' => 25, 'date_from' => '2026-03-01', 'date_to' => '2026-03-31'];

    foreach ([[], ['sort' => 'open_balance'], ['sort' => 'partner_name', 'search' => 'عميل'], ['open' => true, 'sort' => null], ['type' => 'sales_return']] as $with) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        // The whole answer of the list: the rows, the strip and the base currency.
        $list = app(InvoiceList::class);
        $page = $list->page([...$filters, ...$with]);
        $rows = InvoiceListResource::collection($page->items())->resolve();
        $meta = $list->stats([...$filters, ...$with]);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        expect(count($queries))->toBeLessThanOrEqual(3)
            ->and($rows)->toHaveCount(isset($with['type']) ? 1 : 25)
            ->and($meta['currency_code'])->toBe('ILS')
            ->and($rows[0]['partner']['name'])->toStartWith('عميل');
    }
    // And over HTTP the rows of the invoices are read by those three alone.
    DB::flushQueryLog();
    DB::enableQueryLog();
    invoices($owner)->assertOk();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    expect(array_filter($queries, fn (string $sql) => str_contains($sql, '`invoices`')))->toHaveCount(3);
});

it('exports the filtered list as the screen names its columns, amounts as text', function () {
    $owner = Books::company();
    $branch = Branch::query()->sole();
    $invoice = sold('1160', '2026-03-01', ['due_date' => '2026-03-10', 'branch_id' => $branch->id], paid: '400');
    Books::invoice('sales', customer(), [Books::item('4101', '5')], ['invoice_date' => '2026-02-01']);
    sold('9', '2026-01-05');
    $purchase = bought('580', head: ['reference' => 'F-889']);
    returned($invoice, '100', '2026-03-12');
    returned($purchase, '58', '2026-03-12');
    $export = fn (array $filter) => call($owner, 'GET', '/api/v1/invoices/export', ['format' => 'xlsx', 'filter' => $filter])->assertOk();

    $response = $export(['type' => 'sales', 'date_from' => '2026-02-01']);
    expect($response->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and(rawurldecode((string) $response->headers->get('Content-Disposition')))->toContain('فواتير المبيعات 2026-03-15.xlsx');
    $xlsx = $response->streamedContent();
    expect(values($xlsx))->toBe([
        ['رقم الفاتورة', 'التاريخ', 'العميل', 'الاستحقاق', 'العملة', 'الإجمالي (بعملة الفاتورة)', 'الإجمالي (عملة الأساس)', 'المدفوع (بعملة الفاتورة)',
            'المتبقي (بعملة الفاتورة)', 'الحالة', 'متأخرة', 'الفرع'],
        ['SI-2026-00001', '2026-03-01', 'عميل C-001', '2026-03-10', 'ILS', '1160.0000', '1160.0000', '400.0000', '660.0000', 'مدفوعة جزئياً', 'متأخرة', $branch->name],
        ['مسودة', '2026-02-01', 'عميل C-001', '', 'ILS', '5.0000', '—', '0.0000', '—', 'مسودة', '', ''],
    ]);
    expect(sheet($xlsx)[1][5])->toBeInstanceOf(StringCell::class);

    // Each kind has its own columns and title.
    expect(values($export(['type' => 'purchase'])->streamedContent()))->toBe([
        ['رقم الفاتورة', 'رقم فاتورة المورد', 'التاريخ', 'المورد', 'الاستحقاق', 'العملة', 'الإجمالي (بعملة الفاتورة)', 'الإجمالي (عملة الأساس)',
            'المدفوع (بعملة الفاتورة)', 'المتبقي (بعملة الفاتورة)', 'الحالة', 'متأخرة', 'الفرع'],
        [$purchase->number, 'F-889', '2026-03-10', 'مورد S-001', '', 'ILS', '580.0000', '580.0000', '0.0000', '522.0000', 'معتمدة', 'متأخرة', ''],
    ])->and(values($export(['type' => 'sales_return'])->streamedContent()))->toBe([
        ['رقم المرتجع', 'التاريخ', 'العميل', 'الفاتورة الأصلية', 'العملة', 'الإجمالي (بعملة المرتجع)', 'الإجمالي (عملة الأساس)', 'الحالة', 'الفرع'],
        ['SR-2026-00001', '2026-03-12', 'عميل C-001', 'SI-2026-00001', 'ILS', '100.0000', '100.0000', 'معتمدة', ''],
    ])->and(values($export(['type' => 'purchase_return'])->streamedContent()))->toBe([
        ['رقم المرتجع', 'التاريخ', 'المورد', 'الفاتورة الأصلية', 'رقم إشعار المورد', 'العملة', 'الإجمالي (بعملة المرتجع)', 'الإجمالي (عملة الأساس)', 'الحالة', 'الفرع'],
        ['PR-2026-00001', '2026-03-12', 'مورد S-001', $purchase->number, '', 'ILS', '58.0000', '58.0000', 'معتمدة', ''],
    ]);

    // Excel only, never a page.
    call($owner, 'GET', '/api/v1/invoices/export', ['format' => 'pdf', 'filter' => ['type' => 'sales']])->assertUnprocessable()->assertJsonValidationErrors('format');
    call($owner, 'GET', '/api/v1/invoices/export', ['format' => 'xlsx', 'page' => 2, 'filter' => ['type' => 'sales']])->assertUnprocessable()->assertJsonValidationErrors('page');
});

it('the export refuses 10,001 rows', function () {
    $owner = Books::company();
    $row = ['tenant_id' => $owner->tenant_id, 'type' => 'sales', 'status' => 'draft', 'partner_id' => customer()->id, 'invoice_date' => '2026-03-10',
        'currency_id' => Books::cur('ILS')->id, 'exchange_rate' => '1', 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now()];
    foreach (array_chunk(array_fill(0, 10001, $row), 2000) as $chunk) {
        DB::table('invoices')->insert($chunk); // ten thousand drafts in a few inserts; nothing booked
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    call($owner, 'GET', '/api/v1/invoices/export', ['format' => 'xlsx', 'filter' => ['type' => 'sales']])->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('filter');
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    // Refused on the count, before a row is read.
    expect(array_filter($queries, fn (string $sql) => str_contains($sql, 'select `invoices`.*')))->toBe([]);

    // 10,000 is allowed: a narrower filter exports.
    DB::table('invoices')->where('tenant_id', $owner->tenant_id)->limit(1)->update(['invoice_date' => '2026-03-11']);
    expect(values(call($owner, 'GET', '/api/v1/invoices/export', ['format' => 'xlsx', 'filter' => ['type' => 'sales', 'date_to' => '2026-03-10']])
        ->assertOk()->streamedContent()))->toHaveCount(10001);
});
