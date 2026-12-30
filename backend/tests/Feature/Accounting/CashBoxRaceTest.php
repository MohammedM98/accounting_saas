<?php

namespace Tests\Feature\Accounting\CashBoxRace;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Posting\Checks\CashBoxNotNegative;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\UserService;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Services\CashAccountService;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\Books;
use Tests\Support\Probe;
use Tests\Support\StarterPlan;

/*
| The races of V-29's cash box, each side a real PHP process (accounting:probe). PK-06-P3-07, decision 144 (6):
| the check reads the box's booked lines with a locking read while it holds the period, and a post of another
| draft on that box in that period holds its draft and waits for the period (decision 94), so the two can
| deadlock. MySQL then rolls one back, and PostingService runs it again: neither answers 500. PK-06-P6-02: two
| credits that cannot both fit, and a cash box created or deleted beside a post on its ledger (R-12, V-29).
| The probes must see committed rows, so this file truncates instead of using RefreshDatabase's transaction,
| and empties the tables again after each test.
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

/**
 * SaveCashAccountRequest's fields of a cash box on $ledger in ILS, the ledger limited to ILS.
 *
 * @return array{type: string, name: string, account_id: int, currency_id: int|null}
 */
function box(string $ledger = '1101'): array
{
    $account = Books::acc($ledger);
    $account->forceFill(['currency_id' => Books::cur('ILS')->id])->save();

    return ['type' => 'cash', 'name' => 'الصندوق الرئيسي', 'account_id' => $account->id, 'currency_id' => $account->currency_id];
}

/** A draft of $amount into (debit) or out of (credit) $ledger against 3101, dated $date. */
function move(string $amount, bool $in, string $date, string $ledger = '1101'): JournalEntry
{
    return Books::draft($in ? [Books::line($ledger, $amount), Books::line('3101', '0', $amount)]
        : [Books::line('3101', $amount), Books::line($ledger, '0', $amount)], ['entry_date' => $date]);
}

/**
 * Runs accounting:probe once per command, each in its own process, all started while this connection holds the row
 * of $held (the cash box unless said), then let go: each has passed its own checks before that row and waits for it, or for
 * the other. The first to end keeps its transaction open 300 ms. Returns each outcome, sorted.
 *
 * @param  list<list<string>>  $commands  the action, then its arguments
 * @param  Builder<covariant Model>|null  $held
 * @return list<string>
 */
function together(array $commands, ?Builder $held = null): array
{
    $held ??= CashAccount::query();
    $tenant = (string) app(TenantContext::class)->id();
    $startAt = (int) (microtime(true) * 1000) + 4000; // milliseconds
    $database = DB::connection()->getDatabaseName();
    $pool = Process::pool(function (Pool $pool) use ($commands, $tenant, $startAt, $database) {
        foreach ($commands as $command) {
            $pool->path(base_path())->timeout(60)->env(['DB_DATABASE' => $database])->command([PHP_BINARY, 'artisan',
                'accounting:probe', $command[0], $tenant, ...array_slice($command, 1), '--hold=300', "--start-at={$startAt}"]);
        }
    })->start();
    try {
        DB::transaction(function () use ($held, $startAt) {
            $held->lockForUpdate()->sole();
            usleep(max(0, $startAt + 1000 - (int) (microtime(true) * 1000)) * 1000);
        });
    } finally {
        $results = $pool->wait(); // never leave a probe running into the next test
    }

    $outcomes = [];
    foreach ($results as $result) {
        expect($result->successful())->toBeTrue($result->errorOutput().$result->output());
        // "<outcome> <milliseconds>": each waited for this connection, so none ran before the other began.
        $words = explode(' ', trim($result->output()));
        expect((int) array_pop($words))->toBeGreaterThan(400);
        $outcomes[] = implode(' ', $words);
    }
    sort($outcomes);

    return $outcomes;
}

it('two posts on one cash box in one month at once both land', function () {
    CashAccount::create(box());
    Books::posting()->post(move('500.00', true, '2026-03-10'));
    // Two drafts paying 100.00 each out of the box in March: each post's check reads the other's draft lines. Both hold their draft and wait for March.
    $drafts = [move('100.00', false, '2026-03-12'), move('100.00', false, '2026-03-13')];

    expect(together(array_map(fn (JournalEntry $draft) => ['post', (string) $draft->id], $drafts), Period::query()->where('number', 3)))
        ->toBe(['posted JV-2026-00002', 'posted JV-2026-00003'])
        ->and(JournalEntry::query()->where('status', JournalEntryStatus::Posted)->count())->toBe(3);
});

