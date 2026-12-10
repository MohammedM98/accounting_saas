<?php

namespace Tests\Rules\R07;

use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Core\Models\Tenant;
use App\Support\DocumentSequences;
use App\Support\Sequence;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\Support\StarterPlan;

/*
| R-07: within a company, a document type and a series (a fiscal year), numbers run 1, 2, 3 … with no
| gap and no repeat. Sequence::next reads the document_sequences row FOR UPDATE inside the posting
| transaction, so a rolled-back transaction gives its number back. The race is real: the probe
| command (registered only in testing) runs in separate PHP processes on their own MySQL connections,
| so the rows they read must be committed — this file truncates instead of using RefreshDatabase's
| transaction, and empties the tables again after each test so later files start clean.
| PK-05, PK-07 and PK-08 add their documents (journal entries, invoices, vouchers) here.
*/

uses(DatabaseTruncation::class);

beforeEach(fn () => StarterPlan::restore()); // DatabaseTruncation emptied plans too (decision 96)

afterEach(function () {
    app(TenantContext::class)->clear();
    // DatabaseTruncation empties the tables only before a test; the files after this one expect them empty.
    Schema::withoutForeignKeyConstraints(function () {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table !== 'migrations') {
                DB::table($table)->truncate();
            }
        }
    });
    StarterPlan::restore(); // every database has the registration plan (decision 96)
});

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/** A company with the seven sequences of series 2026, committed so the probe processes see them. */
function companyWithSequences(): Tenant
{
    $tenant = Tenant::factory()->create();
    asCompany($tenant, fn () => DB::transaction(fn () => app(DocumentSequences::class)->createForYear('2026')));

    return $tenant;
}

/**
 * Starts $processes probe processes at the same moment; each takes $each journal numbers of series
 * 2026, one transaction per number, holding the row lock $holdMs before it commits.
 *
 * @return list<list<array{string, int}>> each process's numbers in the order it took them, each
 *                                        with the milliseconds it waited for the row lock
 */
function probe(Tenant $tenant, int $processes, int $each, int $holdMs): array
{
    // Every process waits for the same moment after it has booted, so their transactions overlap.
    // The children use the parent's database (a parallel run gives each worker its own).
    $startAt = sprintf('%.3f', microtime(true) + 3);
    $database = DB::connection()->getDatabaseName();
    $results = Process::pool(function (Pool $pool) use ($tenant, $processes, $each, $holdMs, $startAt, $database) {
        for ($i = 0; $i < $processes; $i++) {
            $pool->path(base_path())->timeout(60)->env(['DB_DATABASE' => $database])->command([
                PHP_BINARY, 'artisan', 'sequence:probe', (string) $tenant->id, 'journal_entry', '2026', (string) $each,
                "--hold={$holdMs}", "--start-at={$startAt}",
            ]);
        }
    })->start()->wait();

    return array_map(function ($result) {
        if (! $result->successful()) {
            throw new RuntimeException('sequence:probe failed: '.$result->errorOutput().$result->output());
        }
        // Only the probe's own lines ("JV-2026-00001 12"); a notice on stdout is not a number.
        preg_match_all('/^([A-Z]{2}-\S+) (\d+)$/m', $result->output(), $lines, PREG_SET_ORDER);

        return array_map(fn (array $line) => [$line[1], (int) $line[2]], $lines);
    }, array_values($results->collect()->all()));
}

/**
 * The numbers of all processes, sorted.
 *
 * @param  list<list<array{string, int}>>  $perProcess
 * @return list<string>
 */
function sortedNumbers(array $perProcess): array
{
    $all = array_column(array_merge(...$perProcess), 0);
    sort($all);

    return $all;
}

/**
 * JV-2026-00001 … JV-2026-000nn.
 *
 * @return list<string>
 */
function journalNumbers(int $from, int $to): array
{
    return array_map(fn (int $n) => sprintf('JV-2026-%05d', $n), range($from, $to));
}

function nextNumber(Tenant $tenant, string $type = 'journal_entry', string $series = '2026'): int
{
    return asCompany($tenant, fn () => DocumentSequence::query()->where('document_type', $type)->where('series', $series)->value('next_number'));
}

