<?php

namespace Tests\Feature\Trade\ReturnApprovalRace;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Books;
use Tests\Support\StarterPlan;

/*
| PK-07-P3-06, V-25 and decision 159 (8): two returns of one invoice approved at once, each in its own PHP process and
| MySQL connection (accounting:probe approve-invoice), never return more than was sold and never deadlock. The probe
| reads before it waits for the lock, so its snapshot is older than the other return's approval. This file truncates
| instead of using RefreshDatabase's transaction, and empties the tables again after each test.
*/

uses(DatabaseTruncation::class);

beforeEach(function () {
    Notification::fake();
    StarterPlan::restore(); // DatabaseTruncation emptied plans too (decision 96)
    Books::company();
});

afterEach(function () {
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

/** An approved sales invoice of 5 × 3.33 on 4101 and 3 × 10.00 on 4102. */
function sale(): Invoice
{
    return Books::invoices()->approve(Books::invoice('sales', Partner::factory()->customer()->create(),
        [Books::item('4101', '3.33', ['quantity' => '5']), Books::item('4102', '10.00', ['quantity' => '3'])]));
}

/**
 * Approves each draft in its own process, all started while this connection holds the original's row, then let go; the
 * first to get it keeps its transaction open 300 ms. One attempt each: a deadlock fails the probe instead of being retried.
 * Returns each probe's outcome, sorted.
 *
 * @return list<string>
 */
function together(Invoice $original, Invoice ...$drafts): array
{
    $tenant = (string) app(TenantContext::class)->id();
    $startAt = (int) (microtime(true) * 1000) + 3000; // milliseconds
    $database = DB::connection()->getDatabaseName();
    $pool = Process::pool(function (Pool $pool) use ($drafts, $tenant, $startAt, $database) {
        foreach ($drafts as $draft) {
            $pool->path(base_path())->timeout(60)->env(['DB_DATABASE' => $database])->command([PHP_BINARY, 'artisan', 'accounting:probe',
                'approve-invoice', $tenant, (string) $draft->id, "--start-at={$startAt}", '--hold=300', '--attempts=1']);
        }
    })->start();
    try {
        DB::transaction(function () use ($original, $startAt) {
            DB::table('invoices')->where('id', $original->id)->lockForUpdate()->first(['id']);
            usleep(max(0, $startAt + 1000 - (int) (microtime(true) * 1000)) * 1000);
        });
    } finally {
        $results = $pool->wait(); // never leave a probe running into the next test
    }

    $outcomes = [];
    foreach ($results as $result) {
        expect($result->successful())->toBeTrue($result->errorOutput().$result->output());
        // "<outcome> <milliseconds>": each waited for this connection, so none ran before the others began.
        $words = explode(' ', trim($result->output()));
        expect((int) array_pop($words))->toBeGreaterThan(400);
        $outcomes[] = implode(' ', $words);
    }
    sort($outcomes);

    return $outcomes;
}

it('V-25 two returns of one line approved at once never return more than was sold', function () {
    $sale = sale();
    [$one, $two] = [Books::returnOf($sale, [1 => '3']), Books::returnOf($sale, [1 => '3'])];

    expect(together($sale, $one, $two))->toBe(['approved SR-2026-00001', 'refused return_quantity_exceeded'])
        ->and($sale->refresh()->returned_total)->toBe('9.9900')
        ->and(JournalEntry::count())->toBe(2)
        ->and(Invoice::query()->where('type', 'sales_return')->pluck('status')->map(fn ($status) => $status->value)->sort()->values()->all())->toBe(['approved', 'draft'])
        ->and((int) DocumentSequence::query()->where('document_type', 'sales_return')->where('series', '2026')->value('next_number'))->toBe(2);
});

it('returns of one invoice approved at once each take what is left, with no deadlock', function () {
    $sale = sale();
    // The lines in opposite orders, and the last draft saved first; together they return everything.
    $drafts = [Books::returnOf($sale, [2 => '1', 1 => '2']), Books::returnOf($sale, [1 => '2', 2 => '1']), Books::returnOf($sale, [2 => '1', 1 => '1'])];

    expect(together($sale, ...array_reverse($drafts)))->toBe(['approved SR-2026-00001', 'approved SR-2026-00002', 'approved SR-2026-00003'])
        ->and($sale->refresh()->only(['total', 'returned_total']))->toBe(['total' => '46.6500', 'returned_total' => '46.6500'])
        ->and($sale->status->value)->toBe('cancelled')
        ->and(InvoiceItem::query()->whereNotNull('original_item_id')->selectRaw('SUM(quantity) AS q')->groupBy('original_item_id')->orderBy('original_item_id')->pluck('q')->all())
        ->toBe(['5.0000', '3.0000']);
});
