<?php

namespace Tests\Feature\Accounting\BooksCheck;

use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Posting\Checks\CashBoxNotNegative;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\Books;

/*
| books:check (rules section 5, docs/tests.md section 6, PK-05-P3-12, PK-06-P3-08): invariants 1, 2, 3, 7, 9 and 10, one
| SQL query each, for every company or one (--tenant). Each fixture posts real entries through
| PostingService, then breaks one invariant with raw SQL as only a fault outside the application could,
| and the command must find it. Those tests are in the group books-unchecked, so the hook of
| tests/Pest.php does not fail them for the row they leave on purpose.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** A posted manual entry of $amount ILS, 1101 against 3101, dated $date. */
function posted(string $amount = '100.00', string $date = '2026-03-10'): JournalEntry
{
    return Books::posting()->post(Books::draft([Books::line('1101', $amount), Books::line('3101', '0', $amount)], ['entry_date' => $date]));
}

/**
 * Runs books:check with $options.
 *
 * @param  array<string, mixed>  $options
 * @return array{int, string} the exit code and the output
 */
function check(array $options = []): array
{
    $code = Artisan::call('books:check', $options);

    return [$code, Artisan::output()];
}

it('query 1 finds an entry whose lines do not equal its totals', function () {
    $owner = Books::company();
    $entry = posted();
    posted('50.00');

    // Both totals raised together keep the table's balance check happy; the lines still sum to 100.
    DB::update('UPDATE journal_entries SET total_debit = 200, total_credit = 200 WHERE id = ?', [$entry->id]);

    [$code, $output] = check();
    expect($code)->toBe(1)
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 1: tenant_id={$owner->tenant_id}, id={$entry->id}")
        ->and(substr_count($output, 'invariant 1:'))->toBe(1);
})->group('books-unchecked');

it('query 2 finds an unbalanced year', function () {
    $owner = Books::company();
    $entry = posted();
    $year = $entry->fiscal_year_id;

    DB::update('UPDATE journal_lines SET base_debit = 90 WHERE journal_entry_id = ? AND base_debit > 0', [$entry->id]);

    [$code, $output] = check();
    expect($code)->toBe(1)
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 2: tenant_id={$owner->tenant_id}, fiscal_year_id={$year}")
        // WITH ROLLUP: the company's total row too.
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 2: tenant_id={$owner->tenant_id}, fiscal_year_id=NULL");
})->group('books-unchecked');

it('query 9 finds a gap in JV numbers', function () {
    $owner = Books::company();
    posted();
    $second = posted();
    [$code] = check();
    expect($code)->toBe(0);

    // JV-2026-00002 renumbered 00003 and the sequence moved on: two numbers, the highest 3, next 4.
    DB::update("UPDATE journal_entries SET number = 'JV-2026-00003' WHERE id = ?", [$second->id]);
    DB::update("UPDATE document_sequences SET next_number = 4 WHERE tenant_id = ? AND document_type = 'journal_entry' AND series = '2026'",
        [$owner->tenant_id]);

    [$code, $output] = check();
    expect($code)->toBe(1)
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 9: tenant_id={$owner->tenant_id}, document_type=journal_entry, series=2026");
})->group('books-unchecked');

it('query 9 finds a gap in SI numbers', function () {
    $owner = Books::company();
    $customer = Partner::factory()->customer()->create();
    $sale = fn () => Books::invoices()->approve(Books::invoice('sales', $customer, [Books::item('4101', '100.00')]));
    $sale();
    $second = $sale();
    [$code] = check();
    expect($code)->toBe(0)->and($second->number)->toBe('SI-2026-00002');

    // SI-2026-00002 renumbered 00003 and the sequence moved on: two numbers, the highest 3, next 4.
    DB::update("UPDATE invoices SET number = 'SI-2026-00003' WHERE id = ?", [$second->id]);
    DB::update("UPDATE document_sequences SET next_number = 4 WHERE tenant_id = ? AND document_type = 'sales_invoice' AND series = '2026'",
        [$owner->tenant_id]);

    [$code, $output] = check();
    expect($code)->toBe(1)
        ->and($output)->toBe("tenant {$owner->tenant_id} invariant 9: tenant_id={$owner->tenant_id}, document_type=sales_invoice, series=2026\n");
})->group('books-unchecked');

