<?php

namespace Tests\Feature\Accounting\CashBoxRace;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Period;
use App\Modules\Trade\Models\CashAccount;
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
| PK-06-P3-07, decision 144 (6): the cash-box check of V-29 reads the box's booked lines with a locking
| read while it holds the period, and a post of another draft on that box in that period holds its
| draft and waits for the period (decision 94), so the two can deadlock. MySQL then rolls one back,
| and PostingService runs it again: both posts land, neither answers 500. The race runs real PHP
| processes (accounting:probe) that must see committed rows, so this file truncates instead of using
| RefreshDatabase's transaction, and empties the tables again after each test. The race of two credits
| that cannot both fit is PK-06-P6-02's.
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

it('two posts on one cash box in one month at once both land', function () {
    $ils = Books::cur('ILS')->id;
    Books::acc('1101')->forceFill(['currency_id' => $ils])->save();
    CashAccount::create(['type' => 'cash', 'name' => 'الصندوق الرئيسي', 'account_id' => Books::acc('1101')->id, 'currency_id' => $ils]);
    Books::posting()->post(Books::draft([Books::line('1101', '500.00'), Books::line('3101', '0', '500.00')]));
    // Two drafts paying 100.00 each out of the box in March: each post's check reads the other's draft lines.
    $drafts = [Books::draft([Books::line('3101', '100.00'), Books::line('1101', '0', '100.00')], ['entry_date' => '2026-03-12']),
        Books::draft([Books::line('3101', '100.00'), Books::line('1101', '0', '100.00')], ['entry_date' => '2026-03-13'])];
    $tenant = (string) app(TenantContext::class)->id();
    $march = Period::query()->where('number', 3)->value('id');

    // This connection holds March FOR UPDATE until both probes hold their drafts and wait for it, then lets them go.
    $startAt = (int) (microtime(true) * 1000) + 3000; // milliseconds
    $database = DB::connection()->getDatabaseName();
    $pool = Process::pool(function (Pool $pool) use ($drafts, $tenant, $startAt, $database) {
        foreach ($drafts as $draft) {
            $pool->path(base_path())->timeout(60)->env(['DB_DATABASE' => $database])
                ->command([PHP_BINARY, 'artisan', 'accounting:probe', 'post', $tenant, (string) $draft->id, "--start-at={$startAt}"]);
        }
    })->start();
    try {
        DB::transaction(function () use ($march, $startAt) {
            DB::table('periods')->where('id', $march)->lockForUpdate()->first(['id']);
            usleep(max(0, $startAt + 1000 - (int) (microtime(true) * 1000)) * 1000);
        });
    } finally {
        $results = $pool->wait(); // never leave a probe running into the next test
    }

    foreach ($results as $result) {
        expect($result->successful())->toBeTrue($result->errorOutput().$result->output())
            ->and($result->output())->toStartWith('posted JV-2026-');
    }
    expect(JournalEntry::query()->where('status', JournalEntryStatus::Posted)->count())->toBe(3);
});
