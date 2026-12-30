<?php

namespace Tests\Feature\Accounting\JournalExport;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Queries\JournalEntryPrint;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\Partner;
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
use Tests\Support\PdfText;

use function Pest\Laravel\actingAs;

/*
| The exports of the journal (docs/packages/PK-05.md, PK-05-P3-07): GET /api/v1/journal-entries/export,
| S2-05's filtered list as Excel through JournalEntryList (at most 10,000 rows, refused before reading),
| and GET /api/v1/journal-entries/{id}/export, S2-07's print layout as a PDF, both through Exporter
| on journal.view. The company of section 2 (Books).
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/**
 * @param  array<string, mixed>  $query
 * @return TestResponse<Response>
 */
function listExport(User $user, array $query): TestResponse
{
    Auth::forgetGuards();

    return actingAs($user, 'web')->get('/api/v1/journal-entries/export?'.http_build_query($query), ['Accept' => 'application/json']);
}

/** @return TestResponse<Response> */
function entryExport(User $user, int $id, string $format = 'pdf'): TestResponse
{
    Auth::forgetGuards();

    return actingAs($user, 'web')->get("/api/v1/journal-entries/{$id}/export?format={$format}", ['Accept' => 'application/json']);
}

/** A posted manual entry: 1101 debit and 3101 credit $amount, dated $date. */
function booked(string $amount = '100.00', string $date = '2026-03-10', string $description = 'قيد يدوي'): JournalEntry
{
    return Books::posting()->post(Books::draft([Books::line('1101', $amount), Books::line('3101', '0', $amount)],
        ['entry_date' => $date, 'description' => $description]));
}

/**
 * The cells of the first sheet of an Excel file.
 *
 * @return list<list<Cell>>
 */
function sheetCells(string $xlsx): array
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
function sheetRows(string $xlsx): array
{
    return array_map(fn (array $cells) => array_map(fn (Cell $cell) => $cell->getValue(), $cells), sheetCells($xlsx));
}

it('exports the filtered list with amounts as text', function () {
    $owner = Books::company();
    $march = booked('1234.50');
    booked('20.00', '2026-04-02', 'قيد نيسان');
    Books::draft([Books::line('1101', '5.00'), Books::line('3101', '0', '5.00')], ['entry_date' => '2026-03-20', 'description' => 'مسودة آذار']);
    $branch = (string) Branch::query()->sole()->name;

    $response = listExport($owner, ['format' => 'xlsx', 'filter' => ['status' => 'posted', 'date_to' => '2026-03-31']])->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment;')->toContain('.xlsx');
    $xlsx = $response->streamedContent();
    $rows = sheetRows($xlsx);
    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toBe(['الرقم', 'التاريخ', 'البيان', 'المرجع', 'النوع', 'الحالة', 'المبلغ (عملة الأساس)', 'عدد السطور', 'الفرع', 'أنشأه', 'رُحِّل في'])
        ->and(array_slice($rows[1], 0, 10))->toBe(['JV-2026-00001', '2026-03-10', 'قيد يدوي', '', 'يدوي', 'مرحَّل', '1234.5000', '2', $branch, 'سامي'])
        ->and($rows[1][10])->toBe($march->posted_at?->setTimezone('Asia/Hebron')->format('Y-m-d H:i'));
    // The amount and the count are text cells, never numbers (an empty cell reads back as EmptyCell).
    $cells = sheetCells($xlsx)[1];
    expect($cells[6])->toBeInstanceOf(StringCell::class)->and($cells[6]->getValue())->toBe('1234.5000')
        ->and($cells[7])->toBeInstanceOf(StringCell::class);

    // No filter: every entry, newest date first; a draft has no number and no amount, as S2-05 shows it.
    $all = sheetRows(listExport($owner, ['format' => 'xlsx'])->assertOk()->streamedContent());
    expect(array_column(array_slice($all, 1), 2))->toBe(['قيد نيسان', 'مسودة آذار', 'قيد يدوي'])
        ->and(array_slice($all[2], 0, 7))->toBe(['مسودة', '2026-03-20', 'مسودة آذار', '', 'يدوي', 'مسودة', '—'])
        ->and($all[2][10])->toBe('');

    // A viewer may export; a data-entry user may not; the list exports to Excel only; the list's filters are checked.
    expect(sheetRows(listExport(User::factory()->role('viewer')->create(), ['format' => 'xlsx'])->assertOk()->streamedContent()))->toHaveCount(4);
    listExport(User::factory()->role('data_entry')->create(), ['format' => 'xlsx'])->assertForbidden()->assertJsonPath('code', 'forbidden');
    listExport($owner, ['format' => 'pdf'])->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('format');
    listExport($owner, ['format' => 'xlsx', 'filter' => ['status' => 'open']])->assertUnprocessable()->assertJsonValidationErrors('filter.status');
});