it('two credits of 300 from a box of 500 at once: one is refused', function (string $second) {
    $box = CashAccount::create(box());
    Books::posting()->post(move('500.00', true, '2026-03-10'));
    $drafts = [move('300.00', false, '2026-03-12'), move('300.00', false, $second)];

    expect(together(array_map(fn (JournalEntry $draft) => ['post', (string) $draft->id], $drafts)))
        ->toBe(['posted JV-2026-00002', 'refused cash_box_negative'])
        ->and(CashBoxNotNegative::lowestDay($box->account_id, '2026-04-30'))->toBe('200.0000')
        ->and(JournalEntry::query()->where('status', JournalEntryStatus::Draft)->sole()->number)->toBeNull();
    assertBooksClean(); // query 7 among them
})->with(['in one month, where the period orders them' => '2026-03-13', 'in two months, where only the box does' => '2026-04-13']);

it('two reversals that each take 300 out of a box of 500 at once: one is refused', function () {
    $box = CashAccount::create(box());
    [$one, $two] = [Books::posting()->post(move('300.00', true, '2026-03-10')), Books::posting()->post(move('300.00', true, '2026-03-11'))];
    Books::posting()->post(move('100.00', false, '2026-03-12'));

    expect(together([['reverse', (string) $one->id, '2026-03-15'], ['reverse', (string) $two->id, '2026-04-15']]))
        ->toBe(['refused cash_box_negative', 'reversed JV-2026-00004'])
        ->and(CashBoxNotNegative::lowestDay($box->account_id, '2026-04-30'))->toBe('200.0000')
        ->and(JournalEntry::query()->where('status', JournalEntryStatus::Reversed)->count())->toBe(1);
    assertBooksClean();
});

it('a cash box created beside a post that takes its ledger below zero: the second is refused', function () {
    [$first, $second] = [box('1101'), box('1107')];
    $draft = move('100.00', false, '2026-03-12', '1101');
    $later = move('100.00', false, '2026-03-12', '1107');
    Books::crowd($later);

    // The post first, kept open 1,500 ms: the creation waits for it, then reads its line.
    [$posted, $waited] = Probe::beside('post', [(string) $draft->id],
        fn () => Books::refused(fn () => app(CashAccountService::class)->create($first), 'cash_box_negative', status: 409));
    expect($posted)->toBe('posted JV-2026-00001')->and($waited)->toBeGreaterThan(200)->and(CashAccount::count())->toBe(0);

    // The creation first, kept open 1,500 ms: the post waits for it, then finds the box.
    [$created, $waited] = Probe::beside('create-cash-box', ['1107'],
        fn () => Books::refused(fn () => Books::posting()->post($later), 'cash_box_negative', status: 409));
    expect($created)->toStartWith('created ')->and($waited)->toBeGreaterThan(200)->and(CashAccount::sole()->account_id)->toBe($second['account_id']);
});

it('V-19 two cash boxes on one ledger at once: the second is refused with cash_ledger_taken', function () {
    $second = ['name' => 'صندوق ثان'] + box();

    [$created, $waited] = Probe::beside('create-cash-box', ['1101'],
        fn () => Books::refused(fn () => app(CashAccountService::class)->create($second), 'cash_ledger_taken', 'account_id'));
    expect($created)->toStartWith('created ')->and($waited)->toBeGreaterThan(200)->and(CashAccount::count())->toBe(1);
});

it('a document posted while a cash box is created on its ledger finds the box', function () {
    box('1101');

    [$created, $waited] = Probe::beside('create-cash-box', ['1101'], fn () => Books::refused(fn () => Books::posting()->postNew(
        new EntryData(JournalEntryType::Opening, '2026-03-12', 'أرصدة افتتاحية', [Books::line('3101', '100.00'), Books::line('1101', '0', '100.00')])),
        'cash_box_negative', status: 409));
    expect($created)->toStartWith('created ')->and($waited)->toBeGreaterThan(200)->and(JournalEntry::count())->toBe(0);
});

