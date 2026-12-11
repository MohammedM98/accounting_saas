<?php

namespace Tests\Feature\Accounting\GeneralLedger;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Queries\GeneralLedgerQuery;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;
use Tests\Support\PdfText;

use function Pest\Laravel\actingAs;

/*
| The general ledger of S2-09 (docs/packages/PK-05.md, PK-05-P3-10): GET /api/v1/reports/general-ledger
| through GeneralLedgerQuery on reports.view (ReportPolicy), and its export, every line of the range as
| Excel or PDF. Booked lines only; the opening balance, the running balance and the totals come from
| the server. The company of section 2 (Books).
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/**
 * @param  array<string, mixed>  $filter  merged over March 2026 of 1101
 * @param  array<string, mixed>  $more
 * @return TestResponse<Response>
 */
function ledger(User $user, array $filter = [], array $more = [], string $path = ''): TestResponse
{
    Auth::forgetGuards();
    $query = ['filter' => [...['account_id' => Books::acc('1101')->id, 'date_from' => '2026-03-01', 'date_to' => '2026-03-31'], ...$filter], ...$more];

    return actingAs($user, 'web')->get("/api/v1/reports/general-ledger{$path}?".http_build_query($query), ['Accept' => 'application/json']);
}

/**
 * A posted manual entry on $date in the default branch unless said.
 *
 * @param  array<int, array<string, mixed>>  $lines
 * @param  array<string, mixed>  $head
 */
function booked(string $date, array $lines, array $head = []): JournalEntry
{
    return Books::posting()->post(Books::draft($lines, ['entry_date' => $date, ...$head]));
}

/**
 * 1101 debit $amount against 3101, on $date.
 *
 * @param  array<string, mixed>  $head
 * @param  array<string, mixed>  $line
 */
function deposit(string $date, string $amount, array $head = [], array $line = []): JournalEntry
{
    return booked($date, [Books::line('1101', $amount, '0', $line), Books::line('3101', '0', $amount)], $head);
}

/**
 * 250 lines on 1101 in March: 125 of 2.00 on 05/03 (entry JV-2026-00002, posted second), then 125 of
 * 1.00 on 20/03 (JV-2026-00001, posted first), so the date orders them, not the number. After line 200
 * the running balance is 125 × 2 + 75 × 1 = 325.00 debit; the closing balance 375.00.
 */
function twoHundredFifty(): void
{
    foreach ([['2026-03-20', '1.00'], ['2026-03-05', '2.00']] as [$date, $amount]) {
        $lines = array_fill(0, 125, Books::line('1101', $amount));
        $lines[] = Books::line('3101', '0', bcmul($amount, '125', 2));
        booked($date, $lines);
    }
}

/**
 * The cells of the first sheet of an Excel file, as text.
 *
 * @return list<list<mixed>>
 */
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
                $rows[] = array_map(fn (Cell $cell) => $cell->getValue(), array_values($row->cells));
            }
            break;
        }
        $reader->close();

        return $rows;
    } finally {
        unlink($path);
    }
}

// The acceptance examples of S2-09 part 8 by name.

it('Given a cash account with an opening balance of 500.00 debit and two March entries (debit 200.00, then credit 50.00), when March is shown, then the opening row reads 500.00 مدين, the lines read 700.00 and 650.00, and the closing balance is 650.00 مدين, all from the API', function () {
    $owner = Books::company();
    deposit('2026-02-10', '500.00');
    $in = deposit('2026-03-05', '200.00', ['description' => 'إيداع']);
    $out = booked('2026-03-12', [Books::line('3101', '50.00'), Books::line('1101', '0', '50.00', ['description' => 'سحب نقدي'])]);
    $cash = Books::acc('1101');

    $response = ledger($owner)->assertOk();

    expect($response->json('meta'))->toBe([
        'page' => 1, 'per_page' => 100, 'total' => 2, 'currency_code' => 'ILS',
        'account' => ['id' => $cash->id, 'code' => '1101', 'name_ar' => $cash->name_ar, 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false],
        'opening_balance' => '500.0000', 'opening_side' => 'debit',
        'period_debit' => '200.0000', 'period_credit' => '50.0000',
        'closing_balance' => '650.0000', 'closing_side' => 'debit',
        'page_opening_balance' => '500.0000', 'page_opening_side' => 'debit',
    ])->and($response->json('data'))->toBe([
        ['journal_entry_id' => $in->id, 'line_no' => 1, 'entry_date' => '2026-03-05', 'number' => 'JV-2026-00002', 'description' => 'إيداع',
            'partner' => null, 'cost_center' => null, 'base_debit' => '200.0000', 'base_credit' => '0.0000', 'balance' => '700.0000', 'balance_side' => 'debit'],
        ['journal_entry_id' => $out->id, 'line_no' => 2, 'entry_date' => '2026-03-12', 'number' => 'JV-2026-00003', 'description' => 'سحب نقدي',
            'partner' => null, 'cost_center' => null, 'base_debit' => '0.0000', 'base_credit' => '50.0000', 'balance' => '650.0000', 'balance_side' => 'debit'],
    ]);
});