it('R-07 four processes taking five numbers each get 1 to 20 with no gap', function () {
    $tenant = companyWithSequences();

    $perProcess = probe($tenant, 4, 5, 50);

    expect($perProcess)->toHaveCount(4)
        ->and(array_map('count', $perProcess))->toBe([5, 5, 5, 5])
        ->and(sortedNumbers($perProcess))->toBe(journalNumbers(1, 20))
        ->and(nextNumber($tenant))->toBe(21);

    // books:check query 9 (rules section 5, added by PK-05) reads a number with exactly these expressions.
    $row = DB::selectOne(
        "SELECT LEFT(?, CHAR_LENGTH(?) - CHAR_LENGTH(SUBSTRING_INDEX(?, '-', -1)) - 1) = CONCAT(prefix, '-', series) AS matches,
                CAST(SUBSTRING_INDEX(?, '-', -1) AS UNSIGNED) AS n
         FROM document_sequences WHERE tenant_id = ? AND document_type = 'journal_entry' AND series = '2026'",
        ['JV-2026-00020', 'JV-2026-00020', 'JV-2026-00020', 'JV-2026-00020', $tenant->id],
    );
    expect((int) $row->matches)->toBe(1)->and((int) $row->n)->toBe(20);
})->group('books-unchecked'); // takes numbers with no document (books:check query 9; docs/tests.md section 6)

it('R-07 two posts at once get two numbers, no gap, no repeat', function () {
    $tenant = companyWithSequences();

    // Each holds the row lock 300 ms, so the second one waits for the first to commit: the wait
    // shows the two transactions really overlapped and the lock held the second back.
    $perProcess = probe($tenant, 2, 1, 300);
    $waits = array_column(array_merge(...$perProcess), 1);

    expect(sortedNumbers($perProcess))->toBe(journalNumbers(1, 2))
        ->and(max([0, ...$waits]))->toBeGreaterThanOrEqual(150)
        ->and(nextNumber($tenant))->toBe(3);
})->group('books-unchecked'); // takes numbers with no document (books:check query 9; docs/tests.md section 6)

it('R-07 a failed transaction gives its number back', function () {
    $tenant = companyWithSequences();
    $sequence = app(Sequence::class);

    asCompany($tenant, function () use ($sequence) {
        foreach (range(1, 4) as $_) {
            DB::transaction(fn () => $sequence->next('journal_entry', '2026'));
        }

        $taken = null;
        try {
            DB::transaction(function () use ($sequence, &$taken) {
                $taken = $sequence->next('journal_entry', '2026');
                throw new RuntimeException('the posting fails after taking its number');
            });
        } catch (RuntimeException) {
        }

        expect($taken)->toBe('JV-2026-00005')
            ->and(DB::transaction(fn () => $sequence->next('journal_entry', '2026')))->toBe('JV-2026-00005');
    });

    expect(nextNumber($tenant))->toBe(6);
})->group('books-unchecked'); // takes numbers with no document (books:check query 9; docs/tests.md section 6)

it('R-07 a new series starts at 1', function () {
    $tenant = companyWithSequences();

    asCompany($tenant, function () {
        // Series 2026 ended at next_number 38.
        DocumentSequence::query()->where('series', '2026')->get()->each(fn (DocumentSequence $s) => $s->forceFill(['next_number' => 38])->save());

        DB::transaction(fn () => app(DocumentSequences::class)->createForYear('2027'));

        $rows = DocumentSequence::query()->where('series', '2027')->orderBy('id')->get();
        expect($rows->map(fn (DocumentSequence $s) => [$s->document_type, $s->prefix, $s->next_number, $s->padding])->all())->toBe([
            ['journal_entry', 'JV', 1, 5],
            ['sales_invoice', 'SI', 1, 5],
            ['purchase_invoice', 'PI', 1, 5],
            ['sales_return', 'SR', 1, 5],
            ['purchase_return', 'PR', 1, 5],
            ['receipt_voucher', 'RV', 1, 5],
            ['payment_voucher', 'PV', 1, 5],
        ]);

        $sequence = app(Sequence::class);
        expect(DB::transaction(fn () => $sequence->next('journal_entry', '2027')))->toBe('JV-2027-00001')
            ->and(DB::transaction(fn () => $sequence->next('sales_invoice', '2027')))->toBe('SI-2027-00001')
            ->and(DB::transaction(fn () => $sequence->next('journal_entry', '2026')))->toBe('JV-2026-00038');
    });

    expect(nextNumber($tenant, 'journal_entry', '2027'))->toBe(2);
})->group('books-unchecked'); // takes numbers with no document (books:check query 9; docs/tests.md section 6)

it('R-07 next outside a transaction throws', function () {
    $tenant = companyWithSequences();

    expect(fn () => asCompany($tenant, fn () => app(Sequence::class)->next('journal_entry', '2026')))
        ->toThrow(LogicException::class, 'inside')
        ->and(nextNumber($tenant))->toBe(1)
        // A year's seven rows are made together or not at all.
        ->and(fn () => asCompany($tenant, fn () => app(DocumentSequences::class)->createForYear('2027')))
        ->toThrow(LogicException::class, 'inside')
        ->and(asCompany($tenant, fn () => DocumentSequence::query()->where('series', '2027')->count()))->toBe(0);
});
