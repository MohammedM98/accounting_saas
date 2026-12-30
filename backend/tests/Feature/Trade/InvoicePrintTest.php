<?php

namespace Tests\Feature\Trade\InvoicePrint;

use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;
use Tests\Support\PdfText;

use function Pest\Laravel\actingAs;

/*
| The print layout of S3-09 as a PDF (docs/packages/PK-07.md section 1, PK-07-P3-05): GET /api/v1/invoices/{id}/export and
| GET /api/v1/invoices/print, through Exporter on invoices.view, and total_in_words of GET /api/v1/invoices/{id}. The company
| of section 2 (Books) with a tax number, an address, a phone and a footer.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

function company(?string $taxNumber = '562314789'): User
{
    $owner = Books::company();
    Tenant::query()->whereKey($owner->tenant_id)->update(['legal_name' => 'شركة الأمل المساهمة الخصوصية', 'tax_number' => $taxNumber]);
    foreach (['company_address' => 'رام الله، شارع الإرسال', 'company_phone' => '022951234', 'invoice_footer' => 'شكراً لتعاملكم معنا'] as $key => $value) {
        TenantSetting::query()->create(['key' => $key, 'value' => $value]);
    }

    return $owner;
}

/** @param  array<string, mixed>  $with */
function party(string $kind = 'customer', array $with = []): Partner
{
    $factory = $kind === 'customer' ? Partner::factory()->customer() : Partner::factory()->supplier();

    return $factory->create($with + ['name' => 'مؤسسة النور', 'tax_number' => '998877665', 'address' => 'نابلس، رفيديا']);
}

function vat(): int
{
    return (int) Tax::query()->where('code', 'VAT16')->value('id');
}

/**
 * Section 2's and S3-09's invoice: 1 × 1,000.00 and 10 × 50.00 less 50.00 with VAT16, 1,682.00 in all.
 *
 * @param  array<string, mixed>  $head
 */
function draft(?Partner $partner = null, array $head = []): Invoice
{
    return Books::invoice('sales', $partner ?? party(), [Books::item('4101', '1000', ['description' => 'تركيب شبكة', 'tax_id' => vat()]),
        Books::item('4101', '50', ['description' => 'كابل نحاسي', 'quantity' => '10', 'discount_amount' => '50', 'tax_id' => vat()])],
        ['due_date' => '2026-04-09', 'notes' => 'التسليم خلال أسبوع', ...$head]);
}

/**
 * @param  array<string, mixed>  $query
 * @return TestResponse<Response>
 */
function get(User $user, string $path, array $query = []): TestResponse
{
    Auth::forgetGuards();

    return actingAs($user, 'web')->get("/api/v1/invoices/{$path}?".http_build_query($query), ['Accept' => 'application/json']);
}

function pdf(User $user, Invoice $invoice): string
{
    return PdfText::of((string) get($user, "{$invoice->id}/export", ['format' => 'pdf'])->assertOk()->getContent());
}

it('the PDF holds the company header, the customer\'s tax number, the lines, the totals and the footer', function () {
    $owner = company();
    $invoice = Books::invoices()->approve(draft());

    $response = get($owner, "{$invoice->id}/export", ['format' => 'pdf'])->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(rawurldecode((string) $response->headers->get('Content-Disposition')))->toStartWith('attachment;')->toContain('فاتورة ضريبية SI-2026-00001');
    $text = PdfText::of((string) $response->getContent());
    foreach (['شركة الأمل للتجارة', 'شركة الأمل المساهمة الخصوصية', '562314789', 'رام الله، شارع الإرسال', '022951234',
        'مؤسسة النور', '998877665', 'نابلس، رفيديا', 'SI-2026-00001', '10/03/2026', '09/04/2026',
        'تركيب شبكة', 'كابل نحاسي', '16%', '450.00', '72.00', '522.00',
        '1,450.00', '232.00', '1,682.00', 'التسليم خلال أسبوع', 'شكراً لتعاملكم معنا', 'المستلم', 'المحاسب', 'صفحة'] as $part) {
        expect($text)->toContain($part);
    }
    // The currency's places, not the four of the API, and the currency named once.
    expect($text)->not->toContain('1682.0000')
        ->and($text)->not->toContain('.0000')
        ->and($text)->not->toContain('مسودة')
        ->and(substr_count($text, 'ILS'))->toBe(1);

    // PDF only; a viewer and data entry may print.
    get($owner, "{$invoice->id}/export", ['format' => 'xlsx'])->assertUnprocessable()->assertJsonValidationErrors('format');
    foreach (['viewer', 'data_entry'] as $role) {
        get(User::factory()->role($role)->create(), "{$invoice->id}/export", ['format' => 'pdf'])->assertOk();
    }
});

