<?php

namespace Tests\Rules\R09;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Support\PublicRoutes;
use App\Support\Rules\Amount;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;
use Tests\Support\RuleCodes;
use Tests\Support\StarterPlan;
use Tests\Support\TestRoutes;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
| R-09: every amount is a decimal string. The parts PK-00 can test: the Amount rule of a Form Request
| refuses an exponent, a fifth decimal and a fifteenth digit with 422 invalid_amount, and a Resource
| gives a decimal(18,4) column as a four-decimal string. PK-05 adds the line total ("0.1" three times)
| and the scan of every resource, once lines exist.
|
| The probe table is made with DDL, which MySQL commits at once, so this file truncates instead of
| using RefreshDatabase's transaction, and empties the tables again after each test (as R03Test).
*/

uses(DatabaseTruncation::class);

beforeEach(function () {
    StarterPlan::restore(); // DatabaseTruncation emptied plans too (decision 96)
    TestRoutes::amounts();
});

afterEach(function () {
    TestRoutes::drop();
    app(TenantContext::class)->clear();
    Schema::withoutForeignKeyConstraints(function () {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table !== 'migrations') {
                DB::table($table)->truncate();
            }
        }
    });
    StarterPlan::restore(); // every database has the registration plan (decision 96)
});

/** A money field: a decimal(18,4) amount, by its name in any answer (database section 1, rules R-09); an invoice's quantity is decimal(18,4) too (decision 148 (1)). */
const MONEY_KEY = '/^(debit|credit|base_debit|base_credit|total_debit|total_credit|difference|balance|opening_balance|closing_balance|page_opening_balance|period_debit|period_credit|trial_balance_difference|net_result|price_monthly|price_yearly|amount|receivable_balance|payable_balance|credit_limit|receivables_total|payables_total|cash_total|bank_total|cheques_in_hand_total|subtotal|discount_total|tax_total|total|base_total|paid_amount|returned_total|open_balance|unit_price|discount_amount|line_subtotal|tax_amount|line_total|quantity|returned_quantity|returnable_quantity|partner_balance|base_open_balance|invoiced|collected|overdue|due_soon|returned)$/';

/** The fields that are no amount but hold a decimal string: the rates (decimal(18,8)), a tax rate (percent) and a percentage of the platform's dashboard. */
const DECIMAL_NOT_MONEY = ['exchange_rate', 'latest_rate', 'rate', 'change', 'tax_rate'];

/**
 * What is wrong with the money of $json, by its path: a float anywhere, a money field that is not a
 * four-decimal string (or null), a decimal string in a field that is no money field. $seen collects
 * the money fields met with a value.
 *
 * @param  list<string>  $seen
 * @return list<string>
 */
function moneyProblems(mixed $json, string $path, array &$seen): array
{
    if (is_array($json)) {
        $problems = [];
        foreach ($json as $key => $value) {
            // A figure of a statistics strip (screens S3 1.1) named like money: its value and previous are amounts, its change a percentage.
            if (is_array($value) && preg_match(MONEY_KEY, (string) $key) === 1) {
                if (array_keys($value) !== ['value', 'previous', 'change']) {
                    $problems[] = "{$path}.{$key} is an array that is no figure {value, previous, change}";

                    continue;
                }
                // Each part checked as a field of its own: value and previous under the money name, change as a decimal.
                array_push($problems, ...moneyProblems([$key => $value['value']], $path, $seen),
                    ...moneyProblems([$key => $value['previous']], "{$path}.{$key}.previous", $seen),
                    ...moneyProblems(['change' => $value['change']], "{$path}.{$key}", $seen));

                continue;
            }
            if (! is_array($value) && preg_match(MONEY_KEY, (string) $key) === 1) {
                if ($key === 'total' && str_contains($path, '.meta') && is_int($value)) {
                    continue; // a count under meta (a page's rows, a platform strip), not an invoice's total
                }
                if ($value !== null) {
                    $seen[] = (string) $key;
                }
                if ($value !== null && (! is_string($value) || preg_match('/^-?\d{1,14}\.\d{4}$/D', $value) !== 1)) {
                    $problems[] = "{$path}.{$key} is ".var_export($value, true).', not a four-decimal string';
                }

                continue;
            }
            array_push($problems, ...moneyProblems($value, "{$path}.{$key}", $seen));
        }

        return $problems;
    }
    $key = substr($path, (int) strrpos($path, '.') + 1);
    if (is_float($json)) {
        return ["{$path} is the float {$json}"];
    }
    // A field named like money that MONEY_KEY does not list: a number there is money sent as a number (a whole float encodes as an int).
    if (is_int($json) && preg_match('/(amount|balance|debit|credit|price)/', $key) === 1) {
        return ["{$path} is the number {$json} in a field named like money"];
    }
    if (is_string($json) && preg_match('/^-?\d+\.\d+$/D', $json) === 1 && ! in_array($key, DECIMAL_NOT_MONEY, true)) {
        return ["{$path} is the decimal '{$json}' in a field that is no money field"];
    }

    return [];
}