it('refuses 10,001 rows with validation_failed', function () {
    $owner = Books::company();
    $row = ['tenant_id' => $owner->tenant_id, 'entry_date' => '2026-03-10', 'type' => 'manual', 'status' => 'draft', 'description' => 'مسودة',
        'total_debit' => '0.0000', 'total_credit' => '0.0000', 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now()];
    foreach (array_chunk(array_fill(0, 10001, $row), 2000) as $chunk) {
        DB::table('journal_entries')->insert($chunk); // ten thousand drafts in a few inserts; no line, nothing booked
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    listExport($owner, ['format' => 'xlsx'])->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('filter');
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    // Refused on the count, before a row is read.
    expect(array_filter($queries, fn (string $sql) => str_contains($sql, 'select `journal_entries`.*')))->toBe([]);

    // 10,000 is allowed: a narrower filter exports.
    DB::table('journal_entries')->where('tenant_id', $owner->tenant_id)->limit(1)->update(['entry_date' => '2026-03-11']);
    expect(sheetRows(listExport($owner, ['format' => 'xlsx', 'filter' => ['date_to' => '2026-03-10']])->assertOk()->streamedContent()))->toHaveCount(10001);
});

it('the entry PDF holds the number, the lines, the totals and three signature lines', function () {
    $owner = Books::company();
    Tenant::query()->whereKey($owner->tenant_id)->update(['legal_name' => 'شركة الأمل للتجارة المساهمة', 'tax_number' => '562314789']);
    $entry = Books::posting()->post(Books::draft([Books::usd('1111', '100.00', '0', '3.70'), Books::line('3101', '0', '370.00', ['description' => 'رأس المال'])],
        ['reference' => 'REF-77']));

    $response = entryExport($owner, $entry->id)->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment;')->toContain('.pdf')
        ->and($response->getContent())->toStartWith('%PDF-');
    $text = PdfText::of((string) $response->getContent());
    expect($text)->toContain('قيد يومية')->toContain('JV-2026-00001')->toContain('شركة الأمل للتجارة')->toContain('562314789')
        ->toContain('REF-77')->toContain('مرحَّل')->toContain('يدوي')
        ->toContain('1111')->toContain('بنك فلسطين')->toContain('3101')->toContain('رأس المال')->toContain('USD')->toContain('3.70000000')
        ->toContain('100.0000')->toContain('370.0000')
        ->toContain('أعدّه')->toContain('رحّله')->toContain('اعتمده')->toContain('صفحة')
        ->and($text)->not->toContain('مسودة');

    // Another format is refused; a viewer may print; a data-entry user may not.
    entryExport($owner, $entry->id, 'xlsx')->assertUnprocessable()->assertJsonValidationErrors('format');
    entryExport(User::factory()->role('viewer')->create(), $entry->id)->assertOk();
    entryExport(User::factory()->role('data_entry')->create(), $entry->id)->assertForbidden()->assertJsonPath('code', 'forbidden');
});

it('the entry PDF has no partner column when no line names a party', function () {
    $owner = Books::company();
    $entry = booked('370.00');

    $text = PdfText::of((string) entryExport($owner, $entry->id)->assertOk()->getContent());

    expect($text)->toContain('الحساب')
        ->and($text)->not->toContain('المورد');
});

it('the entry PDF names the partner of each line in its own column', function () {
    $owner = Books::company();
    $partner = Partner::factory()->create(['code' => 'C-001', 'name' => 'شركة النور']);
    $entry = Books::posting()->post(Books::draft([Books::line('1102', '80.00', '0', ['partner_id' => $partner->id]), Books::line('4101', '0', '80.00')],
        ['description' => 'فاتورة آجلة']));

    $text = PdfText::of((string) entryExport($owner, $entry->id)->assertOk()->getContent());

    expect($text)->toContain('العميل / المورد')->toContain('شركة النور')
        ->and(app(JournalEntryPrint::class)->data($entry)['lines'])->sequence(
            fn ($line) => $line->partner->toBe('شركة النور'),
            fn ($line) => $line->partner->toBe(''),
        )
        // One heading for each cell of a line, or every amount after the partner sits under the wrong one.
        ->and(__('export.journal_entry.headers'))->toHaveCount(11);
});

it('a draft prints with the watermark and no number', function () {
    $owner = Books::company();
    $draft = Books::draft([Books::line('1101', '45.00'), Books::line('3101', '0', '45.00')], ['description' => 'قيد للطباعة']);

    $text = PdfText::of((string) entryExport($owner, $draft->id)->assertOk()->getContent());

    // «مسودة» twice: the status in the head and the watermark across the page.
    expect(substr_count($text, 'مسودة'))->toBe(2)
        ->and($text)->toContain('قيد للطباعة')->toContain('45.0000')->toContain('أعدّه')
        ->and($text)->not->toContain('JV-')
        ->and($text)->not->toContain('مرحَّل');
    // Printing takes no number and posts nothing.
    expect($draft->refresh()->number)->toBeNull()
        ->and($draft->status->value)->toBe('draft')
        ->and(JournalEntry::query()->whereNotNull('number')->count())->toBe(0);
});

it('another company\'s entry answers 404', function () {
    $other = Books::company('owner@other.test');
    $theirs = booked('77.00', '2026-03-10', 'قيد الشركة الأخرى');
    $owner = Books::company();
    $ours = booked('12.00', '2026-03-10', 'قيدنا');

    entryExport($owner, $theirs->id)->assertNotFound()->assertJsonPath('code', 'not_found');
    entryExport($other, $ours->id)->assertNotFound()->assertJsonPath('code', 'not_found');
    $descriptions = array_column(sheetRows(listExport($owner, ['format' => 'xlsx'])->assertOk()->streamedContent()), 2);
    expect($descriptions)->toContain('قيدنا')
        ->and($descriptions)->not->toContain('قيد الشركة الأخرى');
});

/** A draft of $lines lines on 1101 and 3101 by turns, about 25 a page, each with the same description when given. */
function longEntry(int $lines, ?string $description = null): JournalEntry
{
    return Books::draft(array_map(fn (int $n) => Books::line($n % 2 === 1 ? '1101' : '3101', $n % 2 === 1 ? '10' : '0', $n % 2 === 1 ? '0' : '10',
        ['description' => $description]), range(1, $lines)));
}

it('every page of an entry carries its number and its page of the pages, a draft the page alone (decision 164)', function () {
    $owner = Books::company();
    $entry = longEntry(60);
    $feet = fn () => array_map(fn (string $page) => implode('|', preg_grep('/صفحة/u', explode("\n", $page)) ?: []),
        PdfText::pages((string) entryExport($owner, $entry->id)->assertOk()->getContent()));

    $draft = $feet();
    $pages = count($draft);
    expect($pages)->toBeGreaterThan(1)->and($draft)->toBe(array_map(fn (int $n) => "صفحة {$n} من {$pages}", range(1, $pages)));

    // Left to right as at the head, or an Arabic year's name would turn its parts around.
    Books::posting()->post($entry);
    expect($feet())->toBe(array_map(fn (int $n) => "\u{2066}JV-2026-00001\u{2069} · صفحة {$n} من {$pages}", range(1, $pages)));

    // The number holds the year's name, which a user writes: text in the page's style, never a rule of it.
    $number = fn (string $number) => JournalEntry::query()->whereKey($entry->id)->toBase()->update(['number' => $number]);
    $number('JV-"}</style>\\-00001');
    $foot = $feet()[$pages - 1];
    $number('JV-2026-00001'); // the books are checked after each test
    expect($foot)->toBe("\u{2066}JV-\"}</style>\\-00001\u{2069} · صفحة {$pages} من {$pages}");
});

it('a document number in a description stays on one line in the entry and the ledger, beside amounts of seven digits', function (string $number) {
    $owner = Books::company();
    $line = ['description' => "تسوية الفاتورة {$number}"];
    $entry = Books::posting()->post(Books::draft([Books::line('1101', '1234567.25', '0', $line), Books::line('3101', '0', '1234567.25', $line)]));

    $text = PdfText::of((string) entryExport($owner, $entry->id)->assertOk()->getContent());
    $ledger = PdfText::of((string) actingAs($owner, 'web')->get('/api/v1/reports/general-ledger/export?'.http_build_query(['format' => 'pdf',
        'filter' => ['account_id' => Books::acc('1101')->id, 'date_from' => '2026-03-01', 'date_to' => '2026-03-31']]))->assertOk()->getContent());

    expect(substr_count($text, $number))->toBe(2)->and(substr_count($ledger, $number))->toBe(1);
})->with(['SI-2026-00001', 'SI-2026/2027-00001']);
