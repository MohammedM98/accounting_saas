<?php

namespace Tests\Feature\Trade\PartnersList;

use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Http\Resources\PartnerListResource;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Queries\PartnerBalances;
use App\Modules\Trade\Queries\PartnerList;
use App\Support\Money;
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

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
| The parties list of S3-01 with its balances, one party with its balances (S3-02), and the list's
| Excel file (docs/packages/PK-06.md section 1, PK-06-P3-04). A balance is in base currency from the
| booked lines (posted, reversed) that name the party on its own control account. The company of
| section 2 (Books). A line names its party through PostingService (book(), V-15); a line V-15 refuses
| stands for one written before it, and is given its account and party by raw SQL (book(raw: true)).
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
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
 * The list as S3-01 reads it, with the balances.
 *
 * @param  array<string, mixed>  $query
 * @return TestResponse<Response>
 */
function partners(User $user, array $query = []): TestResponse
{
    return call($user, 'GET', '/api/v1/partners', ['include' => 'balance'] + $query);
}

/**
 * A manual entry of 10/03/2026, posted unless $draft: $account debited $debit and credited $credit
 * against 3101, its first line naming $partner through PostingService. $raw: a line V-15 refuses (no partner on a
 * control account, or a party on another account), written on 1106 and given its account and party by raw SQL.
 *
 * @param  array<string, mixed>  $with  more columns of the first line (a USD line)
 */
function book(string $account, string $debit, string $credit, ?Partner $partner, bool $draft = false, array $with = [], string $date = '2026-03-10', bool $raw = false): JournalLine
{
    $line = Books::line($raw ? '1106' : $account, $debit, $credit, [...$with, 'partner_id' => $raw ? null : $partner?->id]);
    $base = fn (string $amount) => isset($with['exchange_rate']) ? Money::mul($amount, $with['exchange_rate'], 2) : $amount;
    $entry = Books::draft([$line, Books::line('3101', $base($credit), $base($debit))], ['entry_date' => $date]);
    if (! $draft) {
        $entry = Books::posting()->post($entry);
    }
    $first = JournalLine::query()->where('journal_entry_id', $entry->id)->where('line_no', 1)->sole();
    if ($raw) {
        DB::table('journal_lines')->where('id', $first->id)->update(['account_id' => Books::acc($account)->id, 'partner_id' => $partner?->id]);
    }

    return $first;
}

/**
 * A party of the company: a customer on 1102 unless said.
 *
 * @param  array<string, mixed>  $with
 */
function party(string $code, array $with = []): Partner
{
    return Partner::factory()->create($with + ['code' => $code, 'name' => "طرف {$code}"]);
}

/**
 * @param  TestResponse<Response>  $response
 * @return array<string, mixed> one row of the list by its code
 */
function row(TestResponse $response, string $code): array
{
    $rows = array_values(array_filter((array) $response->json('data'), fn (array $row) => $row['code'] === $code));
    expect($rows)->toHaveCount(1);

    return $rows[0];
}

/** @return array{value: int|string, previous: null, change: null} */
function figure(int|string $value): array
{
    return ['value' => $value, 'previous' => null, 'change' => null];
}

/**
 * The rows of the first sheet of an Excel file, each a list of its cell values.
 *
 * @return list<list<mixed>>
 */