it('a draft prints marked مسودة', function () {
    $owner = company();
    $draft = draft();

    $text = pdf($owner, $draft);
    expect($text)->toContain('مسودة — ليست فاتورة')->toContain('1,682.00')
        ->and($text)->not->toContain('SI-')
        // The words come with the approval (S3-09 part 5).
        ->and($text)->not->toContain('لا غير')
        ->and($draft->refresh()->status->value)->toBe('draft');
});

it('a sales invoice prints فاتورة ضريبية with both tax numbers and the total in words', function () {
    $owner = company();
    $invoice = Books::invoices()->approve(draft());

    $text = pdf($owner, $invoice);

    expect($text)->toContain('فاتورة ضريبية')->toContain('562314789')->toContain('998877665')
        ->toContain('فقط ألف وستمئة واثنان وثمانون شيكلاً لا غير')
        ->and($text)->not->toContain('فاتورة مبيعات')
        ->and(substr_count($text, 'الرقم الضريبي'))->toBe(2);
    // The same words from the API, for the screen's print; none on a draft.
    get($owner, (string) $invoice->id)->assertOk()->assertJsonPath('data.total_in_words', 'فقط ألف وستمئة واثنان وثمانون شيكلاً لا غير');
    get($owner, (string) draft()->id)->assertOk()->assertJsonPath('data.total_in_words', null);
});

it('a company without a tax number prints فاتورة مبيعات', function () {
    $owner = company(null);
    $invoice = Books::invoices()->approve(draft());

    $text = pdf($owner, $invoice);
    expect($text)->toContain('فاتورة مبيعات')->toContain('لا غير')->and($text)->not->toContain('فاتورة ضريبية');
});

it('a customer without a tax number has no tax-number line', function () {
    $owner = company();
    $invoice = Books::invoices()->approve(draft(party(with: ['tax_number' => null])));

    expect(substr_count(pdf($owner, $invoice), 'الرقم الضريبي'))->toBe(1); // the company's alone
});

it('a purchase and the returns keep their own titles, without the words, and a sales return without tax numbers', function () {
    $owner = company();
    $purchase = Books::invoices()->approve(Books::invoice('purchase', party('supplier'), [Books::item('5101', '500', ['tax_id' => vat()])]));
    $sale = Books::invoices()->approve(draft());
    $return = Invoice::factory()->salesReturn($sale)->approved()->create(['created_by' => $owner->id]);
    InvoiceItem::factory()->for($return)->create(['account_id' => Books::acc('4101')->id, 'description' => 'كابل نحاسي']);

    [$bought, $returned] = [pdf($owner, $purchase), pdf($owner, $return)];
    expect($bought)->toContain('فاتورة مشتريات')->toContain('المورد')->toContain('580.00')
        ->and($bought)->not->toContain('لا غير')
        ->and($bought)->not->toContain('فاتورة ضريبية')
        ->and($returned)->toContain('مرتجع مبيعات')->toContain('كابل نحاسي')
        ->and($returned)->not->toContain('الرقم الضريبي')
        ->and($returned)->not->toContain('لا غير');
});

it('prints amounts with their currency\'s places and never hides a digit of a unit price', function () {
    $owner = company();
    $jod = Books::invoices()->approve(Books::invoice('sales', party(), [Books::item('4101', '1.25', ['quantity' => '2.5']),
        Books::item('4101', '0.1255', ['quantity' => '1000'])], ['currency_id' => Books::cur('JOD')->id, 'exchange_rate' => '5.2']));

    expect(pdf($owner, $jod))->toContain('1.250')->toContain('2.5')->toContain('3.125')->toContain('0.1255')->toContain('1,000')->toContain('125.500')
        ->toContain('128.625')->toContain('فقط مئة وثمانية وعشرون ديناراً وستمئة وخمسة وعشرون فلساً لا غير');
});

it('prints the ticked invoices in one PDF in the order asked, a draft marked and an approved one not', function () {
    $owner = company();
    $party = party();
    $draft = draft($party);
    $approved = Books::invoices()->approve(draft($party));
    $bulk = fn (array $ids) => PdfText::of((string) get($owner, 'print', ['filter' => ['ids' => $ids]])->assertOk()->getContent());

    $text = $bulk([$approved->id, $draft->id]);

    expect(substr_count($text, 'فاتورة ضريبية'))->toBe(2)
        ->and(substr_count($text, 'مسودة — ليست فاتورة'))->toBe(1)
        ->and(strpos($text, 'SI-2026-00001'))->toBeLessThan((int) strpos($text, 'مسودة — ليست فاتورة'))
        // Asked twice, printed once.
        ->and(substr_count($bulk([$approved->id, $approved->id]), 'فاتورة ضريبية'))->toBe(1);
});

