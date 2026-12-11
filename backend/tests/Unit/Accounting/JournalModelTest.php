<?php

namespace Tests\Unit\Accounting\JournalModel;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Support\Exceptions\ApiException;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;

/*
| The journal_entries and journal_lines tables of database section 4 (PK-05) and the write guard of
| the contract: no create, update or delete outside JournalWriteGuard::run (R-10), no bulk write
| through the builder even inside it, a posted entry and its lines frozen but for the reversal's two
| columns (R-02), and the database's own checks (R-01, V-10) and composite keys (R-08).
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/** A new company, made the current one for the rest of the test. */
function company(): Tenant
{
    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant->id);

    return $tenant;
}

/**
 * A posted entry of the current company with its two lines, in March 2026.
 *
 * @param  array<string, mixed>  $head
 */
function postedEntry(array $head = []): JournalEntry
{
    $year = FiscalYear::query()->first() ?? FiscalYear::factory()->create();
    $period = Period::query()->first() ?? Period::factory()->create(['fiscal_year_id' => $year->id, 'number' => 3,
        'name' => 'آذار 2026', 'start_date' => '2026-03-01', 'end_date' => '2026-03-31']);
    // Lines go on while it is a draft; then the head is posted, as PostingService does.
    $posted = JournalEntry::factory()->posted($year, $period)->make($head);
    $entry = JournalEntry::factory()->create(['entry_date' => $posted->entry_date, 'description' => $posted->description]);
    JournalLine::factory()->for($entry)->create(['line_no' => 1, 'debit' => '100.0000', 'base_debit' => '100.0000']);
    JournalLine::factory()->for($entry)->create(['line_no' => 2, 'debit' => '0.0000', 'credit' => '100.0000', 'base_credit' => '100.0000']);
    JournalWriteGuard::run(fn () => $entry->forceFill(collect($posted->getAttributes())->except(['entry_date', 'description', 'created_by'])->all())->save());

    return $entry->refresh();
}

/**
 * The stored row of a table, to compare before and after a refused write.
 *
 * @return array<string, mixed>
 */
function row(string $table, int $id): array
{
    return (array) DB::table($table)->where('id', $id)->first();
}

/** @return array<int, array<int, string|null>> */
function foreignKeys(string $table): array
{
    return collect(Schema::getForeignKeys($table))->map(fn (array $f) => [implode(',', $f['columns']), $f['foreign_table'],
        implode(',', $f['foreign_columns']), $f['on_delete']])->sortBy(0)->values()->all();
}

/** @return array<int, string> */
function uniqueKeys(string $table): array
{
    return collect(Schema::getIndexes($table))->where('unique', true)->map(fn (array $i) => implode(',', $i['columns']))->sort()->values()->all();
}

