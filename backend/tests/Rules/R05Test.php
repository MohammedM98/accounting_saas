<?php

namespace Tests\Rules\R05;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;

/*
| R-05: a booked line is on a final, active account of the entry's company (docs/rules.md). PK-05-P3-03
| starts the file with the service's cases (PostingService::post and postNew); PK-05-P6-03 adds the
| API, the draft save, a document's postNew, the raw insert and an account made a group after the draft.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());

afterEach(fn () => app(TenantContext::class)->clear());

it('R-05 refuses a group account, a switched-off account and another company\'s account at posting', function () {
    $other = Books::company('owner@other.test');
    $foreign = Account::query()->where('code', '5206')->value('id');
    app(TenantContext::class)->clear();
    Books::company();
    expect(Account::query()->whereKey($foreign)->exists())->toBeFalse()
        ->and(User::query()->whereKey($other->id)->exists())->toBeFalse();

    $draft = Books::draft([Books::line('5206', '100.00'), Books::line('1101', '0', '100.00')]);
    Books::acc('5206')->forceFill(['is_active' => false])->save();
    Books::refused(fn () => Books::posting()->post($draft), 'account_inactive', 'lines.0.account_id');

    $lines = fn (array $first) => [$first, Books::line('3101', '0', '100.00')];
    Books::refused(fn () => Books::posting()->postNew(new EntryData(JournalEntryType::Opening, '2026-03-10', 'أرصدة',
        $lines(Books::line('11', '100.00')))), 'account_not_postable', 'lines.0.account_id');
    Books::refused(fn () => Books::posting()->postNew(new EntryData(JournalEntryType::Opening, '2026-03-10', 'أرصدة',
        $lines([...Books::line('1101', '100.00'), 'account_id' => $foreign]))), 'account_not_postable', 'lines.0.account_id');
});

/**
 * $method $uri as the signed-in owner, checked to write no journal row; the company context set again after the request.
 *
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function api(string $method, string $uri, array $body = []): TestResponse
{
    /** @var User $owner */
    $owner = Auth::user();
    [$entries, $lines] = [JournalEntry::count(), JournalLine::count()];
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test
    $response = actingAs($owner, 'web')->json($method, $uri, $body);
    app(TenantContext::class)->set((int) $owner->tenant_id);
    Auth::setUser($owner);
    expect([JournalEntry::count(), JournalLine::count()])->toBe([$entries, $lines])->and(JournalWriteGuard::isOpen())->toBeFalse();

    return $response;
}

/**
 * A 422 with $code and an error on lines.0.account_id.
 *
 * @param  TestResponse<Response>  $response
 */
function refusedLine(TestResponse $response, string $code): void
{
    $response->assertStatus(422)->assertJsonPath('code', $code);
    expect($response->json('errors'))->toHaveKey('lines.0.account_id');
}

it('R-05 refuses a group, a switched-off and another company\'s account at every door', function () {
    Books::company('owner@other.test');
    $foreign = Account::query()->where('code', '5206')->value('id');
    app(TenantContext::class)->clear();
    Books::company();
    expect(Account::query()->whereKey($foreign)->exists())->toBeFalse();
    Books::acc('5205')->forceFill(['is_active' => false])->save();
    $accounts = [['account_not_postable', Books::acc('52')->id], ['account_inactive', Books::acc('5205')->id]];
    $lines = fn (int $account) => [[...Books::line('5206', '100.00'), 'account_id' => $account], Books::line('1101', '0', '100.00')];

    // The API: the draft save, new and edited; another company's id is refused by the company-scoped exists.
    $draft = Books::draft($lines(Books::acc('5206')->id));
    foreach ([...$accounts, ['validation_failed', $foreign]] as [$code, $account]) {
        refusedLine(api('POST', '/api/v1/journal-entries', [...Books::head(), 'lines' => $lines($account)]), $code);
        refusedLine(api('PUT', "/api/v1/journal-entries/{$draft->id}", [...Books::head(), 'lines' => $lines($account)]), $code);
    }

    // The service: the draft save, postNew of a document and the opening entry; another company's id is no row (account_not_postable).
    foreach ([...$accounts, ['account_not_postable', $foreign]] as [$code, $account]) {
        Books::refused(fn () => Books::draft($lines($account)), $code, 'lines.0.account_id');
        foreach ([JournalEntryType::SalesInvoice, JournalEntryType::Opening] as $type) {
            Books::refused(fn () => Books::posting()->postNew(new EntryData($type, '2026-03-10', 'قيد', $lines($account))), $code, 'lines.0.account_id');
        }
    }

    // A raw insert of another company's account into the draft: refused by the composite foreign key (tenant_id, account_id).
    $row = DB::table('journal_lines')->where('journal_entry_id', $draft->id)->where('line_no', 1)->first();
    expect(fn () => DB::table('journal_lines')->insert([...(array) $row, 'id' => null, 'line_no' => 3, 'account_id' => $foreign]))
        ->toThrow(QueryException::class, 'journal_lines_tenant_id_account_id_foreign');
    expect($draft->lines()->count())->toBe(2);
});

it('R-05 refuses an account that became a group after the draft', function () {
    Books::company();
    $draft = Books::draft([Books::line('5206', '100.00'), Books::line('1101', '0', '100.00')]);
    Books::acc('5206')->forceFill(['is_group' => true])->save();

    refusedLine(api('POST', "/api/v1/journal-entries/{$draft->id}/post"), 'account_not_postable');
    Books::refused(fn () => Books::posting()->post($draft), 'account_not_postable', 'lines.0.account_id');
    expect($draft->refresh()->status)->toBe(JournalEntryStatus::Draft)->and($draft->period_id)->toBeNull();
});