it('print refuses 51 ids and an id of another company', function () {
    $other = Books::company('owner@other.test');
    $theirs = Books::invoice('sales', party(), [Books::item('4101', '10')]);
    $owner = company();
    $ours = draft();
    $refused = fn (User $user, array $query) => get($user, 'print', $query)->assertUnprocessable()->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors('filter.ids');

    $refused($owner, ['filter' => ['ids' => range(1, 51)]]);
    $refused($owner, ['filter' => ['ids' => [$ours->id, $theirs->id]]]);
    $refused($other, ['filter' => ['ids' => [$ours->id]]]);
    $refused($owner, []);
    get($owner, "{$theirs->id}/export", ['format' => 'pdf'])->assertNotFound()->assertJsonPath('code', 'not_found');

    // The companies' one query for the invoices and one for each of their relations, however many are ticked.
    $party = Partner::query()->firstOrFail();
    $ids = [$ours->id, draft($party)->id, draft($party)->id];
    DB::flushQueryLog();
    DB::enableQueryLog();
    get($owner, 'print', ['filter' => ['ids' => $ids]])->assertOk();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    expect(array_filter($queries, fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'from `invoice_items`')))->toHaveCount(1);
});

it('print refuses more than 5,000 lines in one file with a clear message', function () {
    $owner = company();
    $first = draft();
    $line = Arr::except(InvoiceItem::query()->where('invoice_id', $first->id)->firstOrFail()->getAttributes(), ['id']);
    $ids = Invoice::factory()->count(21)->create(['partner_id' => $first->partner_id, 'created_by' => $owner->id])->modelKeys();
    foreach ($ids as $id) {
        InvoiceItem::query()->where('invoice_id', $id)->toBase()->delete();
        InvoiceItem::query()->toBase()->insert(array_map(fn (int $no) => ['invoice_id' => $id, 'line_no' => $no] + $line, range(1, 240)));
    }

    // 21 × 240 = 5,040 lines.
    $refused = get($owner, 'print', ['filter' => ['ids' => $ids]])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
    expect($refused->json('errors'))->toBe(['filter.ids' => ['سطور الفواتير المختارة أكثر من 5000: اطبع عدداً أقل منها في ملف واحد.']]);
});

it('SB-05 the sixth print in a minute is refused, one invoice and the ticked ones counted together', function () {
    $owner = company();
    $invoice = draft();
    for ($i = 0; $i < 5; $i++) {
        get($owner, 'print')->assertUnprocessable(); // refused before Chromium starts, and counted
    }

    get($owner, 'print', ['format' => 'xlsx', 'filter' => ['ids' => [$invoice->id]]])->assertStatus(429)->assertHeader('Retry-After');
    get($owner, "{$invoice->id}/export", ['format' => 'pdf'])->assertStatus(429);
    // Excel is not counted, nor another user.
    get($owner, 'export', ['format' => 'xlsx', 'filter' => ['type' => 'sales']])->assertOk();
    get(User::factory()->role('viewer')->create(), 'print')->assertUnprocessable();
});

it('a print of several invoices holds the logo once', function () {
    $owner = company();
    $ids = [draft()->id, draft(Partner::query()->firstOrFail())->id];
    $data = [];
    View::composer('print.invoice', function (\Illuminate\View\View $view) use (&$data): void {
        $data = $view->getData();
    });
    get($owner, 'print', ['filter' => ['ids' => $ids]])->assertOk();

    $html = view('print.invoice', ['logo' => 'data:image/png;base64,iVBORw0KGgo='] + $data)->render();

    expect(substr_count($html, 'data:image/png'))->toBe(1)->and(substr_count($html, '<img'))->toBe(2);
});