function sheetRows(string $xlsx): array
{
    $path = tempnam(sys_get_temp_dir(), 'xlsx');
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

// The acceptance examples of S3-01 part 8 by name.

it('Given 40 customers, when /partners?kind=customer opens, then 25 rows show, the supplier columns are hidden, and the strip shows the active count and the receivables total from meta.stats', function () {
    $owner = Books::company();
    $first = party('C-001');
    Partner::factory()->count(39)->create();
    Partner::factory()->supplier()->count(3)->create();
    book('1102', '1000', '0', $first);

    $list = partners($owner, ['filter' => ['kind' => 'customer']])->assertOk();

    // 25 a page, customers only; the supplier figure is the server's too, zero for customers who supply nothing.
    expect($list->json('data'))->toHaveCount(25)
        ->and(array_unique(array_column((array) $list->json('data'), 'is_customer')))->toBe([true])
        ->and($list->json('meta'))->toMatchArray(['page' => 1, 'per_page' => 25, 'total' => 40, 'currency_code' => 'ILS'])
        ->and($list->json('meta.stats'))->toBe(['active_count' => figure(40), 'receivables_total' => figure('1000.0000'),
            'payables_total' => figure('0.0000'), 'over_limit_count' => figure(0)]);
    // A customer that is no supplier has no supplier balance.
    expect(row($list, 'C-001'))->toMatchArray(['receivable_balance' => '1000.0000', 'receivable_side' => 'debit',
        'payable_balance' => null, 'payable_side' => null, 'over_limit' => false]);
});

it('Given a customer with an approved invoice, when the accountant deletes it, then it is refused with has_history and the row stays', function () {
    Books::company();
    $customer = party('C-001');
    // The invoice of PK-07 books a line on the party's receivable account naming it; a manual one stands in for it here.
    book('1102', '1000', '0', $customer);
    $accountant = User::factory()->role('accountant')->create();

    call($accountant, 'DELETE', "/api/v1/partners/{$customer->id}")->assertStatus(409)->assertJsonPath('code', 'has_history');
    expect(row(partners($accountant)->assertOk(), 'C-001'))->toMatchArray(['id' => $customer->id, 'receivable_balance' => '1000.0000']);
});

it('Given a data-entry user, when the list opens, then there is no "عميل جديد" and no row menu change, and clicking a row opens the statement S3-18', function () {
    Books::company();
    $customer = party('C-001');
    $clerk = User::factory()->role('data_entry')->create();

    // The list and the party are read (the pickers and the statement's party); nothing is written.
    expect(row(partners($clerk)->assertOk(), 'C-001')['id'])->toBe($customer->id);
    call($clerk, 'GET', "/api/v1/partners/{$customer->id}")->assertOk()->assertJsonPath('data.code', 'C-001');
    call($clerk, 'POST', '/api/v1/partners', ['code' => 'C-002', 'name' => 'جديد', 'is_customer' => true])->assertForbidden()
        ->assertJsonPath('code', 'forbidden');
    call($clerk, 'POST', "/api/v1/partners/{$customer->id}/deactivate")->assertForbidden();
    call($clerk, 'DELETE', "/api/v1/partners/{$customer->id}")->assertForbidden();
});

it('Given a customer with a credit limit of 5,000.00 and a balance of 6,200.00, when the filter "تجاوز حد الائتمان" is set, then the customer shows with the badge "تجاوز الحد"', function () {
    $owner = Books::company();
    $over = party('C-001', ['credit_limit' => '5000']);
    $within = party('C-002', ['credit_limit' => '5000']);
    book('1102', '6200', '0', $over);
    book('1102', '4000', '0', $within);

    $list = partners($owner, ['filter' => ['over_limit' => '1']])->assertOk();

    expect(array_column((array) $list->json('data'), 'code'))->toBe(['C-001'])
        ->and(row($list, 'C-001'))->toMatchArray(['receivable_balance' => '6200.0000', 'credit_limit' => '5000.0000', 'over_limit' => true])
        ->and($list->json('meta.stats.over_limit_count'))->toBe(figure(1));
});

// The step's own cases.

it('a customer\'s balance is base debit less base credit of its lines on its own account', function () {
    $owner = Books::company();
    $customer = party('C-001');
    $credit = party('C-002');
    book('1102', '1000', '0', $customer);
    book('1102', '0', '300', $customer);
    book('1102', '100', '0', $customer, with: ['currency_id' => Books::cur('USD')->id, 'exchange_rate' => '3.7']); // 370.00 in base
    // A line naming the party on another account is not its receivable balance.
    book('1106', '50', '0', $customer, raw: true);
    book('1102', '0', '40', $credit);
    // A supplier's balance is credit less debit on its payable account.
    $supplier = party('S-001', ['is_customer' => false, 'is_supplier' => true, 'receivable_account_id' => null,
        'payable_account_id' => Books::acc('2101')->id]);
    book('2101', '0', '900', $supplier);
    book('2101', '200', '0', $supplier);

    $list = partners($owner)->assertOk();

    expect(row($list, 'C-001'))->toMatchArray(['receivable_balance' => '1070.0000', 'receivable_side' => 'debit', 'payable_balance' => null])
        ->and(row($list, 'C-002'))->toMatchArray(['receivable_balance' => '40.0000', 'receivable_side' => 'credit'])
        ->and(row($list, 'S-001'))->toMatchArray(['receivable_balance' => null, 'receivable_side' => null,
            'payable_balance' => '700.0000', 'payable_side' => 'credit', 'over_limit' => false])
        ->and($list->json('meta.stats.receivables_total'))->toBe(figure('1030.0000'))
        ->and($list->json('meta.stats.payables_total'))->toBe(figure('700.0000'));

    // One party reads the same balances, with its address, notes and has_postings (S3-02).
    $customer->forceFill(['address' => 'رام الله', 'notes' => 'عميل قديم'])->save();
    call($owner, 'GET', "/api/v1/partners/{$customer->id}")->assertOk()->assertJson(['data' => ['code' => 'C-001',
        'receivable_balance' => '1070.0000', 'receivable_side' => 'debit', 'payable_balance' => null, 'payable_side' => null,
        'over_limit' => false, 'address' => 'رام الله', 'notes' => 'عميل قديم', 'has_postings' => true]]);
    // A write answers the party as the read does.
    call($owner, 'POST', "/api/v1/partners/{$supplier->id}/deactivate")->assertOk()->assertJsonPath('data.payable_balance', '700.0000');

    // Sorted by a balance, signed: a debit is above a credit.
    expect(array_column((array) partners($owner, ['sort' => '-receivable_balance', 'filter' => ['kind' => 'customer']])->json('data'), 'code'))
        ->toBe(['C-001', 'C-002']);
    expect(array_column((array) partners($owner, ['sort' => 'receivable_balance', 'filter' => ['kind' => 'customer']])->json('data'), 'code'))
        ->toBe(['C-002', 'C-001']);

    // Up to a date: nothing was booked before 10/03/2026.
    app(TenantContext::class)->set((int) $owner->tenant_id);
    expect(app(PartnerBalances::class)->forPartner($customer->refresh(), '2026-03-09'))->toMatchArray(['receivable_balance' => '0.0000',
        'receivable_side' => null, 'over_limit' => false]);
});

it('a draft and another party\'s line never count', function () {
    $owner = Books::company();
    $customer = party('C-001');
    $other = party('C-002');
    book('1102', '500', '0', $customer, draft: true);
    book('1102', '800', '0', $other);
    book('1102', '25', '0', null, raw: true);

    $list = partners($owner)->assertOk();

    expect(row($list, 'C-001'))->toMatchArray(['receivable_balance' => '0.0000', 'receivable_side' => null])
        ->and(row($list, 'C-002'))->toMatchArray(['receivable_balance' => '800.0000', 'receivable_side' => 'debit'])
        ->and($list->json('meta.stats.receivables_total'))->toBe(figure('800.0000'));
});

it('over_limit compares the base balance with the limit', function () {
    $owner = Books::company();
    $cases = ['C-001' => ['800', '1000', '0', true], 'C-002' => ['1000', '1000', '0', false], 'C-003' => [null, '1000', '0', false],
        'C-004' => ['0', '0.01', '0', true], 'C-005' => ['0', '0', '50', false]];
    foreach ($cases as $code => [$limit, $debit, $credit]) {
        book('1102', $debit, $credit, party($code, ['credit_limit' => $limit]));
    }
    // A USD line counts in base: 300 at 3.7 is 1,110.00, above a limit of 1,000.00.
    book('1102', '300', '0', party('C-006', ['credit_limit' => '1000']), with: ['currency_id' => Books::cur('USD')->id, 'exchange_rate' => '3.7']);
    $cases['C-006'] = [null, null, null, true];

    $list = partners($owner)->assertOk();

    foreach ($cases as $code => [, , , $over]) {
        expect([$code, row($list, $code)['over_limit']])->toBe([$code, $over]);
    }
    expect(array_column((array) partners($owner, ['filter' => ['over_limit' => '1']])->json('data'), 'code'))->toBe(['C-001', 'C-004', 'C-006'])
        ->and($list->json('meta.stats.over_limit_count'))->toBe(figure(3));
});

it('filter[control_account_id] lists the parties of that account', function () {
    $owner = Books::company();
    party('C-001');
    party('C-002', ['receivable_account_id' => Books::acc('1106')->id]);
    party('S-001', ['is_customer' => false, 'is_supplier' => true, 'receivable_account_id' => null, 'payable_account_id' => Books::acc('2101')->id]);
    party('B-001', ['is_supplier' => true, 'payable_account_id' => Books::acc('2101')->id]);
    $codes = fn (string $account) => array_column((array) call($owner, 'GET', '/api/v1/partners',
        ['filter' => ['control_account_id' => Books::acc($account)->id]])->assertOk()->json('data'), 'code');

    // The picker asks without balances, and gets none.
    expect($codes('1102'))->toBe(['B-001', 'C-001'])
        ->and($codes('2101'))->toBe(['B-001', 'S-001'])
        ->and($codes('1106'))->toBe(['C-002'])
        ->and($codes('4101'))->toBe([])
        ->and(call($owner, 'GET', '/api/v1/partners')->json('data.0'))->not->toHaveKey('receivable_balance')
        ->and(call($owner, 'GET', '/api/v1/partners')->json('meta'))->not->toHaveKey('stats');

    // Another company's account is no account here.
    $theirs = Books::acc('1102')->id;
    $other = Books::company('owner@other.test');
    call($other, 'GET', '/api/v1/partners', ['filter' => ['control_account_id' => $theirs]])->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('filter.control_account_id');
});

it('searches and filters as S3-01 part 6 says', function () {
    $owner = Books::company();
    $usd = Books::cur('USD')->id;
    party('C-001', ['name' => 'شركة النور', 'phone' => '0599123456', 'tax_number' => '562001234', 'currency_id' => $usd]);
    $off = party('C-002', ['name' => 'مخبز الأمل']);
    $off->forceFill(['is_active' => false])->save();
    party('S-001', ['name' => 'مطبعة النور', 'is_customer' => false, 'is_supplier' => true, 'receivable_account_id' => null,
        'payable_account_id' => Books::acc('2101')->id]);
    $codes = fn (array $query) => array_column((array) call($owner, 'GET', '/api/v1/partners', $query)->assertOk()->json('data'), 'code');

    expect($codes([]))->toBe(['C-001', 'C-002', 'S-001']) // by name: شركة، مخبز، مطبعة
        ->and($codes(['sort' => '-code']))->toBe(['S-001', 'C-002', 'C-001'])
        ->and($codes(['search' => 'النور']))->toBe(['C-001', 'S-001'])
        ->and($codes(['search' => '0599']))->toBe(['C-001'])
        ->and($codes(['search' => '562001']))->toBe(['C-001'])
        ->and($codes(['search' => 'S-0']))->toBe(['S-001'])
        ->and($codes(['search' => '%']))->toBe([])
        ->and($codes(['filter' => ['kind' => 'supplier']]))->toBe(['S-001'])
        ->and($codes(['filter' => ['is_active' => '0']]))->toBe(['C-002'])
        ->and($codes(['filter' => ['is_active' => '1', 'kind' => 'customer']]))->toBe(['C-001'])
        ->and($codes(['filter' => ['currency_id' => $usd]]))->toBe(['C-001'])
        ->and($codes(['filter' => ['ids' => [$off->id]]]))->toBe(['C-002']);
    expect(call($owner, 'GET', '/api/v1/partners')->json('data.0'))->toMatchArray(['currency' => ['id' => $usd, 'code' => 'USD'],
        'receivable_account' => ['id' => Books::acc('1102')->id, 'code' => '1102', 'name_ar' => Books::acc('1102')->name_ar], 'payable_account' => null]);

    foreach ([['sort' => 'phone'], ['filter' => ['kind' => 'both']], ['filter' => ['over_limit' => '2']], ['per_page' => 101],
        ['include' => 'notes'], ['filter' => ['ids' => 'x']], ['filter' => ['branch_id' => 1]]] as $bad) {
        call($owner, 'GET', '/api/v1/partners', $bad)->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
    }
});

it('the stats ignore paging', function () {
    $owner = Books::company();
    foreach (['C-001' => '100', 'C-002' => '200', 'C-003' => '300'] as $code => $amount) {
        book('1102', $amount, '0', party($code, ['credit_limit' => '150']));
    }
    Partner::query()->where('code', 'C-003')->sole()->forceFill(['is_active' => false])->save();

    $page = partners($owner, ['per_page' => 1, 'page' => 2, 'sort' => 'code'])->assertOk();

    expect(array_column((array) $page->json('data'), 'code'))->toBe(['C-002'])
        ->and($page->json('meta.stats'))->toBe(['active_count' => figure(2), 'receivables_total' => figure('600.0000'),
            'payables_total' => figure('0.0000'), 'over_limit_count' => figure(2)]);
    // The status filter is no filter of the strip either (screens S3 1.1); the other filters are.
    expect(partners($owner, ['filter' => ['is_active' => '1']])->json('meta.stats'))->toBe(['active_count' => figure(2),
        'receivables_total' => figure('600.0000'), 'payables_total' => figure('0.0000'), 'over_limit_count' => figure(2)]);
    expect(partners($owner, ['search' => 'C-001'])->json('meta.stats'))->toBe(['active_count' => figure(1),
        'receivables_total' => figure('100.0000'), 'payables_total' => figure('0.0000'), 'over_limit_count' => figure(0)]);
});

it('a page of 25 parties with balances takes at most 3 queries', function () {
    $owner = Books::company();
    foreach (range(1, 30) as $n) {
        book('1102', (string) $n, '0', party(sprintf('C-%03d', $n), ['credit_limit' => '10', 'currency_id' => Books::cur('USD')->id]));
    }
    book('2101', '0', '5', party('B-001', ['is_supplier' => true, 'payable_account_id' => Books::acc('2101')->id, 'currency_id' => Books::cur('USD')->id]));

    foreach (['name', '-receivable_balance', 'payable_balance'] as $sort) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = app(PartnerList::class)->page(['sort' => $sort, 'page' => 1, 'per_page' => 25, 'include_balance' => true, 'date' => '2026-12-31']);
        $rows = $bySort[$sort] = PartnerListResource::collection($page->items())->resolve();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        expect(count($queries))->toBeLessThanOrEqual(3)
            ->and($rows)->toHaveCount(25)
            ->and(array_filter($rows, fn (array $row) => $row['receivable_account']['code'] !== '1102' || $row['currency'] === null))->toBe([]);
    }
    // By name B-001 leads; by the receivable balance, highest first, C-030 does; by the payable balance, lowest first, B-001's
    // credit of 5.00 comes after the 30 parties with none.
    expect($bySort['name'][0]['code'])->toBe('B-001')
        ->and(array_column($bySort['payable_balance'], 'code'))->not->toContain('B-001')
        ->and(app(PartnerList::class)->page(['sort' => '-payable_balance', 'page' => 1, 'per_page' => 1, 'include_balance' => true, 'date' => '2026-12-31'])->items()[0]->code)->toBe('B-001')
        ->and($bySort['-receivable_balance'][0])->toMatchArray(['code' => 'C-030', 'receivable_balance' => '30.0000', 'over_limit' => true]);
});

