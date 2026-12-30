<?php

namespace Tests\Feature\Trade\InvoiceApprovalRace;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\Books;
use Tests\Support\StarterPlan;

/*
| PK-07-P3-04, V-24 and decision 146: two approvals of one draft at once make one entry and one number, and an
| approval a deadlock rolled back runs again whole; a party's account changed meanwhile is refused (decision 156 (9)). The race runs real PHP processes (accounting:probe
| approve-invoice) that must see committed rows, and a deadlock is retried only by an outermost transaction, so
| this file truncates instead of using RefreshDatabase's transaction, and empties the tables again after each test.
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

/** The next number of $type in 2026. */
function next(string $type): int
{
    return (int) DocumentSequence::query()->where('document_type', $type)->where('series', '2026')->value('next_number');
}

/** Another request's connection to the same database: what it writes is committed at once. */
function elsewhere(): Connection
{
    config(['database.connections.elsewhere' => config('database.connections.'.DB::getDefaultConnection())]);

    return DB::connection('elsewhere');
}

it('V-24 two approvals of one draft at once make one', function () {
    $draft = Books::invoice('sales', Partner::factory()->customer()->create(), [Books::item('4101', '100.00')]);
    $tenant = (string) app(TenantContext::class)->id();

    // This connection holds the draft's row until both probes wait for it, then lets them go; the winner keeps its
    // transaction open 300 ms more, so the other reads the row only after it is approved.
    $startAt = (int) (microtime(true) * 1000) + 3000; // milliseconds
    $database = DB::connection()->getDatabaseName();
    $pool = Process::pool(function (Pool $pool) use ($draft, $tenant, $startAt, $database) {
        foreach ([1, 2] as $_) {
            $pool->path(base_path())->timeout(60)->env(['DB_DATABASE' => $database])->command([PHP_BINARY, 'artisan', 'accounting:probe',
                'approve-invoice', $tenant, (string) $draft->id, "--start-at={$startAt}", '--hold=300']);
        }
    })->start();
    try {
        DB::transaction(function () use ($draft, $startAt) {
            DB::table('invoices')->where('id', $draft->id)->lockForUpdate()->first(['id']);
            usleep(max(0, $startAt + 1000 - (int) (microtime(true) * 1000)) * 1000);
        });
    } finally {
        $results = $pool->wait(); // never leave a probe running into the next test
    }

    $outcomes = [];
    foreach ($results as $result) {
        expect($result->successful())->toBeTrue($result->errorOutput().$result->output());
        // "<outcome> <milliseconds>": both waited for this connection, so neither ran before the other began.
        $words = explode(' ', trim($result->output()));
        expect((int) array_pop($words))->toBeGreaterThan(400);
        $outcomes[] = implode(' ', $words);
    }
    sort($outcomes);
    expect($outcomes)->toBe(['approved SI-2026-00001', 'refused document_not_draft'])
        ->and(JournalEntry::count())->toBe(1)
        ->and(JournalLine::count())->toBe(2)
        ->and(AuditLog::query()->where('event', 'approved')->count())->toBe(1)
        ->and([next('sales_invoice'), next('journal_entry')])->toBe([2, 2])
        ->and($draft->refresh()->journal_entry_id)->toBe(JournalEntry::query()->value('id'));
});

it('an approval a deadlock rolled back runs again and takes the same numbers', function () {
    $draft = Books::invoice('sales', Partner::factory()->customer()->create(), [Books::item('4101', '100.00')]);
    // MySQL's message, once, while the entry's first line is written: the invoice's number is taken and its entry begun.
    $attempts = 0;
    Event::listen('eloquent.created: '.JournalLine::class, function (JournalLine $line) use (&$attempts) {
        if ($line->line_no === 1 && ++$attempts === 1) {
            throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    $approved = Books::invoices()->approve($draft);

    expect($attempts)->toBe(2)
        ->and($approved->number)->toBe('SI-2026-00001')
        ->and($approved->journalEntry?->number)->toBe('JV-2026-00001')
        ->and([JournalEntry::count(), JournalLine::count(), next('sales_invoice'), next('journal_entry')])->toBe([1, 2, 2, 2])
        ->and(AuditLog::query()->where('event', 'approved')->count())->toBe(1)
        ->and($draft->status)->toBe(InvoiceStatus::Draft) // each attempt reads the draft again; the one passed in is never written
        ->and(Invoice::query()->findOrFail($draft->id)->status)->toBe(InvoiceStatus::Approved)
        ->and(JournalWriteGuard::isOpen())->toBeFalse();
});

it('a retried approval reads again what another request changed since the first attempt', function () {
    $draft = Books::invoice('purchase', Partner::factory()->supplier()->create(), [Books::item('1107', '100.00')]);
    $other = Partner::factory()->supplier()->create();
    $attempts = 0;
    Event::listen('eloquent.created: '.JournalLine::class, function () use (&$attempts, $other) {
        if (++$attempts === 1) {
            // Another request makes 1107 a supplier's control account and commits; then this attempt is rolled back.
            elsewhere()->table('partners')->where('id', $other->id)->update(['payable_account_id' => Books::acc('1107')->id]);
            throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    Books::refused(fn () => Books::invoices()->approve($draft), 'validation_failed', 'items.0.account_id');
    expect($attempts)->toBe(1)->and([next('purchase_invoice'), next('journal_entry')])->toBe([1, 1]);
});

it('V-15 a party moved to another control account during its approval is refused', function () {
    $supplier = Partner::factory()->supplier()->create();
    $draft = Books::invoice('purchase', $supplier, [Books::item('5101', '100.00')]);
    // The entry's first line is the item's: the party has no booked line yet, so PartnerService would let its account change (V-17).
    $moved = false;
    Event::listen('eloquent.created: '.JournalLine::class, function () use (&$moved, $supplier) {
        if (! $moved) {
            $moved = elsewhere()->table('partners')->where('id', $supplier->id)->update(['payable_account_id' => Books::acc('2105')->id]) === 1;
        }
    });

    Books::refused(fn () => Books::invoices()->approve($draft), 'partner_account_mismatch', 'partner_id');
    expect($moved)->toBeTrue()->and([next('purchase_invoice'), next('journal_entry')])->toBe([1, 1]);

    // Approved again it is booked on the party's new account.
    $approved = Books::invoices()->approve($draft);
    expect(JournalLine::query()->where('journal_entry_id', $approved->journal_entry_id)->where('partner_id', $supplier->id)->sole()->account_id)
        ->toBe(Books::acc('2105')->id);
});