it('prints an amount of ten digits and more whole', function () {
    $owner = company();
    $invoice = draft(head: []);
    $invoice = Books::invoices()->approve(Books::invoice('sales', $invoice->partner, [Books::item('4101', '1250000000', ['discount_amount' => '10000000', 'tax_id' => vat(),
        'description' => 'منتج بوصف طويل يمتد على أكثر من سطر واحد في عمود الوصف'])]));

    $long = [];
    View::composer('print.invoice', function (\Illuminate\View\View $view) use (&$long): void {
        $long[] = array_column($view->getData()['documents'], 'long');
    });

    $text = pdf($owner, $invoice);
    pdf($owner, draft($invoice->partner));
    // The smaller type of a long amount, which would leave the page at the usual size (docs/review/PK-07-P3-05/long-1.png).
    expect($long)->toBe([[true], [false]])->and($text)->toContain('1,250,000,000.00')->toContain('1,240,000,000.00')->toContain('198,400,000.00')->toContain('1,438,400,000.00');
});

/** A draft of $lines lines, long enough for as many pages as the test needs (about 25 lines a page). */
function longDraft(Partner $partner, int $lines): Invoice
{
    return Books::invoice('sales', $partner, array_map(fn (int $n) => Books::item('4101', '10', ['description' => "بند {$n}"]), range(1, $lines)));
}

/**
 * The foot of each page: its line of text that counts the pages, without the marks that keep a number left to right.
 *
 * @return list<string>
 */
function feet(string $pdf): array
{
    return array_map(fn (string $page) => str_replace(["\u{2066}", "\u{2069}"], '', implode('|', preg_grep('/صفحة/u', explode("\n", $page)) ?: [])), PdfText::pages($pdf));
}

it('every page of an invoice carries its number and its page of the pages, a draft the page alone', function () {
    $owner = company();
    $draft = longDraft(party(), 60);
    $print = fn () => feet((string) get($owner, "{$draft->id}/export", ['format' => 'pdf'])->assertOk()->getContent());

    expect($print())->toBe(['صفحة 1 من 3', 'صفحة 2 من 3', 'صفحة 3 من 3']);
    Books::invoices()->approve($draft);
    expect($print())->toBe(['SI-2026-00001 · صفحة 1 من 3', 'SI-2026-00001 · صفحة 2 من 3', 'SI-2026-00001 · صفحة 3 من 3'])
        // Left to right as at the head, or an Arabic year's name would turn its parts around.
        ->and(pdf($owner, $draft))->toContain("\u{2066}SI-2026-00001\u{2069}");
});

it('in one file each invoice and return counts its own pages', function () {
    $owner = company();
    $party = party();
    $long = Books::invoices()->approve(longDraft($party, 60));
    $short = Books::invoices()->approve(draft($party));
    $draft = longDraft($party, 40);
    $return = Invoice::factory()->salesReturn($short)->approved()->create(['created_by' => $owner->id]);
    $prints = 0;
    View::composer('print.invoice', function () use (&$prints): void {
        $prints++;
    });
    $feet = fn (Invoice ...$invoices) => feet((string) get($owner, 'print', ['filter' => ['ids' => array_column($invoices, 'id')]])->assertOk()->getContent());

    expect($feet($short, $long, $draft, $return))->toBe(['SI-2026-00002 · صفحة 1 من 1',
        'SI-2026-00001 · صفحة 1 من 3', 'SI-2026-00001 · صفحة 2 من 3', 'SI-2026-00001 · صفحة 3 من 3',
        'صفحة 1 من 2', 'صفحة 2 من 2', "{$return->number} · صفحة 1 من 1"])->and($prints)->toBe(2);
    // One page each: nothing to count, so one print.
    expect($feet($short, $return))->toHaveCount(2)->and($prints)->toBe(3);
});

it('leaves out the total of the pages when the first print cannot be read', function () {
    $owner = company();
    $ids = [draft()->id, draft(Partner::query()->firstOrFail())->id];
    config(['export.chromium' => base_path('tests/Fixtures/bin/chromium-prints')]); // a PDF without pages
    $pages = [];
    View::composer('print.invoice', function (\Illuminate\View\View $view) use (&$pages): void {
        $pages = $view->getData()['pages'];
    });

    get($owner, 'print', ['filter' => ['ids' => $ids]])->assertOk();

    expect($pages)->toBe([null, null]);
});

it('a number with quotes or markup in its fiscal year\'s name stays text in the page\'s style', function () {
    $owner = company();
    $invoice = Books::invoices()->approve(draft());
    $number = fn (string $number) => Invoice::query()->whereKey($invoice->id)->toBase()->update(['number' => $number]);
    $number('SI-"}</style>\\-00001');
    $feet = feet((string) get($owner, 'print', ['filter' => ['ids' => [$invoice->id]]])->assertOk()->getContent());
    $number('SI-2026-00001'); // the books are checked after each test

    expect($feet)->toBe(['SI-"}</style>\\-00001 · صفحة 1 من 1']);
});
