<?php

namespace Tests\Feature\Accounting\BooksCheck;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\FiscalYearService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\Books;

/*
| books:check (rules section 5, docs/tests.md section 6, PK-05-P3-12): invariants 1, 2, 9 and 10, one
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

it('query 9 runs with no invoices or vouchers table', function () {
    $owner = Books::company();
    posted();

    expect(Schema::hasTable('invoices'))->toBeFalse()->and(Schema::hasTable('vouchers'))->toBeFalse()
        ->and(config('numbered_documents'))->toBe(['journal_entries']);
    [$code, $output] = check();
    expect($code)->toBe(0)->and(trim($output))->toBe('');

    // The SI sequence of 2026 has a number counted nowhere: found, though no invoices table exists.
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
