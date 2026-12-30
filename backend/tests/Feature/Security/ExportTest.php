<?php

namespace Tests\Feature\Security\Export;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\Partner;
use App\Support\Export\Exporter;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;
use Tests\Support\PdfText;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\actingAs;

/*
| The exports of PK-04 (PK-04-P5-01), of PK-05 (PK-05-P5-01) and of PK-06 (PK-06-P5-01) under the security baseline: a name
| or a description a user typed reaches a spreadsheet and the PDF as text, never a formula (formula
| injection) or markup; Chromium runs no script while it prints a page (decision 80). The other
| company's rows and the network are AccountsExportTest's, JournalExportTest's and GeneralLedgerTest's.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Names that a spreadsheet program reads as a formula when the cell is not text. */
const FORMULAS = ['=1+1', '+1+1', '-1+1', '@SUM(1,1)', '=HYPERLINK("http://evil.test","click")'];

/** The XML of the first sheet of the Excel file $xlsx. */
function sheetXml(string $xlsx): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($path, $xlsx);
    try {
        return (string) file_get_contents("zip://{$path}#xl/worksheets/sheet1.xml");
    } finally {
        unlink($path);
    }
}

/** @return TestResponse<Response> */
function exportAs(User $user, string $format): TestResponse
{
    return getFile($user, '/api/v1/accounts/export', ['format' => $format]);
}

it('an account named =1+1 is exported as text', function () {
    $owner = TwoCompanies::make()->a;
    app(TenantContext::class)->run((int) $owner->tenant_id, function () {
        $banks = Account::query()->where('code', '1110')->sole();
        foreach (FORMULAS as $i => $name) {
            Account::create(['parent_id' => $banks->id, 'code' => '111'.($i + 1), 'name_ar' => $name, 'name_en' => $name, 'type' => $banks->type,
                'normal_balance' => $banks->normal_balance, 'is_group' => false, 'level' => $banks->level + 1]);
        }
    });

    // Excel: each name is an inline string cell holding the name as typed; the sheet has no formula and no number at all.
    $sheet = sheetXml(exportAs($owner, 'xlsx')->streamedContent());
    foreach (FORMULAS as $name) {
        expect($sheet)->toContain('t="inlineStr"><is><t>'.htmlspecialchars($name, ENT_XML1 | ENT_COMPAT).'</t></is>');
    }
    foreach (['<f>', '<f ', '<v>', 't="n"', 't="str"'] as $notText) {
        expect($sheet)->not->toContain($notText);
    }

});

it('an account named as markup is printed as its text', function () {
    $owner = TwoCompanies::make()->a;
    $markup = 'a<i>x</i> & <b>y</b>z'; // Latin letters at both ends, so the cell's right-to-left order leaves the brackets as typed
    app(TenantContext::class)->run((int) $owner->tenant_id, fn () => Account::query()->where('code', '1101')->sole()->update(['name_ar' => $markup]));

    expect(PdfText::of((string) exportAs($owner, 'pdf')->getContent()))->toContain($markup);
});

it('Chromium runs no script while it prints a page (decision 80)', function () {
    View::addNamespace('fixtures', base_path('tests/Fixtures/views'));
    $owner = TwoCompanies::make()->a;

    $response = app(TenantContext::class)->run((int) $owner->tenant_id,
        fn () => app(Exporter::class)->pdf('fixtures::export-script', ['title' => 'صفحة فيها نص برمجي'], 'script'));

    $text = PdfText::of((string) $response->getContent());
    foreach (['INLINE', 'HANDLER', 'FRAME'] as $way) {
        expect($text)->toContain("{$way} DID NOT RUN")->and($text)->not->toContain("{$way} RAN");
    }
});

/**
 * @param  array<string, mixed>  $query
 * @return TestResponse<Response>
 */
function getFile(User $user, string $path, array $query): TestResponse
{
    Auth::forgetGuards();

    return actingAs($user, 'web')->get($path.'?'.http_build_query($query), ['Accept' => 'application/json'])->assertOk();
}

/** Posts one manual entry whose description, reference and (with $onLines) line descriptions are $text, on 1101 and 3101 in March 2026. */
function entryTyped(string $text, bool $onLines = true): int
{
    $line = ['description' => $onLines ? $text : null];
    $draft = Books::draft([Books::line('1101', '10.00', '0', $line), Books::line('3101', '0', '10.00', $line)],
        ['description' => $text, 'reference' => mb_substr($text, 0, 50)]);

    return Books::posting()->post($draft)->id;
}