it('query 10 finds a line on a group account and a post after the lock', function () {
    $owner = Books::company();
    $onGroup = posted();
    $afterLock = posted('70.00', '2026-01-15');
    $outside = posted('30.00', '2026-04-10');
    Books::lockThrough(1);
    [$code] = check();
    expect($code)->toBe(0);

    DB::update('UPDATE journal_lines SET account_id = ? WHERE journal_entry_id = ? AND line_no = 1', [Books::acc('1110')->id, $onGroup->id]);
    DB::update('UPDATE journal_entries je JOIN periods p ON p.id = je.period_id SET je.posted_at = p.locked_at + INTERVAL 1 HOUR WHERE je.id = ?',
        [$afterLock->id]);
    DB::update("UPDATE journal_entries SET entry_date = '2026-05-02' WHERE id = ?", [$outside->id]); // April's entry dated in May

    [$code, $output] = check();
    expect($code)->toBe(1)
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 10: tenant_id={$owner->tenant_id}, id={$onGroup->id}")
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 10: tenant_id={$owner->tenant_id}, id={$afterLock->id}")
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 10: tenant_id={$owner->tenant_id}, id={$outside->id}")
        ->and(substr_count($output, 'invariant 10:'))->toBe(3);
})->group('books-unchecked');

it('a clean company gives no row and exit code 0', function () {
    Books::company();
    $entry = posted();
    Books::posting()->post(Books::draft([Books::usd('1111', '100.00', '0', '3.7055'), Books::usd('1111', '0', '33.33', '3.7055'),
        Books::usd('1111', '0', '33.33', '3.7055'), Books::usd('1111', '0', '33.34', '3.7055')]));
    Books::posting()->reverse($entry, '2026-03-20', 'عكس');
    posted('10.00', '2026-01-05');
    Books::lockThrough(1);

    [$code, $output] = check();
    expect($code)->toBe(0)->and(trim($output))->toBe('');
});

it('--tenant checks one company', function () {
    $broken = Books::company();
    $entry = posted();
    $clean = Books::company('owner@clean.test');
    posted();
    DB::update('UPDATE journal_entries SET total_debit = 200, total_credit = 200 WHERE id = ?', [$entry->id]);

    [$code, $output] = check(['--tenant' => $clean->tenant_id]);
    expect($code)->toBe(0)->and(trim($output))->toBe('');

    [$code, $output] = check(['--tenant' => $broken->tenant_id]);
    expect($code)->toBe(1)->and($output)->toContain("tenant {$broken->tenant_id} invariant 1:")
        ->and($output)->not->toContain("tenant {$clean->tenant_id} ");
})->group('books-unchecked');

it('query 9 runs with no voucher', function () {
    $owner = Books::company();
    posted();

    expect(DB::table('vouchers')->count())->toBe(0)->and(DB::table('invoices')->count())->toBe(0)
        ->and(config('numbered_documents'))->toBe(['journal_entries', 'invoices']);
    [$code, $output] = check();
    expect($code)->toBe(0)->and(trim($output))->toBe('');

    // The SI sequence of 2026 has a number no invoice carries: found.
    DB::update("UPDATE document_sequences SET next_number = 2 WHERE tenant_id = ? AND document_type = 'sales_invoice' AND series = '2026'",
        [$owner->tenant_id]);
    [$code, $output] = check();
    expect($code)->toBe(1)->and($output)->toContain('document_type=sales_invoice, series=2026');
})->group('books-unchecked');

