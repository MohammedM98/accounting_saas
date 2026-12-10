<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Enums\PeriodStatus;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Posting\LineRules;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\User;
use App\Support\Exceptions\ApiException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only writer of journal_entries and journal_lines (R-10, docs/packages/PK-05.md section 1). Every
 * write runs in one transaction inside JournalWriteGuard::run and throws an ApiException with the
 * rule's code, never half a result (R-04). Locks follow decision 94. This step builds the drafts;
 * post, postNew, postClosing, reverse and preview come with PK-05-P3-03 onwards.
 */
final class PostingService
{
    public function __construct(private readonly LineRules $lineRules) {}

    /**
     * Saves a new manual draft, or replaces an existing draft's head and every line. The sides are never
     * compared (V-11); base amounts stay 0 and the period unset until posting (database, point 6).
     *
     * @param  array<string, mixed>  $head  entry_date, branch_id, description, reference
     * @param  array<int, array<string, mixed>>  $lines  account_id, cost_center_id, description, currency_id, exchange_rate, debit, credit
     */
    public function saveDraft(array $head, array $lines, ?JournalEntry $draft = null): JournalEntry
    {
        return $this->write(function () use ($head, $lines, $draft): JournalEntry {
            $entry = $draft === null ? new JournalEntry : self::lockDraft($draft);
            self::assertDraftDate($head['entry_date'] ?? null);
            $this->lineRules->check($head, $lines, JournalEntryType::Manual);

            $entry->forceFill(['entry_date' => $head['entry_date'], 'branch_id' => $head['branch_id'] ?? null,
                'description' => $head['description'], 'reference' => $head['reference'] ?? null, 'type' => JournalEntryType::Manual]);
            if (! $entry->exists) {
                $user = Auth::user();
                $entry->created_by = $user instanceof User ? $user->id : throw new LogicException('A draft is saved by a signed-in user.');
            }
            $entry->save();

            // Every old line goes through its model, so each leaves its own deleted row (decision 98).
            $entry->lines()->get()->each(fn (JournalLine $line) => $line->delete());
            $base = Currency::query()->where('is_base', true)->firstOrFail();
            foreach (array_values($lines) as $n => $line) {
                $currencyId = (int) $line['currency_id'];
                $new = new JournalLine;
                $new->forceFill([
                    'journal_entry_id' => $entry->id, 'line_no' => $n + 1, 'account_id' => (int) $line['account_id'],
                    'cost_center_id' => $line['cost_center_id'] ?? null, 'description' => $line['description'] ?? null,
                    'currency_id' => $currencyId, 'exchange_rate' => $currencyId === $base->id ? Currency::BASE_RATE : $line['exchange_rate'],
                    'debit' => self::side($line['debit'] ?? null), 'credit' => self::side($line['credit'] ?? null),
                ])->save();
            }

            return $entry->unsetRelation('lines');
        });
    }

    /** Deletes a draft, its lines first through their models (decision 98), then its head. */
    public function deleteDraft(JournalEntry $draft): void
    {
        $this->write(function () use ($draft): void {
            $entry = self::lockDraft($draft);
            $entry->lines()->get()->each(fn (JournalLine $line) => $line->delete());
            $entry->delete();
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function write(callable $write): mixed
    {
        return DB::transaction(fn () => JournalWriteGuard::run($write));
    }

    /** The draft's row read again under its lock (decision 94): another request may have posted it since. */
    private static function lockDraft(JournalEntry $draft): JournalEntry
    {
        $entry = JournalEntry::query()->whereKey($draft->getKey())->lockForUpdate()->first();
        if ($entry === null || $entry->status !== JournalEntryStatus::Draft) {
            throw new ApiException('entry_not_draft', 409);
        }

        return $entry;
    }

    /** V-12 and R-03 for a draft (rules section 7, point 14): a period of the company holds the date, and it is open. */
    private static function assertDraftDate(mixed $date): void
    {
        $period = is_string($date) ? Period::query()->where('start_date', '<=', $date)->where('end_date', '>=', $date)->first() : null;
        if ($period === null) {
            throw new ApiException('date_outside_fiscal_year', 422, ['entry_date' => [__('errors.date_outside_fiscal_year', [], 'ar')]]);
        }
        if ($period->status !== PeriodStatus::Open) {
            throw new ApiException('period_locked', 409, ['entry_date' => [__('errors.period_locked', [], 'ar')]]);
        }
    }

    /** An empty side is zero; LineRules has already checked the rest. */
    private static function side(mixed $amount): mixed
    {
        return $amount === null || $amount === '' ? '0' : $amount;
    }
}