/**
 * Calls $uri as $user and answers its status and decoded JSON.
 *
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function callAs(User $user, string $method, string $uri, array $body = []): TestResponse
{
    Auth::forgetGuards();

    return actingAs(User::forSignIn()->findOrFail($user->id), 'web')->json($method, $uri, $body);
}

it('R-09 refuses 1e3 and 10.12345 with invalid_amount', function (mixed $amount) {
    $message = 'المبلغ غير صالح: أرقام فقط وبحد أقصى أربع خانات عشرية، ولا أكثر من خانات عملته';

    postJson('api/v1/test/amounts', ['amount' => $amount])->assertStatus(422)->assertExactJson([
        'message' => $message, 'code' => Amount::CODE, 'errors' => ['amount' => [$message]],
    ]);
    expect(DB::table(TestRoutes::TABLE)->count())->toBe(0);
})->with([
    'exponent as a string' => '1e3',
    'exponent as a number' => 1e3,
    'five decimals' => '10.12345',
    'a float' => 10.5,
    '15 digits' => '123456789012345',
]);

it('R-09 a resource gives money as a four-decimal string', function (string $sent, string $given) {
    $id = postJson('api/v1/test/amounts', ['amount' => $sent])->assertCreated()->assertExactJson([
        'data' => ['id' => 1, 'amount' => $given],
    ])->json('data.id');

    $read = getJson("api/v1/test/amounts/{$id}")->assertOk();

    expect($read->json('data.amount'))->toBe($given)
        ->and($read->getContent())->toContain('"amount":"'.$given.'"');
})->with([
    ['1234.5', '1234.5000'],
    ['0.1', '0.1000'],
    ['-0.0001', '-0.0001'],
    ['99999999999999.9999', '99999999999999.9999'],
]);

it('R-09 "0.1" three times on a line totals "0.3000"', function () {
    $owner = Books::company();
    $form = ['entry_date' => '2026-03-10', 'branch_id' => null, 'description' => 'عشر ثلاث مرات', 'reference' => null,
        'lines' => [Books::line('1101', '0.1'), Books::line('1101', '0.1'), Books::line('1101', '0.1'), Books::line('3101', '0', '0.3')]];

    $preview = callAs($owner, 'POST', '/api/v1/journal-entries/preview', $form)->assertOk();
    expect($preview->json('data'))->toMatchArray(['total_debit' => '0.3000', 'total_credit' => '0.3000', 'difference' => '0.0000',
        'rounding_line' => null, 'balanced' => true]);

    $id = callAs($owner, 'POST', '/api/v1/journal-entries', $form)->assertCreated()->json('data.id');
    $posted = callAs($owner, 'POST', "/api/v1/journal-entries/{$id}/post")->assertOk();

    expect($posted->json('data.total_debit'))->toBe('0.3000')->and($posted->json('data.total_credit'))->toBe('0.3000')
        ->and(array_column((array) $posted->json('data.lines'), 'base_debit'))->toBe(['0.1000', '0.1000', '0.1000', '0.0000'])
        ->and(DB::table('journal_entries')->where('id', $id)->first(['total_debit', 'total_credit']))
        ->toEqual((object) ['total_debit' => '0.3000', 'total_credit' => '0.3000']);
});

it('R-09 every money field of every resource is a four-decimal string', function () {
    // A company with booked money in two currencies, a reversal, a draft, a rate, and its subscription paid monthly.
    $owner = Books::company();
    $center = (int) CostCenter::query()->where('code', '11')->value('id');
    $entry = Books::posting()->post(Books::draft([Books::usd('1111', '33.33', '0', '3.7'), Books::line('3101', '0', '123.32', ['cost_center_id' => $center])]));
    Books::posting()->reverse(Books::posting()->post(Books::draft([Books::line('1101', '0.1'), Books::line('3101', '0', '0.1')])), '2026-03-11', 'عكس');
    Books::draft([Books::line('1101', '12.5')]);
    ExchangeRate::factory()->create(['currency_id' => Books::cur('USD')->id, 'rate_date' => '2026-03-01', 'created_by' => $owner->id]);
    $year = (int) FiscalYear::query()->value('id');
    // A customer and supplier with a credit limit, named by a booked line on each of its accounts.
    $partner = Partner::factory()->both()->create(['code' => 'B-001', 'credit_limit' => '800']);
    foreach ([['1102', '1000.5', '0'], ['2101', '0', '250.25']] as [$code, $debit, $credit]) {
        Books::posting()->post(Books::draft([Books::line($code, $debit, $credit, ['partner_id' => $partner->id]), Books::line('3101', $credit, $debit)]));
    }
    // An approved sales invoice of B-001 with one line, a part of it paid (written raw until PK-08) and one of its three units returned.
    $invoice = Books::invoices()->approve(Books::invoice('sales', $partner, [Books::item('4101', '33.6633', ['quantity' => '3', 'discount_amount' => '1',
        'tax_id' => Tax::query()->where('code', 'VAT16')->value('id')])]));
    expect($invoice->only(['subtotal', 'discount_total', 'tax_total', 'total', 'base_total']))->toBe(['subtotal' => '99.9900', 'discount_total' => '1.0000',
        'tax_total' => '16.0000', 'total' => '115.9900', 'base_total' => '115.9900']);
    $return = Books::invoices()->approve(Books::returnOf($invoice, [1 => '1']));
    expect($return->only(['subtotal', 'discount_total', 'tax_total', 'total']))->toBe(['subtotal' => '33.3300', 'discount_total' => '0.3300', 'tax_total' => '5.3300', 'total' => '38.6600']);
    $invoice->refresh()->forceFill(['paid_amount' => '10.5000'])->save();
    $returnForm = ['type' => 'sales_return', 'original_invoice_id' => $invoice->id, 'invoice_date' => '2026-03-20',
        'items' => [['original_item_id' => $invoice->items()->sole()->id, 'quantity' => '0.5']]];
    Attachment::factory()->create(['attachable_id' => $invoice->id, 'uploaded_by' => $owner->id]);
    // A bank on 1111, so the cash accounts list gives a balance and its strip.
    CashAccount::factory()->bank()->create(['account_id' => Books::acc('1111')->id]);
    [$usd, $bank] = [Books::cur('USD')->id, Books::acc('1111')->id];
    // Three credits at 3.7055 against one debit give a rounding line of 0.01.
    $previewForm = ['entry_date' => '2026-03-10', 'branch_id' => null, 'description' => null, 'reference' => null, 'lines' => [
        Books::usd('1111', '100.00', '0', '3.7055'), Books::usd('1111', '0', '33.33', '3.7055'), Books::usd('1111', '0', '33.33', '3.7055'),
        Books::usd('1111', '0', '33.34', '3.7055')]];
    app(TenantContext::class)->clear();
    DB::table('subscriptions')->update(['status' => 'active', 'billing_cycle' => 'monthly', 'current_period_ends_at' => now()->addMonth()]);
    $platform = User::forSignIn()->findOrFail(DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => bcrypt('password'), 'created_at' => now(), 'updated_at' => now()]));

    // How each GET route of the API is called: its path ids and its query. The exports, the logo and an attachment answer files, no JSON;
    // the e-mail link is public. A new GET route fails here until it has its line.
    $ids = ['account' => $bank, 'costCenter' => $center, 'journalEntry' => $entry->id, 'fiscalYear' => $year,
        'user' => $owner->id, 'id' => $owner->tenant_id, 'partner' => $partner->id, 'invoice' => $invoice->id];
    $march = ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'];
    $queries = [
        'api/v1/accounts' => ['include' => 'balance', 'balance_date' => '2026-12-31'],
        // The log reads its dates in the company's zone: yesterday to tomorrow there holds today's rows at any hour.
        'api/v1/audit-logs' => ['filter' => ['date_from' => now('Asia/Hebron')->subDay()->toDateString(), 'date_to' => now('Asia/Hebron')->addDay()->toDateString()]],
        'api/v1/exchange-rates' => ['filter' => ['currency_id' => $usd]],
        'api/v1/exchange-rates/latest' => ['currency_id' => $usd, 'date' => '2026-03-10'],
        'api/v1/periods' => ['filter' => ['fiscal_year_id' => $year]],
        'api/v1/partners' => ['include' => 'balance'],
        'api/v1/cash-accounts' => ['include' => 'balance'],
        'api/v1/invoices' => ['filter' => ['type' => 'sales'] + $march],
        'api/v1/attachments' => ['filter' => ['attachable_type' => 'invoices', 'attachable_id' => $invoice->id]],
        'api/v1/reports/general-ledger' => ['filter' => ['account_id' => $bank] + $march],
    ];
    $files = '#^api/v1/(.+/export|invoices/print|settings/logo|attachments/\{attachment\})$#';

    $problems = $seen = [];
    $called = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $uri = $route->uri();
        if (! in_array('GET', $route->methods(), true) || ! str_starts_with($uri, 'api/v1/') || str_starts_with($uri, 'api/v1/test/')
            || in_array("GET /{$uri}", PublicRoutes::LIST, true) || preg_match($files, $uri) === 1) {
            continue;
        }
        $path = preg_replace_callback('/\{(\w+)\}/', fn (array $m) => (string) ($ids[$m[1]] ?? "missing-{$m[1]}"), $uri);
        $query = isset($queries[$uri]) ? '?'.http_build_query($queries[$uri]) : '';
        $response = callAs(str_starts_with($uri, 'api/v1/platform') ? $platform : $owner, 'GET', "/{$path}{$query}");
        $called++;
        if (! $response->isSuccessful()) {
            $problems[] = "GET /{$uri} answered {$response->getStatusCode()}: give it its ids and query here";

            continue;
        }
        array_push($problems, ...moneyProblems($response->json(), "GET /{$uri}", $seen));
    }
    // The preview's answer is the one resource of PK-05 no GET route gives.
    $preview = callAs($owner, 'POST', '/api/v1/journal-entries/preview', $previewForm)->assertOk();
    array_push($problems, ...moneyProblems($preview->json(), 'POST /api/v1/journal-entries/preview', $seen));
    // And the invoice preview's (PK-07-P3-03): B-001 is a customer with a credit limit, so its balance is given.
    $invoicePreview = callAs($owner, 'POST', '/api/v1/invoices/preview', ['type' => 'sales', 'partner_id' => $partner->id,
        'invoice_date' => '2026-03-10', 'currency_id' => Books::cur('USD')->id, 'exchange_rate' => '3.7055', 'items' => [['quantity' => '3',
            'unit_price' => '33.33', 'discount_amount' => '1.00', 'tax_id' => Tax::query()->where('code', 'VAT16')->value('id')]]])->assertOk();
    array_push($problems, ...moneyProblems($invoicePreview->json(), 'POST /api/v1/invoices/preview', $seen));
    // And a return's, with what is left of its line, and the return itself (PK-07-P3-06).
    $returnPreview = callAs($owner, 'POST', '/api/v1/invoices/preview', $returnForm)->assertOk();
    expect($returnPreview->json('data.items.0.returnable_quantity'))->toBe('2.0000');
    array_push($problems, ...moneyProblems($returnPreview->json(), 'POST /api/v1/invoices/preview (sales_return)', $seen));
    array_push($problems, ...moneyProblems(callAs($owner, 'GET', "/api/v1/invoices/{$return->id}")->assertOk()->json(), 'GET /api/v1/invoices/{invoice} (sales_return)', $seen));
    // The list of invoices gives each type its own strip (PK-07-P3-05).
    foreach (['purchase', 'sales_return'] as $type) {
        $list = callAs($owner, 'GET', '/api/v1/invoices?'.http_build_query(['filter' => ['type' => $type] + $march]))->assertOk();
        array_push($problems, ...moneyProblems($list->json(), "GET /api/v1/invoices ({$type})", $seen));
    }

    expect($problems)->toBe([])
        ->and($called)->toBeGreaterThanOrEqual(28)
        ->and(array_values(array_diff(['debit', 'credit', 'base_debit', 'base_credit', 'total_debit', 'total_credit', 'difference', 'balance',
            'opening_balance', 'closing_balance', 'page_opening_balance', 'period_debit', 'period_credit', 'trial_balance_difference',
            'net_result', 'price_monthly', 'price_yearly', 'amount', 'receivable_balance', 'payable_balance', 'credit_limit',
            'receivables_total', 'payables_total', 'cash_total', 'bank_total', 'cheques_in_hand_total', 'subtotal', 'discount_total', 'tax_total',
            'total', 'base_total', 'paid_amount', 'returned_total', 'open_balance', 'unit_price', 'discount_amount', 'line_subtotal', 'tax_amount',
            'line_total', 'quantity', 'returned_quantity', 'returnable_quantity', 'partner_balance', 'base_open_balance', 'invoiced', 'collected', 'overdue',
            'due_soon', 'returned'], $seen)))->toBe([])
        ->and($preview->json('data.rounding_line.base_credit'))->toBe('0.0100');
});

it('R-09 the money of parties and cash accounts is a four-decimal string at zero, below zero and at fourteen digits', function () {
    $owner = Books::company();
    $largest = '99999999999999.99'; // the most decimal(18,4) holds in the two decimals of ILS
    $call = function (string $method, string $uri, array $body = []) use ($owner): TestResponse {
        $seen = [];
        $response = callAs($owner, $method, $uri, $body);
        expect($response->isSuccessful())->toBeTrue("{$method} {$uri} answered {$response->getStatusCode()}")
            ->and(moneyProblems($response->json(), "{$method} {$uri}", $seen))->toBe([]);

        return $response;
    };
    $figure = fn (string $value) => ['value' => $value, 'previous' => null, 'change' => null];
    $party = fn (string $code, ?string $limit, bool $supplier = false) => (int) $call('POST', '/api/v1/partners', ['code' => $code, 'name' => $code,
        'is_customer' => ! $supplier, 'is_supplier' => $supplier, 'credit_limit' => $limit])->json('data.id');
    $book = fn (array $line) => Books::posting()->post(Books::draft([$line, Books::line('3101', $line['credit'], $line['debit'])]));
    $on = fn (string $account, string $debit, string $credit, int $partner) => $book(Books::line($account, $debit, $credit, ['partner_id' => $partner]));

    // Nothing booked: every balance and total is a zero with its four decimals.
    $zero = $party('C-0', '0');
    $large = $party('C-9', $largest);
    $supplier = $party('S-1', null, true);
    $ledger = Account::factory()->create(['currency_id' => Books::cur('ILS')->id]);
    $box = (int) $call('POST', '/api/v1/cash-accounts', ['type' => 'cash', 'name' => 'صندوق', 'currency_id' => Books::cur('ILS')->id,
        'account_id' => $ledger->id])->json('data.id');
    $bank = (int) $call('POST', '/api/v1/cash-accounts', ['type' => 'bank', 'name' => 'بنك', 'currency_id' => Books::cur('USD')->id,
        'account_id' => Books::acc('1111')->id])->json('data.id');
    $parties = $call('GET', '/api/v1/partners?include=balance&sort=code');
    expect(array_column((array) $parties->json('data'), 'receivable_balance', 'code'))->toBe(['C-0' => '0.0000', 'C-9' => '0.0000', 'S-1' => null])
        ->and(array_column((array) $parties->json('data'), 'credit_limit', 'code'))->toBe(['C-0' => '0.0000', 'C-9' => "{$largest}00", 'S-1' => null])
        ->and($parties->json('data.2.payable_balance'))->toBe('0.0000')
        ->and($parties->json('meta.stats.receivables_total'))->toBe($figure('0.0000'))
        ->and($parties->json('meta.stats.payables_total'))->toBe($figure('0.0000'));
    $cash = $call('GET', '/api/v1/cash-accounts?include=balance');
    expect(array_column((array) $cash->json('data'), 'balance', 'id'))->toBe([$box => '0.0000', $bank => '0.0000'])
        ->and($cash->json('meta.stats'))->toBe(['cash_total' => $figure('0.0000'), 'bank_total' => $figure('0.0000'), 'cheques_in_hand_total' => $figure('0.0000')]);

    // Below zero: a customer and a supplier paid too much, a bank overdrawn by 0.01 USD. A party's balance has no sign but a side; a total and a cash balance have the sign.
    $on('1102', '0', '0.01', $zero);
    $on('2101', '0.5', '0', $supplier);
    Books::posting()->post(Books::draft([Books::usd('1111', '0', '0.01', '3.7'), Books::line('3101', '0.04', '0')]));
    $parties = $call('GET', '/api/v1/partners?include=balance&sort=code');
    expect($parties->json('data.0'))->toMatchArray(['receivable_balance' => '0.0100', 'receivable_side' => 'credit', 'over_limit' => false])
        ->and($parties->json('data.2'))->toMatchArray(['payable_balance' => '0.5000', 'payable_side' => 'debit'])
        ->and($parties->json('meta.stats.receivables_total'))->toBe($figure('-0.0100'))
        ->and($parties->json('meta.stats.payables_total'))->toBe($figure('-0.5000'));
    $cash = $call('GET', '/api/v1/cash-accounts?include=balance');
    expect(array_column((array) $cash->json('data'), 'balance', 'id'))->toBe([$box => '0.0000', $bank => '-0.0100'])
        ->and($cash->json('meta.stats.bank_total'))->toBe($figure('-0.0400'));

    // Fourteen digits: no exponent, no lost decimal, no float on the way. The small balances are cleared first, so each total
    // is the large one alone. No manual line reaches a cheque account, so the cheques' total stays at zero until PK-08.
    $on('1102', '0.01', '0', $zero);
    $on('1102', $largest, '0', $large);
    $on('2101', '0', '0.5', $supplier);
    $on('2101', '0', $largest, $supplier);
    $book(Books::line($ledger->code, $largest));
    $parties = $call('GET', '/api/v1/partners?include=balance&sort=-receivable_balance');
    expect($parties->json('data.0'))->toMatchArray(['code' => 'C-9', 'receivable_balance' => "{$largest}00", 'credit_limit' => "{$largest}00", 'over_limit' => false])
        ->and($parties->json('meta.stats.receivables_total'))->toBe($figure("{$largest}00"))
        ->and($parties->json('meta.stats.payables_total'))->toBe($figure("{$largest}00"));
    $cash = $call('GET', '/api/v1/cash-accounts?include=balance&sort=-balance');
    expect($cash->json('data.0'))->toMatchArray(['id' => $box, 'balance' => "{$largest}00"])
        ->and($cash->json('meta.stats.cash_total'))->toBe($figure("{$largest}00"));

    // One party, and the answer of each write of a party and of a cash account, give the same money.
    $form = ['code' => 'C-9', 'name' => 'C-9', 'is_customer' => true, 'is_supplier' => false, 'credit_limit' => $largest];
    foreach ([["partners/{$large}", $form, ['receivable_balance' => "{$largest}00", 'credit_limit' => "{$largest}00"]],
        ["cash-accounts/{$box}", ['name' => 'صندوق'], ['balance' => "{$largest}00"]],
        ["cash-accounts/{$bank}", ['name' => 'بنك'], ['balance' => '-0.0100']]] as [$path, $body, $money]) {
        foreach ([['PUT', '', $body], ['POST', '/deactivate', []], ['POST', '/activate', []]] as [$method, $action, $sent]) {
            expect($call($method, "/api/v1/{$path}{$action}", $sent)->json('data'))->toMatchArray($money);
        }
    }
    expect($call('GET', "/api/v1/partners/{$large}")->json('data'))->toMatchArray(['receivable_balance' => "{$largest}00", 'credit_limit' => "{$largest}00"]);
});

it('R-09 the rule tests of PK-00 carry their rule code in their names', function () {
    // Every test of these files proves its rule, so its name starts with the rule's code (tests.md section 1).
    $files = [
        'tests/Feature/Security/RoutesTest.php' => 'SB-01',
        'tests/Feature/Security/ConfigTest.php' => 'SB-(06|12)',
        'tests/Feature/Security/HeadersTest.php' => 'SB-10',
        'tests/Feature/Security/ResponseTest.php' => 'SB-08',
        'tests/Arch/InputTest.php' => 'SB-04',
        'tests/Arch/MoneyTest.php' => 'R-09',
        'tests/Arch/ResponseShapeTest.php' => 'SB-08',
        'tests/Rules/R09Test.php' => 'R-09',
    ];
    expect(RuleCodes::misnamed($files))->toBe([]);
});