it('Given a draft entry on the account, when the ledger is shown, then the draft does not appear', function () {
    $owner = Books::company();
    $posted = deposit('2026-03-05', '200.00');
    Books::draft([Books::line('1101', '999.00'), Books::line('3101', '0', '999.00')], ['entry_date' => '2026-03-06']);
    Books::draft([Books::line('1101', '7.00'), Books::line('3101', '0', '7.00')], ['entry_date' => '2026-02-06']);

    $response = ledger($owner)->assertOk();

    expect(array_column($response->json('data'), 'journal_entry_id'))->toBe([$posted->id])
        ->and($response->json('meta.total'))->toBe(1)
        ->and($response->json('meta.opening_balance'))->toBe('0.0000')
        ->and($response->json('meta.opening_side'))->toBeNull()
        ->and($response->json('meta.closing_balance'))->toBe('200.0000');
});

it('Given a range of 400 days, when عرض runs, then it is refused with validation_failed beside the end date', function () {
    $owner = Books::company();

    ledger($owner, ['date_from' => '2026-01-01', 'date_to' => '2027-02-04'])->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('filter.date_to')->assertJsonMissingValidationErrors('filter.date_from');
    // 366 days counting both ends is the most; 367 is refused, the same for the export.
    ledger($owner, ['date_from' => '2026-01-01', 'date_to' => '2027-01-01'])->assertOk();
    ledger($owner, ['date_from' => '2026-01-01', 'date_to' => '2027-01-02'])->assertUnprocessable()->assertJsonValidationErrors('filter.date_to');
    ledger($owner, ['date_from' => '2026-01-01', 'date_to' => '2027-01-02'], ['format' => 'xlsx'], '/export')->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('filter.date_to');
    // The account and both dates are required; the end never before the start; at most 100 lines a page.
    ledger($owner, ['account_id' => null, 'date_from' => null, 'date_to' => null])->assertUnprocessable()
        ->assertJsonValidationErrors(['filter.account_id', 'filter.date_from', 'filter.date_to']);
    ledger($owner, ['date_from' => '2026-03-10', 'date_to' => '2026-03-09'])->assertUnprocessable()->assertJsonValidationErrors('filter.date_to');
    ledger($owner, [], ['per_page' => 101])->assertUnprocessable()->assertJsonValidationErrors('per_page');
    // An unknown filter is refused on filter; a partner that does not exist on its own field.
    ledger($owner, ['supplier_id' => 1])->assertUnprocessable()->assertJsonValidationErrors('filter');
    ledger($owner, ['partner_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('filter.partner_id');
});

it('Given 250 lines in the range, when page 2 opens, then its first running balance continues from page_opening_balance', function () {
    $owner = Books::company();
    twoHundredFifty();

    $first = ledger($owner)->assertOk();
    $second = ledger($owner, [], ['page' => 2])->assertOk();

    expect($first->json('meta.total'))->toBe(250)
        ->and($first->json('data'))->toHaveCount(100)
        ->and($first->json('data.99.balance'))->toBe('200.0000')
        ->and($second->json('meta.page_opening_balance'))->toBe('200.0000')
        ->and($second->json('meta.page_opening_side'))->toBe('debit')
        ->and($second->json('data.0.entry_date'))->toBe('2026-03-05')
        ->and($second->json('data.0.balance'))->toBe('202.0000')
        ->and($second->json('data.25.entry_date'))->toBe('2026-03-20')
        ->and($second->json('data.25.balance'))->toBe('251.0000');
});

it('Given a data-entry user, when they open the ledger, then the 403 page shows (refused: no reports.view)', function () {
    $owner = Books::company();
    $dataEntry = User::factory()->role('data_entry')->create();

    ledger($dataEntry)->assertForbidden()->assertJsonPath('code', 'forbidden');
    ledger($dataEntry, [], ['format' => 'xlsx'], '/export')->assertForbidden()->assertJsonPath('code', 'forbidden');
    ledger(User::factory()->role('viewer')->create())->assertOk();
    ledger($owner)->assertOk();
});

it('a reversed entry and its reversal both show and cancel', function () {
    $owner = Books::company();
    $entry = deposit('2026-03-05', '100.00');
    $reversal = Books::posting()->reverse($entry, '2026-03-10', 'عكس الإيداع');

    $response = ledger($owner)->assertOk();

    expect(array_column($response->json('data'), 'journal_entry_id'))->toBe([$entry->id, $reversal->id])
        ->and(array_column($response->json('data'), 'balance'))->toBe(['100.0000', '0.0000'])
        ->and(array_column($response->json('data'), 'balance_side'))->toBe(['debit', null])
        ->and($response->json('meta.period_debit'))->toBe('100.0000')
        ->and($response->json('meta.period_credit'))->toBe('100.0000')
        ->and($response->json('meta.closing_balance'))->toBe('0.0000')
        ->and($response->json('meta.closing_side'))->toBeNull();
});

it('a group account takes its final descendants', function () {
    $owner = Books::company();
    // 1101 (under 11) and 1111 (under 1110 under 11), the USD line at 3.70; 3101 is not under 11.
    booked('2026-03-05', [Books::line('1101', '100.00'), Books::usd('1111', '10.00', '0', '3.70'), Books::line('3101', '0', '137.00')]);
    booked('2026-02-05', [Books::line('1101', '5.00'), Books::line('3101', '0', '5.00')]);

    $response = ledger($owner, ['account_id' => Books::acc('11')->id])->assertOk();

    expect($response->json('meta.account.code'))->toBe('11')
        ->and($response->json('meta.account.is_group'))->toBeTrue()
        ->and($response->json('meta.opening_balance'))->toBe('5.0000')
        ->and(array_column($response->json('data'), 'base_debit'))->toBe(['100.0000', '37.0000'])
        ->and(array_column($response->json('data'), 'balance'))->toBe(['105.0000', '142.0000'])
        ->and($response->json('meta.closing_balance'))->toBe('142.0000')
        ->and($response->json('meta.closing_side'))->toBe('debit');
    // A credit-natured group reads its balance on the credit side.
    expect(ledger($owner, ['account_id' => Books::acc('3')->id])->assertOk()->json('meta'))
        ->toMatchArray(['opening_balance' => '5.0000', 'opening_side' => 'credit', 'closing_balance' => '142.0000', 'closing_side' => 'credit']);
});

it('filters by branch and cost center', function () {
    $owner = Books::company();
    $main = Branch::query()->sole()->id; // named on each entry: Books::head's default reads any branch once there are two
    $nablus = Branch::create(['code' => 'B2', 'name' => 'فرع نابلس']);
    $center = CostCenter::query()->where('code', '11')->sole();
    $ramallah = deposit('2026-03-05', '100.00', ['branch_id' => $main], ['cost_center_id' => $center->id]);
    $inNablus = deposit('2026-03-06', '40.00', ['branch_id' => $nablus->id]);

    $byBranch = ledger($owner, ['branch_id' => $nablus->id])->assertOk();
    $byCenter = ledger($owner, ['cost_center_id' => $center->id])->assertOk();
    $byGroup = ledger($owner, ['cost_center_id' => CostCenter::query()->where('code', '10')->value('id')])->assertOk();

    expect(array_column($byBranch->json('data'), 'journal_entry_id'))->toBe([$inNablus->id])
        ->and($byBranch->json('meta.closing_balance'))->toBe('40.0000')
        ->and(array_column($byCenter->json('data'), 'journal_entry_id'))->toBe([$ramallah->id])
        ->and($byCenter->json('data.0.cost_center'))->toBe(['id' => $center->id, 'code' => '11', 'name' => 'فرع رام الله'])
        ->and($byCenter->json('meta.period_debit'))->toBe('100.0000')
        // A group center takes the lines of the centers under it.
        ->and(array_column($byGroup->json('data'), 'journal_entry_id'))->toBe([$ramallah->id])
        ->and(ledger($owner)->json('meta.total'))->toBe(2);
});

it('filters by partner and names it on each line', function () {
    $owner = Books::company();
    Books::company('owner@other.test');
    $theirs = Partner::factory()->create(['code' => 'C-009']);
    Auth::forgetGuards();
    app(TenantContext::class)->set((int) $owner->tenant_id);
    Auth::setUser($owner);
    $first = Partner::factory()->create(['code' => 'C-001', 'name' => 'شركة النور']);
    $second = Partner::factory()->create(['code' => 'C-002', 'name' => 'شركة الضياء']);
    $line = fn (string $amount, Partner $p) => Books::line('1102', $amount, '0', ['partner_id' => $p->id]);
    booked('2026-02-10', [$line('70.00', $first), Books::line('4202', '0', '70.00')]); // before the range: the opening balance
    $sale = booked('2026-03-05', [$line('100.00', $first), Books::line('4202', '0', '100.00')]);
    booked('2026-03-06', [$line('40.00', $second), Books::line('4202', '0', '40.00')]);
    $filter = ['account_id' => Books::acc('1102')->id];

    $all = ledger($owner, $filter)->assertOk();
    $mine = ledger($owner, [...$filter, 'partner_id' => $first->id])->assertOk();

    expect(array_column($all->json('data'), 'partner'))->toBe([['id' => $first->id, 'name' => 'شركة النور'], ['id' => $second->id, 'name' => 'شركة الضياء']])
        ->and(array_column($mine->json('data'), 'journal_entry_id'))->toBe([$sale->id])
        ->and($mine->json('meta'))->toMatchArray(['opening_balance' => '70.0000', 'period_debit' => '100.0000', 'closing_balance' => '170.0000'])
        ->and($mine->json('data.0.balance'))->toBe('170.0000')
        // A line with no partner names none.
        ->and(ledger($owner, ['account_id' => Books::acc('4202')->id])->json('data.0.partner'))->toBeNull();
    // Another company's partner is refused on its field, on the page and the export.
    ledger($owner, [...$filter, 'partner_id' => $theirs->id])->assertUnprocessable()->assertJsonValidationErrors('filter.partner_id');
    ledger($owner, [...$filter, 'partner_id' => $theirs->id], ['format' => 'xlsx'], '/export')->assertUnprocessable()->assertJsonValidationErrors('filter.partner_id');

    // The file names the partner on each line and keeps only theirs.
    $rows = sheet(ledger($owner, [...$filter, 'partner_id' => $first->id], ['format' => 'xlsx'], '/export')->assertOk()->streamedContent());
    expect($rows)->toHaveCount(4)
        ->and($rows[2])->toBe(['2026-03-05', 'JV-2026-00002', 'قيد يدوي', 'شركة النور', '', '100.0000', '0.0000', '170.0000', 'مدين']);
    $text = PdfText::of((string) ledger($owner, [...$filter, 'partner_id' => $first->id], ['format' => 'pdf'], '/export')->assertOk()->getContent());
    expect($text)->toContain('شركة النور')->and(str_contains($text, 'شركة الضياء'))->toBeFalse();
});

it('250 lines: page 3 opens at the balance after line 200', function () {
    $owner = Books::company();
    twoHundredFifty();

    $third = ledger($owner, [], ['page' => 3])->assertOk();

    expect($third->json('meta'))->toMatchArray(['page' => 3, 'total' => 250, 'page_opening_balance' => '325.0000', 'page_opening_side' => 'debit',
        'opening_balance' => '0.0000', 'period_debit' => '375.0000', 'closing_balance' => '375.0000'])
        ->and($third->json('data'))->toHaveCount(50)
        ->and($third->json('data.0.balance'))->toBe('326.0000')
        ->and($third->json('data.49.balance'))->toBe('375.0000')
        // A page past the end has no line and opens at the closing balance.
        ->and(ledger($owner, [], ['page' => 4])->assertOk()->json('meta.page_opening_balance'))->toBe('375.0000');
});

it('the opening balance follows the branch and cost-center filters', function () {
    $owner = Books::company();
    $main = Branch::query()->sole()->id;
    $nablus = Branch::create(['code' => 'B2', 'name' => 'فرع نابلس']);
    $center = CostCenter::query()->where('code', '11')->sole();
    deposit('2026-02-05', '300.00', ['branch_id' => $main], ['cost_center_id' => $center->id]);
    deposit('2026-02-06', '40.00', ['branch_id' => $nablus->id]);
    deposit('2026-03-05', '1.00', ['branch_id' => $nablus->id]);

    expect(ledger($owner)->json('meta.opening_balance'))->toBe('340.0000')
        ->and(ledger($owner, ['branch_id' => $nablus->id])->json('meta'))->toMatchArray(['opening_balance' => '40.0000', 'closing_balance' => '41.0000'])
        ->and(ledger($owner, ['cost_center_id' => $center->id])->json('meta'))->toMatchArray(['opening_balance' => '300.0000', 'closing_balance' => '300.0000'])
        ->and(ledger($owner, ['branch_id' => $nablus->id, 'cost_center_id' => $center->id])->json('meta.opening_balance'))->toBe('0.0000');
});

it("another company's account answers 422", function () {
    Books::company('owner@other.test');
    $theirs = ['account_id' => Books::acc('1101')->id, 'branch_id' => Branch::query()->value('id'),
        'cost_center_id' => CostCenter::query()->where('code', '11')->value('id')];
    $owner = Books::company();

    foreach (['', '/export'] as $path) {
        foreach ($theirs as $field => $id) {
            ledger($owner, [$field => $id], $path === '' ? [] : ['format' => 'xlsx'], $path)->assertUnprocessable()
                ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors("filter.{$field}");
        }
    }
});

it('a viewer reads the periods', function () {
    Books::company();
    $year = FiscalYear::query()->sole()->id;
    $call = function (string $role) use ($year): TestResponse {
        Auth::forgetGuards();

        return actingAs(User::factory()->role($role)->create(), 'web')->getJson("/api/v1/periods?filter[fiscal_year_id]={$year}");
    };

    expect($call('viewer')->assertOk()->json('data'))->toHaveCount(12);
    $call('data_entry')->assertForbidden()->assertJsonPath('code', 'forbidden');
});

it('a page takes at most 4 queries', function () {
    Books::company();
    twoHundredFifty();
    booked('2026-02-05', [Books::usd('1111', '1.00', '0', '3.70'), Books::line('3101', '0', '3.70')]);

    $filters = ['account_id' => Books::acc('11')->id, 'date_from' => '2026-03-01', 'date_to' => '2026-03-31',
        'branch_id' => Branch::query()->sole()->id, 'cost_center_id' => null, 'page' => 2, 'per_page' => 100];

    DB::flushQueryLog();
    DB::enableQueryLog();
    $page = app(GeneralLedgerQuery::class)->run($filters);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queries)->toBeLessThanOrEqual(4)
        ->and($page->meta['page_opening_balance'])->toBe('203.7000')
        ->and(iterator_to_array($page, false))->toHaveCount(100);
});

it('the export holds every line of the range', function () {
    $owner = Books::company();
    deposit('2026-02-10', '500.00');
    twoHundredFifty();
    deposit('2026-04-01', '9.00'); // after the range

    $response = ledger($owner, [], ['format' => 'xlsx'], '/export')->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment;')->toContain('.xlsx');
    $rows = sheet($response->streamedContent());
    // The header, the opening row, the 250 lines, the closing row.
    expect($rows)->toHaveCount(253)
        ->and($rows[0])->toBe(['التاريخ', 'رقم القيد', 'البيان', 'العميل / المورد', 'مركز التكلفة', 'مدين (عملة الأساس)', 'دائن (عملة الأساس)', 'الرصيد', 'جهة الرصيد'])
        ->and($rows[1])->toBe(['2026-03-01', '', 'رصيد افتتاحي', '', '', '', '', '500.0000', 'مدين'])
        ->and($rows[2])->toBe(['2026-03-05', 'JV-2026-00003', 'قيد يدوي', '', '', '2.0000', '0.0000', '502.0000', 'مدين'])
        ->and($rows[251])->toBe(['2026-03-20', 'JV-2026-00002', 'قيد يدوي', '', '', '1.0000', '0.0000', '875.0000', 'مدين'])
        ->and($rows[252])->toBe(['2026-03-31', '', 'رصيد ختامي', '', '', '375.0000', '0.0000', '875.0000', 'مدين']);

    // The PDF holds the bar's choices in words, the strip, every line and the closing balance.
    $pdf = ledger($owner, ['date_from' => '2026-03-20'], ['format' => 'pdf'], '/export')->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf');
    $text = PdfText::of((string) $pdf->getContent());
    expect($text)->toContain('دفتر الأستاذ')
        ->toContain('20/03/2026')->toContain('31/03/2026')->toContain('كل الفروع')->toContain('ILS')
        ->toContain('1101')->toContain('رصيد افتتاحي')->toContain('750.0000')->toContain('رصيد ختامي')->toContain('875.0000')
        ->and(substr_count($text, 'JV-2026-00002'))->toBe(125);
    ledger($owner, [], ['format' => 'csv'], '/export')->assertUnprocessable()->assertJsonValidationErrors('format');
});

/**
 * $count lines of 1.00 on 1101 on 05/03: one posted entry, its two lines copied in a few raw inserts
 * (the count only), each 1101 line with its 3101 line and the totals raised to match, so the books
 * stay balanced for books:check.
 */
function manyLines(int $count): void
{
    $entry = deposit('2026-03-05', '1.00');
    // Line $from copied $count - 1 times, numbered from $first.
    $copy = function (int $from, int $first) use ($entry, $count): void {
        $line = (array) DB::table('journal_lines')->where('journal_entry_id', $entry->id)->where('line_no', $from)->first();
        $more = array_map(fn (int $no) => ['line_no' => $no] + array_diff_key($line, ['id' => 0, 'line_no' => 0]), range($first, $first + $count - 2));
        foreach (array_chunk($more, 2000) as $chunk) {
            DB::table('journal_lines')->insert($chunk);
        }
    };
    $copy(1, 3);
    $copy(2, $count + 2);
    DB::table('journal_entries')->where('id', $entry->id)->update(['total_debit' => "{$count}.0000", 'total_credit' => "{$count}.0000"]);
}

it('refuses an export past 10,000 lines before reading a line', function () {
    $owner = Books::company();
    manyLines(10001);

    DB::flushQueryLog();
    DB::enableQueryLog();
    ledger($owner, [], ['format' => 'xlsx'], '/export')->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('filter');
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    expect(array_filter($queries, fn (string $sql) => str_contains($sql, ' over ')))->toBe([]);
    // The screen still pages through them.
    expect(ledger($owner)->assertOk()->json('meta.total'))->toBe(10001);
});

it('prints a PDF of 5,000 lines and refuses 5,001', function () {
    $owner = Books::company();
    manyLines(5000);

    // The PDF's cap: 5,000 lines print within config/export.php's time limit (about 10 s on a CI runner).
    $pdf = ledger($owner, [], ['format' => 'pdf'], '/export')->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(PdfText::of((string) $pdf->getContent()))->toContain('5000.0000');

    deposit('2026-03-06', '1.00'); // one more line: 5,001
    ledger($owner, [], ['format' => 'pdf'], '/export')->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('filter');
    // Excel still takes them.
    expect(sheet(ledger($owner, [], ['format' => 'xlsx'], '/export')->assertOk()->streamedContent()))->toHaveCount(5004);
});

it('refuses a page past 100,000', function () {
    ledger(Books::company(), [], ['page' => 100001])->assertUnprocessable()->assertJsonValidationErrors('page');
});