it('a purchase return approved while a cash box is created on its item\'s account finds the box', function () {
    box('1107');
    $purchase = Books::invoices()->approve(Books::invoice('purchase', Partner::factory()->supplier()->create(), [Books::item('1107', '100.00')]));
    Books::posting()->post(move('60.00', false, '2026-03-12', '1107')); // 40.00 left: the return of 100.00 would take it below zero
    $return = Books::returnOf($purchase, [1 => '1']);

    // An approval reads the cash accounts before it books, in one transaction of its own around PostingService's.
    [$created, $waited] = Probe::beside('create-cash-box', ['1107'],
        fn () => Books::refused(fn () => Books::invoices()->approve($return), 'validation_failed', 'items.0.account_id'));
    expect($created)->toStartWith('created ')->and($waited)->toBeGreaterThan(200)->and($return->refresh()->status->value)->toBe('draft');
});

it('a cash box deleted beside a post on its ledger waits for it and answers has_history', function () {
    $box = CashAccount::create(box());
    $draft = move('100.00', true, '2026-03-12');
    Books::crowd($draft);

    [$posted, $waited] = Probe::beside('post', [(string) $draft->id],
        fn () => Books::refused(fn () => app(CashAccountService::class)->delete($box), 'has_history', status: 409));
    expect($posted)->toBe('posted JV-2026-00001')->and($waited)->toBeGreaterThan(200)->and(CashAccount::sole()->id)->toBe($box->id);
});

it('a bank made a cash box while a payment out of it is under way: the payment lands and the change is refused', function () {
    $bank = CashAccount::create(['type' => 'bank'] + box()); // unused, and a bank may go below zero
    $draft = move('100.00', false, '2026-03-12');

    // A period lock holds the year from about 200 ms before the payment starts to 1,500 ms after: the payment holds its draft
    // and waits for the year, the change starts, then the payment goes on to the bank's ledger. A change that held the
    // ledger while it waited for the draft would deadlock with it.
    $lock = Process::path(base_path())->timeout(60)->env(['DB_DATABASE' => DB::connection()->getDatabaseName()])->start([PHP_BINARY, 'artisan',
        'accounting:probe', 'lock', (string) $bank->tenant_id, '2026', '1', '--hold=1700', '--start-at='.((int) (microtime(true) * 1000) + 4800)]);
    try {
        [$posted, $waited] = Probe::beside('post', [(string) $draft->id],
            fn () => Books::refused(fn () => app(CashAccountService::class)->update($bank, box()), 'validation_failed', 'type'));
    } finally {
        $locked = $lock->wait();
    }
    expect($locked->output())->toStartWith('locked 1 ')->and($posted)->toBe('posted JV-2026-00001')->and($waited)->toBeGreaterThan(200)
        ->and(CashAccount::sole()->type->value)->toBe('bank');
});

it('a user\'s password change beside a cash box\'s save lands, and the box waits for it', function () {
    box('1101');
    $user = User::factory()->role('viewer')->create();
    $startAt = (int) (microtime(true) * 1000) + 4000; // milliseconds
    $until = fn (int $at) => usleep(max(0, $at - (int) (microtime(true) * 1000)) * 1000);
    $box = Process::path(base_path())->timeout(60)->env(['DB_DATABASE' => DB::connection()->getDatabaseName()])->start([PHP_BINARY, 'artisan',
        'accounting:probe', 'create-cash-box', (string) $user->tenant_id, '1101', "--start-at={$startAt}"]);
    try {
        // The change locks the users 500 ms before the save starts and writes its audit row, which needs the company row, 700 ms
        // after. The save's own audit row needs its user: a change that had not taken the company row first would deadlock with it.
        Event::listen('eloquent.updating: '.User::class, fn () => $until($startAt + 700));
        $until($startAt - 500);
        app(UserService::class)->update($user, ['password' => 'Layla-Pass-2027']);
    } finally {
        $created = $box->wait();
    }
    expect(Hash::check('Layla-Pass-2027', (string) $user->fresh()?->password))->toBeTrue()
        ->and($created->output())->toMatch('/^created \d+ (\d{4,}|[4-9]\d\d)$/'); // it waited 400 ms or more
});

it('a cash account\'s save a deadlock rolled back runs again', function () {
    // A write that holds a row the save needs, and then needs the company row for its audit row, can meet it (decision 162 (4)).
    $attempts = 0;
    Event::listen('eloquent.created: '.CashAccount::class, function () use (&$attempts) {
        if (++$attempts === 1) {
            throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    app(CashAccountService::class)->create(box());
    expect($attempts)->toBe(2)->and(CashAccount::count())->toBe(1);
});