it('a journal entry described as =1+1 is exported as text in the list and the ledger', function () {
    $owner = Books::company();
    foreach (FORMULAS as $text) {
        entryTyped($text);
    }

    $ledger = ['format' => 'xlsx', 'filter' => ['account_id' => Books::acc('1101')->id, 'date_from' => '2026-03-01', 'date_to' => '2026-03-31']];
    foreach (['/api/v1/journal-entries/export' => ['format' => 'xlsx'], '/api/v1/reports/general-ledger/export' => $ledger] as $path => $query) {
        $sheet = sheetXml(getFile($owner, $path, $query)->streamedContent());
        foreach (FORMULAS as $text) {
            expect($sheet)->toContain('t="inlineStr"><is><t>'.htmlspecialchars($text, ENT_XML1 | ENT_COMPAT).'</t></is>');
        }
        foreach (['<f>', '<f ', '<v>', 't="n"', 't="str"'] as $notText) {
            expect($sheet)->not->toContain($notText);
        }
    }
});

it('a journal entry described as markup is printed as its text in the entry and the ledger', function () {
    $owner = Books::company();
    $markup = 'a<i>x</i> & <b>y</b>z'; // as the account name above
    $id = entryTyped($markup, onLines: false); // the head's description alone, which the ledger shows on a line with none

    $entry = PdfText::of((string) getFile($owner, "/api/v1/journal-entries/{$id}/export", ['format' => 'pdf'])->getContent());
    $ledger = PdfText::of((string) getFile($owner, '/api/v1/reports/general-ledger/export', ['format' => 'pdf',
        'filter' => ['account_id' => Books::acc('1101')->id, 'date_from' => '2026-03-01', 'date_to' => '2026-03-31']])->getContent());
    // The ledger's narrow column wraps the text after «&», and the extracted text puts the line's amounts between the halves.
    // The entry: the reference beside the branch, and the description under its label (each line repeats it, wrapped).
    expect($entry)->toContain("الفرع الرئيسي{$markup}\n")->toContain("البيان\n{$markup}\n")->and($ledger)->toContain('a<i>x</i> &')->toContain('<b>y</b>z');
});

/** Posts 10.00 on 1102 in March 2026 against 3101, naming a new customer called $name, its phone and tax number too; the customer's id. */
function partyNamed(User $owner, string $code, string $name): int
{
    Auth::forgetGuards();
    $id = (int) actingAs($owner, 'web')->postJson('/api/v1/partners', ['code' => $code, 'name' => $name, 'is_customer' => true, 'is_supplier' => false,
        'phone' => mb_substr($name, 0, 30), 'tax_number' => mb_substr($name, 0, 30)])->assertCreated()->json('data.id');
    Books::posting()->post(Books::draft([Books::line('1102', '10.00', '0', ['partner_id' => $id]), Books::line('3101', '0', '10.00')]));

    return $id;
}

it('SB-10 a party named =HYPERLINK exports as text', function () {
    $owner = Books::company();
    $names = [...FORMULAS, '|cmd']; // a leading tab never gets here: the form trims it
    foreach ($names as $i => $name) {
        partyNamed($owner, mb_substr($name, 0, 18).$i, $name); // the code too
    }

    $ledger = ['format' => 'xlsx', 'filter' => ['account_id' => Books::acc('1102')->id, 'date_from' => '2026-03-01', 'date_to' => '2026-03-31']];
    foreach (['/api/v1/partners/export' => ['format' => 'xlsx'], '/api/v1/reports/general-ledger/export' => $ledger] as $path => $query) {
        $sheet = sheetXml(getFile($owner, $path, $query)->streamedContent());
        foreach ($names as $i => $name) {
            $cell = fn (string $text) => 't="inlineStr"><is><t>'.htmlspecialchars($text, ENT_XML1 | ENT_COMPAT).'</t></is>';
            expect($sheet)->toContain($cell($name));
            if ($path === '/api/v1/partners/export') {
                expect($sheet)->toContain($cell(mb_substr($name, 0, 18).$i))->toContain($cell(mb_substr($name, 0, 30)));
            }
        }
        foreach (['<f>', '<f ', '<v>', 't="n"', 't="str"'] as $notText) {
            expect($sheet)->not->toContain($notText);
        }
    }
});

