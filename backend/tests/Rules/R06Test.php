<?php

namespace Tests\Rules\R06;

use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Services\ExchangeRateService;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use LogicException;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/*
| R-06: a line keeps its currency, rate and base amount, never recalculated after posting
| (docs/rules.md). PK-05-P3-03 starts the file with the service's case; PK-05-P6-01 adds a deleted
| rate, the API, the model, the builder, a reversal, books:check and the balances.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
});

afterEach(fn () => app(TenantContext::class)->clear());

/** The entry of 100 USD at 3.70 against 370 ILS, dated 10/03/2026, with the rate of that day stored at 3.70. */
function usdEntry(): JournalEntry
{
    /** @var User $owner */
    $owner = Auth::user();
    app(ExchangeRateService::class)->create(['currency_id' => Books::cur('USD')->id, 'rate_date' => '2026-03-10', 'rate' => '3.70'], $owner);

    return Books::posting()->post(Books::draft([Books::usd('1111', '100.00', '0', '3.70'), Books::line('3101', '0', '370.00')]));
}

/**
 * The USD line's currency, rate, amount and base amounts, read from the database.
 *
 * @return array{int, string, string, string, string}
 */
function usdLine(JournalEntry $entry): array
{
    $line = $entry->lines()->where('line_no', 1)->firstOrFail();

    return [$line->currency_id, $line->exchange_rate, $line->debit, $line->base_debit, $line->base_credit];
}

/**
 * Runs $call as the signed-in owner through the API, then sets the company context and the user again.
 *
 * @template T
 *
 * @param  callable(User): T  $call
 * @return T
 */
function asOwner(callable $call): mixed
{
    /** @var User $owner */
    $owner = Auth::user();
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test
    actingAs($owner, 'web');
    $result = $call($owner);
    app(TenantContext::class)->set((int) $owner->tenant_id);
    Auth::setUser($owner);

    return $result;
}

/**
 * The balance and side of every final account through GET /api/v1/accounts?include=balance.
 *
 * @return array<int|string, array{string, string|null}>
 */
function balances(): array
{
    $rows = (array) asOwner(fn () => getJson('/api/v1/accounts?filter[postable]=1&include=balance&balance_date=2026-12-31&per_page=100')
        ->assertOk()->json('data'));

    return array_combine(array_column($rows, 'code'), array_map(fn (array $row) => [$row['balance'], $row['balance_side']], $rows));
}

it('R-06 a posted line keeps 3.70 when the rate changes, is added or deleted', function () {
    /** @var User $owner */
    $owner = Auth::user();
    $entry = usdEntry();
    $kept = [Books::cur('USD')->id, '3.70000000', '100.0000', '370.0000', '0.0000'];
    expect(usdLine($entry))->toBe($kept);
    $before = balances();
    expect($before['1111'])->toBe(['370.0000', 'debit'])->and($before['3101'])->toBe(['370.0000', 'credit']);

    // Edited and added through the API, then each deleted through the API and the service.
    $rate = ExchangeRate::query()->firstOrFail();
    asOwner(fn () => putJson("/api/v1/exchange-rates/{$rate->id}", ['rate_date' => '2026-03-10', 'rate' => '3.80'])->assertOk());
    $added = asOwner(fn () => postJson('/api/v1/exchange-rates',
        ['currency_id' => Books::cur('USD')->id, 'rate_date' => '2026-03-11', 'rate' => '3.90'])->assertCreated()->json('data.id'));
    expect(usdLine($entry))->toBe($kept)->and(balances())->toBe($before);

    asOwner(fn () => deleteJson("/api/v1/exchange-rates/{$rate->id}")->assertOk());
    app(ExchangeRateService::class)->delete(ExchangeRate::query()->whereKey($added)->firstOrFail());
    expect(ExchangeRate::count())->toBe(0)
        ->and(usdLine($entry))->toBe($kept)
        ->and($entry->refresh()->total_debit)->toBe('370.0000')
        ->and(balances())->toBe($before);
    assertBooksClean();

    // A reversal at a new day's rate copies 3.70 and 370 with the sides swapped, and leaves the original as it was.
    app(ExchangeRateService::class)->create(['currency_id' => Books::cur('USD')->id, 'rate_date' => '2026-03-20', 'rate' => '4.10'], $owner);
    $reversal = Books::posting()->reverse($entry, '2026-03-20', 'عكس');
    $copy = $reversal->lines()->where('account_id', Books::acc('1111')->id)->firstOrFail();
    expect([$copy->exchange_rate, $copy->credit, $copy->base_debit, $copy->base_credit])->toBe(['3.70000000', '100.0000', '0.0000', '370.0000'])
        ->and(usdLine($entry))->toBe($kept)
        ->and(balances()['1111'])->toBe(['0.0000', null]);
    assertBooksClean();
});

it('R-06 the model and the builder cannot change a posted line\'s rate or base amount', function () {
    $entry = usdEntry();
    $kept = usdLine($entry);
    $before = balances();
    $line = fn (): JournalLine => $entry->lines()->where('line_no', 1)->firstOrFail();
    $changes = [['exchange_rate' => '3.90'], ['base_debit' => '390.0000'], ['currency_id' => Books::cur('ILS')->id], ['debit' => '105.0000']];

    foreach ($changes as $change) {
        // The model, outside the guard (R-10) and inside it (R-02's draft check).
        expect(fn () => $line()->forceFill($change)->save())->toThrow(LogicException::class, 'is written only through PostingService (R-10)');
        Books::refused(fn () => JournalWriteGuard::run(fn () => $line()->forceFill($change)->save()), 'entry_not_draft', status: 409);
        // The builder, outside and inside the guard.
        expect(fn () => JournalLine::query()->whereKey($line()->id)->update($change))->toThrow(LogicException::class, 'update is not allowed on the journal')
            ->and(fn () => JournalWriteGuard::run(fn () => JournalLine::query()->whereKey($line()->id)->update($change)))
            ->toThrow(LogicException::class, 'update is not allowed on the journal');
    }
    // Quiet writes skip the events and meet the builder.
    expect(fn () => JournalWriteGuard::run(fn () => $line()->forceFill(['exchange_rate' => '3.90'])->saveQuietly()))->toThrow(LogicException::class, 'is written only through its checked save()')
        ->and(fn () => JournalWriteGuard::run(fn () => JournalLine::query()->whereKey($line()->id)->increment('base_debit', 20)))->toThrow(LogicException::class, 'increment is not allowed on the journal');

    expect(usdLine($entry))->toBe($kept)->and(balances())->toBe($before)->and(JournalWriteGuard::isOpen())->toBeFalse();
    // books:check runs after the test too (tests/Pest.php).
});