it('R-10 create, update and delete throw outside the guard', function () {
    company();
    $entry = JournalEntry::factory()->create();
    $line = JournalLine::factory()->for($entry)->create();
    $entryRow = row('journal_entries', $entry->id);
    $lineRow = row('journal_lines', $line->id);

    expect(JournalWriteGuard::isOpen())->toBeFalse()
        ->and(fn () => JournalEntry::create(['entry_date' => '2026-03-10', 'description' => 'قيد', 'created_by' => $entry->created_by]))
        ->toThrow(LogicException::class)
        ->and(fn () => JournalLine::factory()->for($entry)->make(['line_no' => 2])->save())->toThrow(LogicException::class)
        ->and(fn () => $entry->forceFill(['description' => 'تغيير'])->save())->toThrow(LogicException::class)
        ->and(fn () => $line->forceFill(['debit' => '5.0000'])->save())->toThrow(LogicException::class)
        ->and(fn () => $line->delete())->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class)
        // The builder's own-row mark is no way round the guard.
        ->and(fn () => JournalEntry::query()->ownRowWrite()->update(['description' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => JournalLine::query()->ownRowWrite()->delete())->toThrow(LogicException::class);

    // A write that throws inside the guard leaves it closed, so the next write outside is refused.
    expect(fn () => JournalWriteGuard::run(function () {
        expect(JournalWriteGuard::isOpen())->toBeTrue();
        throw new RuntimeException('half-way');
    }))->toThrow(RuntimeException::class, 'half-way');
    expect(JournalWriteGuard::isOpen())->toBeFalse()
        ->and(fn () => JournalEntry::create(['entry_date' => '2026-03-10', 'description' => 'قيد', 'created_by' => $entry->created_by]))
        ->toThrow(LogicException::class)
        ->and(JournalEntry::count())->toBe(1)
        ->and(JournalLine::count())->toBe(1)
        ->and(row('journal_entries', $entry->id))->toBe($entryRow)
        ->and(row('journal_lines', $line->id))->toBe($lineRow);
});

it('R-10 bulk insert, update and delete through the builder throw, inside the guard too', function () {
    company();
    $entry = JournalEntry::factory()->create();
    $line = JournalLine::factory()->for($entry)->create();
    $entryRow = row('journal_entries', $entry->id);
    $lineRow = row('journal_lines', $line->id);
    $newLine = ['journal_entry_id' => $entry->id, 'line_no' => 2, 'account_id' => $line->account_id, 'currency_id' => $line->currency_id];

    JournalWriteGuard::run(function () use ($entry, $line, $newLine) {
        expect(fn () => JournalEntry::query()->update(['description' => 'x']))->toThrow(LogicException::class)
            ->and(fn () => JournalEntry::query()->whereKey($entry->id)->delete())->toThrow(LogicException::class)
            ->and(fn () => JournalEntry::query()->forceDelete())->toThrow(LogicException::class)
            ->and(fn () => JournalEntry::query()->touch())->toThrow(LogicException::class)
            ->and(fn () => JournalLine::query()->insert($newLine))->toThrow(LogicException::class)
            ->and(fn () => JournalLine::query()->insertGetId($newLine))->toThrow(LogicException::class)
            ->and(fn () => JournalLine::query()->insertOrIgnore($newLine))->toThrow(LogicException::class)
            ->and(fn () => JournalLine::query()->upsert([$newLine], ['id']))->toThrow(LogicException::class)
            ->and(fn () => JournalLine::query()->update(['debit' => '1.0000']))->toThrow(LogicException::class)
            ->and(fn () => JournalLine::query()->increment('debit'))->toThrow(LogicException::class)
            ->and(fn () => JournalLine::query()->decrement('debit'))->toThrow(LogicException::class)
            ->and(fn () => JournalLine::query()->incrementEach(['debit' => 1]))->toThrow(LogicException::class)
            ->and(fn () => JournalLine::query()->delete())->toThrow(LogicException::class)
            ->and(fn () => $entry->lines()->delete())->toThrow(LogicException::class)
            ->and(fn () => $entry->lines()->update(['credit' => '1.0000']))->toThrow(LogicException::class)
            ->and(fn () => $line->increment('debit'))->toThrow(LogicException::class)
            ->and(fn () => $entry->increment('total_debit'))->toThrow(LogicException::class);
    });

    expect(JournalLine::count())->toBe(1)
        ->and(row('journal_entries', $entry->id))->toBe($entryRow)
        ->and(row('journal_lines', $line->id))->toBe($lineRow);
});

it('a model\'s own save and delete still work inside the guard', function () {
    company();
    $entry = JournalEntry::factory()->create(['description' => 'قبل']);
    [$one, $two] = [JournalLine::factory()->for($entry)->create(['line_no' => 1]), JournalLine::factory()->for($entry)->create(['line_no' => 2])];

    JournalWriteGuard::run(function () use ($entry, $one, $two) {
        $entry->forceFill(['description' => 'بعد'])->save();
        $one->forceFill(['debit' => '12.5000'])->save();
        $two->delete();
    });

    expect($entry->refresh()->description)->toBe('بعد')
        ->and($entry->status)->toBe(JournalEntryStatus::Draft)
        ->and($entry->type)->toBe(JournalEntryType::Manual)
        ->and($entry->lines()->pluck('id')->all())->toBe([$one->id])
        ->and($one->refresh()->debit)->toBe('12.5000')
        ->and($one->exchange_rate)->toBe('1.00000000')
        ->and($one->base_debit)->toBe('0.0000')
        // Audited like every model (R-11): the draft's change has its row.
        ->and(AuditLog::where('auditable_type', 'journal_entries')->where('auditable_id', $entry->id)->where('event', 'updated')->sole()->new_values)
        ->toBe(['description' => 'بعد']);

    // A quiet write skips the model's check, so the builder refuses it, inside the guard too.
    expect(fn () => JournalWriteGuard::run(fn () => $entry->forceFill(['description' => 'خفية'])->saveQuietly()))->toThrow(LogicException::class)
        ->and(fn () => JournalWriteGuard::run(fn () => $one->deleteQuietly()))->toThrow(LogicException::class)
        ->and(fn () => JournalWriteGuard::run(fn () => JournalEntry::withoutEvents(fn () => JournalEntry::factory()->make()->save())))
        ->toThrow(LogicException::class)
        ->and($entry->refresh()->description)->toBe('بعد')
        ->and(JournalEntry::count())->toBe(1)
        ->and(JournalLine::count())->toBe(1);

    JournalWriteGuard::run(fn () => $entry->delete());
    expect(JournalEntry::count())->toBe(0);
});

it('R-02 a posted entry and its lines refuse update and delete even inside the guard', function () {
    company();
    $entry = postedEntry();
    $line = $entry->lines()->firstOrFail();
    $entryRow = row('journal_entries', $entry->id);
    $lineRow = row('journal_lines', $line->id);
    $notDraft = function (callable $write) {
        try {
            JournalWriteGuard::run($write);
        } catch (ApiException $e) {
            return [$e->errorCode, $e->status];
        }

        return 'written';
    };

    expect($notDraft(fn () => $entry->forceFill(['description' => 'تغيير'])->save()))->toBe(['entry_not_draft', 409])
        ->and($notDraft(fn () => JournalEntry::findOrFail($entry->id)->delete()))->toBe(['entry_not_draft', 409])
        ->and($notDraft(fn () => $line->forceFill(['debit' => '90.0000'])->save()))->toBe(['entry_not_draft', 409])
        ->and($notDraft(fn () => JournalLine::findOrFail($line->id)->delete()))->toBe(['entry_not_draft', 409])
        // A new line on the posted entry.
        ->and($notDraft(fn () => JournalLine::factory()->for($entry)->create(['line_no' => 3])))->toBe(['entry_not_draft', 409])
        // A line moved from a draft onto the posted entry.
        ->and($notDraft(function () use ($entry) {
            $draftLine = JournalLine::factory()->for(JournalEntry::factory())->create();
            $draftLine->forceFill(['journal_entry_id' => $entry->id, 'line_no' => 3])->save();
        }))->toBe(['entry_not_draft', 409])
        ->and(row('journal_entries', $entry->id))->toBe($entryRow)
        ->and(row('journal_lines', $line->id))->toBe($lineRow)
        ->and($entry->lines()->count())->toBe(2);

    // A model read while the entry was a draft is checked against the stored row, not its own copy.
    $draft = JournalEntry::factory()->create();
    $stale = JournalEntry::findOrFail($draft->id);
    $staleLine = JournalLine::factory()->for($draft)->create(['debit' => '5.0000', 'base_debit' => '5.0000']);
    JournalLine::factory()->for($draft)->create(['line_no' => 2, 'debit' => '0.0000', 'credit' => '5.0000', 'base_credit' => '5.0000']);
    JournalWriteGuard::run(fn () => $draft->forceFill(['status' => 'posted', 'number' => 'JV-2026-00009', 'fiscal_year_id' => $entry->fiscal_year_id,
        'period_id' => $entry->period_id, 'total_debit' => '5.0000', 'total_credit' => '5.0000'])->save());
    expect($notDraft(fn () => $stale->forceFill(['description' => 'قديم'])->save()))->toBe(['entry_not_draft', 409])
        ->and($notDraft(fn () => $staleLine->forceFill(['debit' => '7.0000'])->save()))->toBe(['entry_not_draft', 409])
        ->and($draft->refresh()->description)->not->toBe('قديم');
});

it('R-02 a posted entry accepts only status reversed and reversed_by_id', function () {
    company();
    $original = postedEntry();
    $reversal = postedEntry(['type' => 'reversal', 'reversal_of_id' => $original->id]);
    $try = function (array $values) use ($original) {
        $model = JournalEntry::findOrFail($original->id);
        try {
            JournalWriteGuard::run(fn () => $model->forceFill($values)->save());
        } catch (ApiException $e) {
            return $e->errorCode;
        }

        return 'written';
    };

    expect($try(['status' => 'reversed']))->toBe('entry_not_draft')
        ->and($try(['reversed_by_id' => $reversal->id]))->toBe('entry_not_draft')
        ->and($try(['status' => 'draft']))->toBe('entry_not_draft')
        ->and($try(['status' => 'reversed', 'reversed_by_id' => $reversal->id, 'description' => 'معكوس']))->toBe('entry_not_draft')
        ->and($original->refresh()->status)->toBe(JournalEntryStatus::Posted)
        ->and($try(['status' => 'reversed', 'reversed_by_id' => $reversal->id]))->toBe('written')
        ->and($original->refresh()->status)->toBe(JournalEntryStatus::Reversed)
        ->and($original->reversedBy()->is($reversal))->toBeTrue()
        ->and($reversal->reversalOf()->is($original))->toBeTrue()
        // A reversed entry accepts nothing more.
        ->and($try(['status' => 'posted', 'reversed_by_id' => null]))->toBe('entry_not_draft')
        ->and($try(['description' => 'x']))->toBe('entry_not_draft');

    // An entry is reversed at most once: unique (tenant_id, reversal_of_id).
    expect(fn () => JournalEntry::factory()->posted(FiscalYear::query()->sole(), Period::query()->sole())
        ->create(['type' => 'reversal', 'reversal_of_id' => $original->id]))->toThrow(UniqueConstraintViolationException::class);
});

it('R-01 the database refuses a posted entry with unequal or zero totals', function () {
    company();
    $year = FiscalYear::factory()->create();
    $period = Period::factory()->create(['fiscal_year_id' => $year->id, 'number' => 3, 'name' => 'آذار 2026',
        'start_date' => '2026-03-01', 'end_date' => '2026-03-31']);
    $posted = fn (array $head) => fn () => JournalEntry::factory()->posted($year, $period)->create($head);

    expect($posted(['total_debit' => '100.0000', 'total_credit' => '90.0000']))->toThrow(QueryException::class, 'journal_entries_balanced_check')
        ->and($posted(['total_debit' => '0.0000', 'total_credit' => '0.0000']))->toThrow(QueryException::class, 'journal_entries_balanced_check')
        ->and($posted(['number' => null]))->toThrow(QueryException::class, 'journal_entries_posted_check')
        ->and($posted(['period_id' => null]))->toThrow(QueryException::class, 'journal_entries_posted_check')
        ->and($posted(['fiscal_year_id' => null]))->toThrow(QueryException::class, 'journal_entries_posted_check')
        ->and(JournalEntry::count())->toBe(0);

    // A draft may be unbalanced and has no number, period or year (database, point 6).
    $draft = JournalEntry::factory()->create(['total_debit' => '100.0000', 'total_credit' => '90.0000']);
    expect($draft->refresh()->number)->toBeNull()->and($draft->period_id)->toBeNull()->and($draft->fiscal_year_id)->toBeNull()
        ->and($draft->total_debit)->toBe('100.0000')
        // Equal totals above zero pass the same check, on an entry posted with its two lines.
        ->and(postedEntry(['total_debit' => '100.0000', 'total_credit' => '100.0000'])->status)->toBe(JournalEntryStatus::Posted);
});

it('V-10 the database refuses a line with both sides', function () {
    company();
    $entry = JournalEntry::factory()->create();
    $line = fn (array $values) => fn () => JournalLine::factory()->for($entry)->create($values);

    expect($line(['debit' => '10.0000', 'credit' => '10.0000']))->toThrow(QueryException::class, 'journal_lines_sides_check')
        ->and($line(['debit' => '-5.0000', 'credit' => '0.0000']))->toThrow(QueryException::class, 'journal_lines_sides_check')
        ->and($line(['debit' => '0.0000', 'credit' => '-5.0000']))->toThrow(QueryException::class, 'journal_lines_sides_check')
        ->and($line(['exchange_rate' => '0']))->toThrow(QueryException::class, 'journal_lines_rate_check')
        ->and(JournalLine::count())->toBe(0)
        ->and($line(['debit' => '0.0000', 'credit' => '10.0000'])()->credit)->toBe('10.0000');
});

it('deleting a draft deletes its lines', function () {
    company();
    $draft = JournalEntry::factory()->create();
    JournalLine::factory()->for($draft)->create(['line_no' => 1]);
    JournalLine::factory()->for($draft)->create(['line_no' => 2]);
    $kept = JournalLine::factory()->for(JournalEntry::factory())->create();

    JournalWriteGuard::run(fn () => $draft->delete());

    expect(JournalEntry::find($draft->id))->toBeNull()
        ->and(JournalLine::pluck('id')->all())->toBe([$kept->id])
        // One line number per entry.
        ->and(fn () => JournalLine::factory()->for(JournalEntry::findOrFail($kept->journal_entry_id))->create(['line_no' => $kept->line_no]))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(uniqueKeys('journal_lines'))->toBe(['id', 'tenant_id,id', 'tenant_id,journal_entry_id,line_no'])
        ->and(foreignKeys('journal_lines'))->toBe([
            ['tenant_id', 'tenants', 'id', 'restrict'],
            ['tenant_id,account_id', 'accounts', 'tenant_id,id', 'restrict'],
            ['tenant_id,cost_center_id', 'cost_centers', 'tenant_id,id', 'restrict'],
            ['tenant_id,currency_id', 'currencies', 'tenant_id,id', 'restrict'],
            ['tenant_id,journal_entry_id', 'journal_entries', 'tenant_id,id', 'cascade'],
            // PK-06-P2-02 adds the line's partner.
            ['tenant_id,partner_id', 'partners', 'tenant_id,id', 'restrict'],
        ])
        ->and(Schema::hasColumn('journal_lines', 'partner_id'))->toBeTrue();
});

it('R-08 lines are scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    [$ours, $ourLine] = asCompany($a, function () {
        $entry = JournalEntry::factory()->create();

        return [$entry, JournalLine::factory()->for($entry)->create()];
    });
    [$theirs, $theirAccount] = asCompany($b, function () {
        $entry = JournalEntry::factory()->create();
        JournalLine::factory()->for($entry)->create();

        return [$entry, Account::factory()->create()];
    });

    asCompany($a, function () use ($a, $ours, $ourLine, $theirs, $theirAccount) {
        expect(JournalEntry::pluck('id')->all())->toBe([$ours->id])
            ->and(JournalLine::pluck('id')->all())->toBe([$ourLine->id])
            ->and(JournalEntry::find($theirs->id))->toBeNull()
            ->and($ourLine->journalEntry()->is($ours))->toBeTrue()
            ->and($ours->lines->modelKeys())->toBe([$ourLine->id])
            ->and($ourLine->tenant_id)->toBe($a->id)
            // The composite keys refuse a line on another company's entry or account.
            ->and(fn () => JournalLine::factory()->create(['journal_entry_id' => $theirs->id]))->toThrow(QueryException::class, 'foreign key constraint')
            ->and(fn () => JournalLine::factory()->for($ours)->create(['line_no' => 2, 'account_id' => $theirAccount->id]))
            ->toThrow(QueryException::class, 'foreign key constraint')
            // A year's closing entry is one of its own company's entries.
            ->and(fn () => DB::table('fiscal_years')->where('id', FiscalYear::factory()->create()->id)->update(['closing_entry_id' => $theirs->id]))
            ->toThrow(QueryException::class, 'foreign key constraint');
    });

    expect(fn () => JournalLine::count())->toThrow(MissingTenant::class)
        ->and(uniqueKeys('journal_entries'))->toBe(['id', 'tenant_id,id', 'tenant_id,number', 'tenant_id,reversal_of_id'])
        ->and(foreignKeys('journal_entries'))->toBe([
            ['tenant_id', 'tenants', 'id', 'restrict'],
            ['tenant_id,branch_id', 'branches', 'tenant_id,id', 'restrict'],
            ['tenant_id,created_by', 'users', 'tenant_id,id', 'restrict'],
            ['tenant_id,fiscal_year_id', 'fiscal_years', 'tenant_id,id', 'restrict'],
            ['tenant_id,period_id', 'periods', 'tenant_id,id', 'restrict'],
            ['tenant_id,posted_by', 'users', 'tenant_id,id', 'restrict'],
            ['tenant_id,reversal_of_id', 'journal_entries', 'tenant_id,id', 'restrict'],
            ['tenant_id,reversed_by_id', 'journal_entries', 'tenant_id,id', 'restrict'],
        ])
        ->and(collect(foreignKeys('fiscal_years'))->first(fn (array $f) => $f[0] === 'tenant_id,closing_entry_id'))
        ->toBe(['tenant_id,closing_entry_id', 'journal_entries', 'tenant_id,id', 'restrict']);
});
