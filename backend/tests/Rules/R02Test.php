<?php

namespace Tests\Rules\R02;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;

/*
| R-02: a posted entry is never edited or deleted; it is reversed by a new entry (docs/rules.md).
| PK-05-P3-04 starts the file with the service's case of 'a reversal leaves the original byte for
| byte' (PostingService::reverse); PK-05-P6-02 completes it with the API, the model, the builder and the cascade.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
});

afterEach(fn () => app(TenantContext::class)->clear());

/** A posted entry of 100 ILS from 1101 to 3101, dated 10/03/2026. */
function posted(): JournalEntry
{
    return Books::posting()->post(Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]));
}

/** A hash of the entry's head and lines, as the database holds them: every column, every row. */
function rows(JournalEntry $entry): string
{
    return md5(json_encode([
        DB::table('journal_entries')->where('id', $entry->id)->get(),
        DB::table('journal_lines')->where('journal_entry_id', $entry->id)->orderBy('line_no')->get(),
    ], JSON_THROW_ON_ERROR));
}

it('R-02 refuses PUT and DELETE of a posted entry', function () {
    /** @var User $owner */
    $owner = Auth::user();
    $entry = posted();
    $before = rows($entry);
    $body = ['entry_date' => '2026-03-11', 'description' => 'تعديل', 'lines' => [
        ['account_id' => Books::acc('1101')->id, 'currency_id' => Books::cur('ILS')->id, 'debit' => '200.00', 'credit' => '0'],
        ['account_id' => Books::acc('3101')->id, 'currency_id' => Books::cur('ILS')->id, 'debit' => '0', 'credit' => '200.00'],
    ]];

    Auth::forgetGuards();
    actingAs($owner, 'web')->putJson("/api/v1/journal-entries/{$entry->id}", $body)
        ->assertStatus(409)->assertJsonPath('code', 'entry_not_draft');
    actingAs($owner, 'web')->deleteJson("/api/v1/journal-entries/{$entry->id}")
        ->assertStatus(409)->assertJsonPath('code', 'entry_not_draft');

    expect(rows($entry))->toBe($before)
        ->and(JournalEntry::count())->toBe(1)
        ->and(JournalWriteGuard::isOpen())->toBeFalse();
});

it('R-02 the model refuses every change of a posted entry and line', function () {
    $entry = posted();
    $draft = Books::draft([Books::line('1101', '5.00')]);
    $before = rows($entry);
    $head = fn (): JournalEntry => JournalEntry::query()->findOrFail($entry->id);
    $line = fn (): JournalLine => JournalLine::query()->where('journal_entry_id', $entry->id)->where('line_no', 1)->firstOrFail();

    /** @var array<string, callable(): mixed> $writes */
    $writes = [
        'entry save()' => fn () => $head()->forceFill(['description' => 'تعديل'])->save(),
        'entry update()' => fn () => $head()->update(['entry_date' => '2026-03-11']),
        'entry delete()' => fn () => $head()->delete(),
        'entry forceDelete()' => fn () => $head()->forceDelete(),
        'entry reversed without its reversal' => fn () => $head()->forceFill(['status' => JournalEntryStatus::Reversed])->save(),
        'entry reversed with another column' => fn () => $head()->forceFill(['status' => JournalEntryStatus::Reversed,
            'reversed_by_id' => $draft->id, 'description' => 'تعديل'])->save(),
        'line save()' => fn () => $line()->forceFill(['debit' => '200.0000'])->save(),
        'line update()' => fn () => $line()->update(['description' => 'تعديل']),
        'line delete()' => fn () => $line()->delete(),
        'line forceDelete()' => fn () => $line()->forceDelete(),
        'line moved to a draft' => fn () => $line()->forceFill(['journal_entry_id' => $draft->id])->save(),
        'line added' => fn () => $entry->lines()->create(['line_no' => 3, 'account_id' => Books::acc('1101')->id,
            'currency_id' => Books::cur('ILS')->id, 'debit' => '1.0000']),
        'draft line moved in' => fn () => $draft->lines()->firstOrFail()->forceFill(['journal_entry_id' => $entry->id])->save(),
    ];

    foreach ($writes as $what => $write) {
        // Outside the guard R-10 refuses first; inside it R-02's check of the stored status.
        expect($write)->toThrow(LogicException::class, 'is written only through PostingService (R-10)');
        Books::refused(fn () => JournalWriteGuard::run($write), 'entry_not_draft', status: 409);
        expect(rows($entry))->toBe($before, $what);
    }
    // journal_lines cascade from journal_entries: the lines go only if the entry can, and it cannot.
    Books::refused(fn () => Books::posting()->deleteDraft($entry), 'entry_not_draft', status: 409);
    expect(fn () => JournalWriteGuard::run(fn () => $head()->deleteQuietly()))->toThrow(LogicException::class, 'is written only through its checked save()')
        ->and(rows($entry))->toBe($before)
        ->and($head()->status)->toBe(JournalEntryStatus::Posted)
        ->and(JournalLine::query()->where('journal_entry_id', $entry->id)->count())->toBe(2)
        ->and(JournalLine::count())->toBe(3);
});