it('exports the filtered list with the balances', function () {
    $owner = Books::company();
    $customer = party('C-001', ['name' => 'شركة النور', 'phone' => '0599123456', 'credit_limit' => '800', 'currency_id' => Books::cur('USD')->id]);
    $both = party('B-001', ['name' => 'مخبز الأمل', 'is_supplier' => true, 'payable_account_id' => Books::acc('2101')->id]);
    book('1102', '1000', '0', $customer);
    book('2101', '0', '250', $both);
    $both->forceFill(['is_active' => false])->save(); // after its line: a manual line never names a switched-off party (V-15)
    party('S-001', ['name' => 'مطبعة الأمل', 'is_customer' => false, 'is_supplier' => true, 'receivable_account_id' => null,
        'payable_account_id' => Books::acc('2101')->id]);

    $file = call($owner, 'GET', '/api/v1/partners/export', ['format' => 'xlsx'])->assertOk()->assertDownload();

    expect(sheetRows($file->streamedContent()))->toBe([
        ['الرمز', 'الاسم', 'النوع', 'الهاتف', 'الرقم الضريبي', 'العملة المقترحة', 'رصيد العميل (عملة الأساس)', 'جهة رصيد العميل',
            'رصيد المورد (عملة الأساس)', 'جهة رصيد المورد', 'حد الائتمان (عملة الأساس)', 'تجاوز الحد', 'الحالة'],
        ['C-001', 'شركة النور', 'عميل', '0599123456', '', 'USD', '1000.0000', 'مدين', '', '', '800.0000', 'تجاوز الحد', 'نشط'],
        ['B-001', 'مخبز الأمل', 'عميل، مورد', '', '', 'عملة الأساس', '0.0000', '', '250.0000', 'دائن', 'بلا حد', '', 'معطَّل'],
        // A supplier has no customer balance and no credit limit at all, not an unlimited one.
        ['S-001', 'مطبعة الأمل', 'مورد', '', '', 'عملة الأساس', '', '', '0.0000', '', '', '', 'نشط'],
    ]);
    // The list's filters and its ids (the bulk bar's export).
    expect(sheetRows(call($owner, 'GET', '/api/v1/partners/export', ['format' => 'xlsx', 'filter' => ['ids' => [$both->id]]])
        ->assertOk()->streamedContent()))->toHaveCount(2);
    call($owner, 'GET', '/api/v1/partners/export', ['format' => 'pdf'])->assertUnprocessable()->assertJsonValidationErrors('format');
    call($owner, 'GET', '/api/v1/partners/export', ['format' => 'xlsx', 'page' => 2])->assertUnprocessable();
    // A data-entry user holds partners.view, so exports.
    call(User::factory()->role('data_entry')->create(), 'GET', '/api/v1/partners/export', ['format' => 'xlsx'])->assertOk();
});