it('query 9 keeps a series apart from one that starts with its name', function () {
    Books::company();
    posted();
    // A year named 2026-B: its JV-2026-B-00001 belongs to it, not to 2026.
    app(FiscalYearService::class)->create(['name' => '2026-B', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
    expect(posted('20.00', '2027-02-10')->number)->toBe('JV-2026-B-00001');

    [$code, $output] = check();
    expect($code)->toBe(0)->and(trim($output))->toBe('');
});

it('query 9 builds its query from more than one numbered table', function () {
    $owner = Books::company();
    posted();
    // The same table twice stands in for invoices and vouchers: the SQL holds, and each number counts twice.
    config(['numbered_documents' => ['journal_entries', 'journal_entries']]);

    [$code, $output] = check();
    expect($code)->toBe(1)->and($output)->toBe("tenant {$owner->tenant_id} invariant 9: tenant_id={$owner->tenant_id}, document_type=journal_entry, series=2026\n");
})->group('books-unchecked');

it('--tenant refuses anything but a company id', function () {
    foreach (['abc', '', '12a', '-1'] as $tenant) {
        expect(check(['--tenant' => $tenant])[0])->toBe(2);
    }
});

it('the hook after every test fails a test that leaves a broken row', function () {
    Books::company();
    $entry = posted();
    assertBooksClean();

    DB::update('UPDATE journal_entries SET total_debit = 200, total_credit = 200 WHERE id = ?', [$entry->id]);

    expect(fn () => assertBooksClean())->toThrow(AssertionFailedError::class, "invariant 1: tenant_id={$entry->tenant_id}, id={$entry->id}");
})->group('books-unchecked');

/** A document of $table with $id, standing in for PK-07 and PK-08's models. */
function document(string $table, int $id): Model
{
    $model = new class extends Model {};
    $model->setTable($table)->forceFill(['id' => $id]);
    $model->exists = true;

    return $model;
}

/**
 * An entry of $type with $lines dated 2026-03-10, its source $source, posted through PostingService::postNew.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function postedNew(JournalEntryType $type, array $lines, ?Model $source): JournalEntry
{
    return Books::posting()->postNew(new EntryData($type, '2026-03-10', 'قيد', $lines, source: $source));
}

/**
 * The cash box on 1101 and the bank on 1111 of the company, each limited to its ledger's currency.
 *
 * @return array{CashAccount, CashAccount}
 */
function moneyAccounts(): array
{
    $ils = Books::cur('ILS')->id;
    Books::acc('1101')->forceFill(['currency_id' => $ils])->save();

    return [CashAccount::create(['type' => 'cash', 'name' => 'الصندوق الرئيسي', 'account_id' => Books::acc('1101')->id, 'currency_id' => $ils]),
        CashAccount::create(['type' => 'bank', 'name' => 'بنك فلسطين', 'account_id' => Books::acc('1111')->id, 'currency_id' => Books::cur('USD')->id])];
}

it('query 3 runs with no voucher and no cheque table', function () {
    $owner = Books::company();
    $customer = Partner::factory()->customer()->create();
    $supplier = Partner::factory()->supplier()->create();

    expect(Schema::hasTable('cheques'))->toBeFalse()
        ->and(DB::table('vouchers')->count())->toBe(0)
        ->and(DB::table('invoices')->count())->toBe(0);
    expect(config('invariant_parts.03-partner-receivables'))->toBe(['03-invoices-receivable'])
        ->and(config('invariant_parts.03-partner-payables'))->toBe(['03-invoices-payable']);
    [$code, $output] = check();
    expect($code)->toBe(0)->and(trim($output))->toBe('');

    // A document's lines on each control account with no document to answer them (no invoice 7 or 8): found.
    postedNew(JournalEntryType::SalesInvoice, [Books::line('1102', '100.00', '0', ['partner_id' => $customer->id]), Books::line('4101', '0', '100.00')],
        document('invoices', 7));
    postedNew(JournalEntryType::PurchaseInvoice, [Books::line('5101', '40.00'), Books::line('2101', '0', '40.00', ['partner_id' => $supplier->id])],
        document('invoices', 8));
    $ils = Books::cur('ILS')->id;

    [$code, $output] = check();
    expect($code)->toBe(1)
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 3: side=receivable, tenant_id={$owner->tenant_id}, partner_id={$customer->id}, currency_id={$ils}, difference=100.0000")
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 3: side=payable, tenant_id={$owner->tenant_id}, partner_id={$supplier->id}, currency_id={$ils}, difference=40.0000")
        ->and(substr_count($output, 'invariant 3:'))->toBe(2);
})->group('books-unchecked');

it('query 3 finds an invoice whose total differs from its receivable line', function () {
    $owner = Books::company();
    [$customer, $supplier] = [Partner::factory()->customer()->create(), Partner::factory()->supplier()->create()];
    $sale = Books::invoices()->approve(Books::invoice('sales', $customer, [Books::item('4101', '100.00')]));
    $purchase = Books::invoices()->approve(Books::invoice('purchase', $supplier, [Books::item('5101', '40.00')]));
    // A draft owes nothing yet; an invoice in USD is counted in USD.
    Books::invoice('sales', $customer, [Books::item('4101', '70.00')]);
    Books::invoices()->approve(Books::invoice('sales', $customer, [Books::item('4101', '10.00')], ['currency_id' => Books::cur('USD')->id, 'exchange_rate' => '3.7']));
    [$code, $output] = check();
    expect($code)->toBe(0)->and(trim($output))->toBe('');

    DB::update('UPDATE invoices SET total = total + 5 WHERE id = ?', [$sale->id]);
    DB::update('UPDATE invoices SET total = total - 1 WHERE id = ?', [$purchase->id]);
    $ils = Books::cur('ILS')->id;

    [$code, $output] = check();
    expect($code)->toBe(1)
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 3: side=receivable, tenant_id={$owner->tenant_id}, partner_id={$customer->id}, currency_id={$ils}, difference=-5.0000")
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 3: side=payable, tenant_id={$owner->tenant_id}, partner_id={$supplier->id}, currency_id={$ils}, difference=1.0000")
        ->and(substr_count($output, 'invariant 3:'))->toBe(2);
})->group('books-unchecked');

it('query 3 finds a return whose total differs from its receivable or payable line', function () {
    $owner = Books::company();
    [$customer, $supplier] = [Partner::factory()->customer()->create(), Partner::factory()->supplier()->create()];
    $sale = Books::invoices()->approve(Books::invoice('sales', $customer, [Books::item('4101', '100.00')]));
    $purchase = Books::invoices()->approve(Books::invoice('purchase', $supplier, [Books::item('5101', '40.00')]));
    $returns = [Books::invoices()->approve(Books::returnOf($sale, [1 => '0.5'])), Books::invoices()->approve(Books::returnOf($purchase, [1 => '1']))];
    Books::returnOf($sale, [1 => '0.1']); // a draft gives nothing back yet
    [$code, $output] = check();
    expect($code)->toBe(0)->and(trim($output))->toBe('');

    DB::update('UPDATE invoices SET total = total + 5 WHERE id = ?', [$returns[0]->id]);
    DB::update('UPDATE invoices SET total = total - 1 WHERE id = ?', [$returns[1]->id]);
    $ils = Books::cur('ILS')->id;

    [$code, $output] = check();
    expect($code)->toBe(1)
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 3: side=receivable, tenant_id={$owner->tenant_id}, partner_id={$customer->id}, currency_id={$ils}, difference=5.0000")
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 3: side=payable, tenant_id={$owner->tenant_id}, partner_id={$supplier->id}, currency_id={$ils}, difference=-1.0000")
        ->and(substr_count($output, 'invariant 3:'))->toBe(2);
})->group('books-unchecked');

it('query 3 leaves manual lines out', function () {
    Books::company();
    $customer = Partner::factory()->customer()->create();
    $supplier = Partner::factory()->supplier()->create();

    // A manual entry, an opening entry (no source) and a reversed manual entry name both parties on their control accounts.
    $manual = Books::posting()->post(Books::draft([Books::line('1102', '100.00', '0', ['partner_id' => $customer->id]),
        Books::line('2101', '0', '100.00', ['partner_id' => $supplier->id])]));
    postedNew(JournalEntryType::Opening, [Books::line('1102', '30.00', '0', ['partner_id' => $customer->id]), Books::line('3101', '0', '30.00')], null);
    Books::posting()->reverse(Books::posting()->post(Books::draft([Books::line('1102', '25.00', '0', ['partner_id' => $customer->id]),
        Books::line('4101', '0', '25.00')])), '2026-03-20', 'عكس');
    expect($manual->source_type)->toBeNull();

    [$code, $output] = check();
    expect($code)->toBe(0)->and(trim($output))->toBe('');
});

it('query 7 finds a cash box below zero at the end of a day', function () {
    $owner = Books::company();
    [$box] = moneyAccounts();
    posted('100.00', '2026-03-10'); // 100.00 into the box on 1101
    // Out of the box and back in on one day: the day ends at 100.00, so a dip inside the day is no finding.
    Books::posting()->post(Books::draft([Books::line('3101', '80.00'), Books::line('1101', '0', '80.00')], ['entry_date' => '2026-03-11']));
    posted('80.00', '2026-03-11');
    // The bank below zero is no finding (only a cash box is checked).
    Books::posting()->post(Books::draft([Books::line('3101', '370.00'), Books::usd('1111', '0', '100.00', '3.70')], ['entry_date' => '2026-03-11']));
    [$code] = check();
    expect($code)->toBe(0);

    // A raw line takes 150.00 out of the box on 2026-03-12: the day ends at -50.00; later days come back above zero.
    $out = Books::posting()->post(Books::draft([Books::line('3101', '150.00'), Books::line('1107', '0', '150.00')], ['entry_date' => '2026-03-12']));
    Books::moveLine($out, 2, '1101');
    posted('500.00', '2026-03-20');

    [$code, $output] = check();
    expect($code)->toBe(1)
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 7: tenant_id={$owner->tenant_id}, cash_account_id={$box->id}")
        ->and(substr_count($output, 'invariant 7:'))->toBe(1)
        // The same reading of a day as the posting check of V-29.
        ->and(CashBoxNotNegative::lowestDay((int) $box->account_id))->toBe('-50.0000');
})->group('books-unchecked');

it('query 7 runs with no voucher and no cheque table', function () {
    $owner = Books::company();
    [$box] = moneyAccounts();

    foreach (['cheques', 'cheque_events'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
    expect(DB::table('vouchers')->count())->toBe(0);
    expect(config('invariant_parts.07-cash-accounts'))->toBe([]);
    posted('100.00', '2026-03-10');
    [$code, $output] = check();
    expect($code)->toBe(0)->and(trim($output))->toBe('');

    // A voucher's line on the box's ledger with no voucher part to answer it: the journal part alone runs and finds it.
    postedNew(JournalEntryType::Receipt, [Books::line('1101', '60.00'), Books::line('4101', '0', '60.00')], document('vouchers', 9));

    [$code, $output] = check();
    expect($code)->toBe(1)
        ->and($output)->toContain("tenant {$owner->tenant_id} invariant 7: tenant_id={$owner->tenant_id}, cash_account_id={$box->id}, difference=60.0000")
        ->and(substr_count($output, 'invariant 7:'))->toBe(1);
})->group('books-unchecked');

it('query 7 joins the document parts listed for it, comments and all', function () {
    Books::company();
    [$box] = moneyAccounts();
    postedNew(JournalEntryType::Receipt, [Books::line('1101', '60.00'), Books::line('4101', '0', '60.00')], document('vouchers', 9));
    expect(check()[0])->toBe(1);

    // A stand-in for PK-08's voucher part, a comment line first: the box's 60.00 now has its document, so nothing is found.
    $dir = base_path('app/Modules/Accounting/Invariants/parts');
    $made = ! is_dir($dir) && mkdir($dir);
    $file = "{$dir}/07-test-stand-in.sql";
    file_put_contents($file, "-- A stand-in voucher part.\nSELECT tenant_id, id AS cash_account_id, -60.0000 AS amt FROM cash_accounts WHERE id = {$box->id};\n");
    try {
        config(['invariant_parts.07-cash-accounts' => ['07-test-stand-in']]);
        [$code, $output] = check();
        expect($code)->toBe(0)->and(trim($output))->toBe('');
    } finally {
        unlink($file);
        if ($made) {
            rmdir($dir);
        }
    }
})->group('books-unchecked');