it('R-02 the builder refuses every write', function () {
    $entry = posted();
    $before = rows($entry);
    $line = ['tenant_id' => $entry->tenant_id, 'journal_entry_id' => $entry->id, 'line_no' => 3,
        'account_id' => Books::acc('1101')->id, 'currency_id' => Books::cur('ILS')->id, 'debit' => '1.0000'];

    /** @var array<string, callable(): mixed> $writes */
    $writes = [
        'update' => fn () => JournalEntry::query()->whereKey($entry->id)->update(['description' => 'تعديل']),
        'delete' => fn () => JournalEntry::query()->whereKey($entry->id)->delete(),
        'insert' => fn () => JournalEntry::query()->insert([...$entry->getAttributes(), 'id' => null, 'number' => null]),
        'upsert' => fn () => JournalEntry::query()->upsert([['id' => $entry->id, 'description' => 'تعديل']], ['id']),
        'increment' => fn () => JournalEntry::query()->whereKey($entry->id)->increment('total_debit'),
        'decrement' => fn () => JournalEntry::query()->whereKey($entry->id)->decrement('total_credit'),
        'touch' => fn () => JournalEntry::query()->whereKey($entry->id)->touch(),
        'forceDelete' => fn () => JournalEntry::query()->whereKey($entry->id)->forceDelete(),
        'line update' => fn () => JournalLine::query()->where('journal_entry_id', $entry->id)->update(['debit' => '200.0000']),
        'line delete' => fn () => JournalLine::query()->where('journal_entry_id', $entry->id)->delete(),
        'line insert' => fn () => JournalLine::query()->insert($line),
        'line insertOrIgnore' => fn () => JournalLine::query()->insertOrIgnore($line),
        'line upsert' => fn () => JournalLine::query()->upsert([$line], ['tenant_id', 'journal_entry_id', 'line_no']),
        'line increment' => fn () => JournalLine::query()->where('journal_entry_id', $entry->id)->increment('base_debit', 5),
        'line incrementEach' => fn () => JournalLine::query()->where('journal_entry_id', $entry->id)->incrementEach(['debit' => 1, 'base_debit' => 1]),
        'line decrementEach' => fn () => JournalLine::query()->where('journal_entry_id', $entry->id)->decrementEach(['credit' => 1]),
        'line insertGetId' => fn () => JournalLine::query()->insertGetId($line),
        'line fillAndInsert, refused as insert' => fn () => JournalLine::query()->fillAndInsert([$line]),
        'relation update' => fn () => $entry->lines()->update(['credit' => '1.0000']),
        'relation delete' => fn () => $entry->lines()->delete(),
    ];

    foreach ($writes as $what => $write) {
        $verb = Str::afterLast($what, ' ');
        expect($write)->toThrow(LogicException::class, "{$verb} is not allowed on the journal")
            ->and(fn () => JournalWriteGuard::run($write))->toThrow(LogicException::class, "{$verb} is not allowed on the journal")
            ->and(rows($entry))->toBe($before, $what);
    }
    // TenantBuilder refuses these before the journal's builder sees them, on every company model.
    $company = [
        'updateOrInsert' => fn () => JournalLine::query()->updateOrInsert(['journal_entry_id' => $entry->id, 'line_no' => 1], ['debit' => '200.0000']),
        'insertUsing' => fn () => JournalLine::query()->insertUsing(['line_no'], JournalLine::query()->select('line_no')),
        'insertOrIgnoreUsing' => fn () => JournalLine::query()->insertOrIgnoreUsing(['line_no'], JournalLine::query()->select('line_no')),
        'truncate' => fn () => JournalLine::query()->truncate(),
    ];
    foreach ($company as $verb => $write) {
        expect(fn () => JournalWriteGuard::run($write))->toThrow(LogicException::class, "{$verb} is not allowed on a company model")
            ->and(rows($entry))->toBe($before, $verb);
    }
    expect(JournalWriteGuard::isOpen())->toBeFalse();
});

it('R-02 a reversal leaves the original byte for byte', function () {
    $entry = posted();
    $hash = fn () => md5(json_encode(DB::table('journal_lines')->where('journal_entry_id', $entry->id)->orderBy('line_no')->get(), JSON_THROW_ON_ERROR));
    $before = $hash();
    $head = fn () => (array) DB::table('journal_entries')->where('id', $entry->id)->first();
    $headBefore = $head();

    $reversal = Books::posting()->reverse($entry, '2026-03-20', 'عكس');

    expect($hash())->toBe($before)
        ->and($reversal->id)->not->toBe($entry->id)
        ->and($reversal->type)->toBe(JournalEntryType::Reversal)
        ->and($entry->refresh()->status)->toBe(JournalEntryStatus::Reversed)
        ->and(JournalEntry::count())->toBe(2);
    // The head changes in its status and reversed_by_id only (and the time of the change).
    $after = $head();
    expect([$after['status'], $after['reversed_by_id']])->toBe(['reversed', $reversal->id])
        ->and(array_diff_key($after, array_flip(['status', 'reversed_by_id', 'updated_at'])))
        ->toBe(array_diff_key($headBefore, array_flip(['status', 'reversed_by_id', 'updated_at'])));
});