it('the export refuses 10,001 rows with validation_failed', function () {
    $owner = Books::company();
    $receivables = Books::acc('1102')->id;
    $rows = array_map(fn (int $n) => ['tenant_id' => $owner->tenant_id, 'code' => sprintf('X-%05d', $n), 'name' => "طرف {$n}",
        'is_customer' => true, 'is_supplier' => false, 'receivable_account_id' => $receivables, 'is_active' => true,
        'created_at' => now(), 'updated_at' => now()], range(1, 10001));
    foreach (array_chunk($rows, 2000) as $chunk) {
        DB::table('partners')->insert($chunk); // ten thousand parties in a few inserts; nothing booked
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    call($owner, 'GET', '/api/v1/partners/export', ['format' => 'xlsx'])->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('filter');
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    // Refused on the count, before a row is read.
    expect(array_filter($queries, fn (string $sql) => str_contains($sql, 'select `partners`.*')))->toBe([]);

    // 10,000 is allowed: a narrower filter exports.
    DB::table('partners')->where('code', 'X-00001')->update(['is_active' => false]);
    expect(sheetRows(call($owner, 'GET', '/api/v1/partners/export', ['format' => 'xlsx', 'filter' => ['is_active' => '1']])
        ->assertOk()->streamedContent()))->toHaveCount(10001);
});

it('another company\'s party answers 404 to its read', function () {
    Books::company();
    $id = party('C-001')->id;
    $other = Books::company('owner@other.test');

    call($other, 'GET', "/api/v1/partners/{$id}")->assertNotFound()->assertJsonPath('code', 'not_found');
    expect(call($other, 'GET', '/api/v1/partners')->assertOk()->json('data'))->toBe([]);
});

it('a line dated after the company\'s today does not count yet', function () {
    $owner = Books::company();
    $customer = party('C-001', ['credit_limit' => '800']);
    book('1102', '500', '0', $customer);
    // Booked today in an open period, dated at the year's end: not yet part of the balance (screens S3 1.1, as of today).
    travelTo('2026-12-11 10:00:00');
    book('1102', '1000', '0', $customer, date: '2026-12-31');

    $list = partners($owner, ['sort' => '-receivable_balance'])->assertOk();

    expect(row($list, 'C-001'))->toMatchArray(['receivable_balance' => '500.0000', 'over_limit' => false])
        ->and($list->json('meta.stats.receivables_total'))->toBe(figure('500.0000'))
        ->and($list->json('meta.stats.over_limit_count'))->toBe(figure(0))
        ->and(partners($owner, ['filter' => ['over_limit' => '1']])->json('data'))->toBe([]);
    call($owner, 'GET', "/api/v1/partners/{$customer->id}")->assertOk()->assertJsonPath('data.receivable_balance', '500.0000');

    // On the day itself it counts.
    travelTo('2026-12-31 12:00:00');
    expect(row(partners($owner)->assertOk(), 'C-001'))->toMatchArray(['receivable_balance' => '1500.0000', 'over_limit' => true]);
});