it('SB-10 a name with a character XML refuses does not break the Excel file', function () {
    $owner = Books::company();
    partyNamed($owner, 'C-1', "شركة\u{FFFE}النور\u{FFFF}\x01");

    $sheet = sheetXml(getFile($owner, '/api/v1/partners/export', ['format' => 'xlsx'])->streamedContent());
    // Excel refuses a whole file whose XML is not well formed, so one name would take the list from every user.
    expect(simplexml_load_string($sheet, options: LIBXML_NOERROR))->not->toBeFalse()
        ->and($sheet)->toContain("شركة\u{FFFD}النور\u{FFFD}_x0001_");
});

it('SB-10 a party named as markup is printed as its text in the entry and the ledger', function () {
    $owner = Books::company();
    $name = 'a<b>y</b>z';
    $id = partyNamed($owner, 'C-1', $name);
    $entry = (int) JournalLine::query()->where('partner_id', $id)->value('journal_entry_id');

    $ledger = fn (array $filter): string => PdfText::of((string) getFile($owner, '/api/v1/reports/general-ledger/export', ['format' => 'pdf',
        'filter' => ['account_id' => Books::acc('1102')->id, 'date_from' => '2026-03-01', 'date_to' => '2026-03-31'] + $filter])->getContent());

    expect(PdfText::of((string) getFile($owner, "/api/v1/journal-entries/{$entry}/export", ['format' => 'pdf'])->getContent()))->toContain($name)
        ->and($ledger([]))->toContain($name) // the line's column alone
        ->and(substr_count($ledger(['partner_id' => $id]), $name))->toBe(2); // and the filter in words above the table
});

it('BE-FX-12 a year named 2027/2028 works from its creation to every file, whose name alone has no slash', function () {
    $owner = Books::company();
    Auth::forgetGuards();
    // The name the program itself proposes for a year that ends in a later calendar year (FiscalYearService::nextYear).
    actingAs($owner, 'web')->postJson('/api/v1/fiscal-years', ['name' => '2027/2028', 'start_date' => '2027-07-01', 'end_date' => '2028-06-30'])->assertCreated();
    $party = Partner::factory()->customer()->create();
    $day = '2027-08-10';
    $invoice = Books::invoices()->approve(Books::invoice('sales', $party, [Books::item('4101', '10')], ['invoice_date' => $day]));
    $entry = Books::posting()->post(Books::draft([Books::line('1101', '10'), Books::line('3101', '0', '10')], ['entry_date' => $day]));
    expect($invoice->number)->toBe('SI-2027/2028-00001')->and($entry->number)->toBe('JV-2027/2028-00002');
    // An account's code is typed too, and names the ledger's files.
    Books::acc('1101')->update(['code' => '11/01\\1']);
    $ledger = ['filter' => ['account_id' => $entry->lines()->where('line_no', 1)->value('account_id'), 'date_from' => '2027-08-01', 'date_to' => '2027-08-31']];
    $date = now('Asia/Hebron')->format('Y-m-d');

    // Each file: what its name holds, and the number still whole inside it.
    foreach ([
        ["invoices/{$invoice->id}/export", ['format' => 'pdf'], "فاتورة مبيعات SI-2027-2028-00001 {$date}.pdf", $invoice->number],
        ['invoices/print', ['filter' => ['ids' => [$invoice->id]]], "{$date}.pdf", $invoice->number],
        ['invoices/export', ['format' => 'xlsx', 'filter' => ['type' => 'sales']], "{$date}.xlsx", $invoice->number],
        ["journal-entries/{$entry->id}/export", ['format' => 'pdf'], "قيد يومية JV-2027-2028-00002 {$date}.pdf", $entry->number],
        ['journal-entries/export', ['format' => 'xlsx'], "{$date}.xlsx", $entry->number],
        ['reports/general-ledger/export', ['format' => 'pdf'] + $ledger, "11-01-1 {$date}.pdf", $entry->number],
        ['reports/general-ledger/export', ['format' => 'xlsx'] + $ledger, "11-01-1 {$date}.xlsx", $entry->number],
    ] as [$path, $query, $name, $number]) {
        $response = getFile($owner, "/api/v1/{$path}", $query);
        $text = str_ends_with($name, 'pdf') ? PdfText::of((string) $response->getContent()) : sheetXml($response->streamedContent());
        expect(rawurldecode((string) $response->headers->get('Content-Disposition')))->toEndWith($name)->and($text)->toContain($number);
    }
});
