<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Enums\PeriodStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Posting\Checks\CashBoxNotNegative;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Accounting\Posting\LineRules;
use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AttachmentService;
use App\Support\Exceptions\ApiException;
use App\Support\ForeignKeyRace;
use App\Support\InvalidAmount;
use App\Support\Money;
use App\Support\Sequence;
use App\Support\TenantContext;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only writer of journal_entries and journal_lines (R-10, docs/packages/PK-05.md section 1). Every
 * write runs in one transaction inside JournalWriteGuard::run and throws an ApiException with the
 * rule's code, never half a result (R-04). Locks follow decision 94: the company's row, the draft,
 * the date's year, its period, the ledgers FOR SHARE and cash boxes FOR UPDATE an entry credits (V-29, decision 144),
 * the sequence. Every entry is written as a draft head, then its lines,
 * then posted (decision 98).
 */
final class PostingService
{
    /** How many times a write runs when a deadlock rolls it back. */
    public const ATTEMPTS = 3;

    public function __construct(
        private readonly LineRules $lineRules,
        private readonly EntryCalculator $calculator,
        private readonly Sequence $sequence,
        private readonly TenantContext $context,
        private readonly CashBoxNotNegative $cashBox,
        private readonly ControlAccounts $control,
        private readonly AttachmentService $attachments,
    ) {}

    /**
     * Saves a new manual draft, or replaces an existing draft's head and every line. The sides are never
     * compared (V-11); base amounts stay 0 and the period unset until posting (database, point 6).
     * A party deleted meanwhile is refused on its field (ForeignKeyRace).
     *
     * @param  array<string, mixed>  $head  entry_date, branch_id, description, reference
     * @param  array<int, array<string, mixed>>  $lines  account_id, partner_id, cost_center_id, description, currency_id, exchange_rate, debit, credit
     */
    public function saveDraft(array $head, array $lines, ?JournalEntry $draft = null): JournalEntry
    {
        return ForeignKeyRace::settle(fn () => $this->write(function () use ($head, $lines, $draft): JournalEntry {
            $this->lockCompany(); // a draft waits for a change of the base currency (V-09), whose lines it reads
            $entry = $draft === null ? new JournalEntry : self::lockDraft($draft);
            self::yearAndPeriod($head['entry_date'] ?? null, lockPeriod: false);
            $this->lineRules->check($head, $lines, JournalEntryType::Manual);

            $entry->forceFill(['entry_date' => $head['entry_date'], 'branch_id' => $head['branch_id'] ?? null,
                'description' => $head['description'], 'reference' => $head['reference'] ?? null, 'type' => JournalEntryType::Manual]);
            if (! $entry->exists) {
                $entry->created_by = self::userId();
            }
            $entry->save();

            // Every old line goes through its model, so each leaves its own deleted row (decision 98).
            $entry->lines()->get()->each(fn (JournalLine $line) => $line->delete());
            $base = self::baseCurrency();
            foreach (array_values($lines) as $n => $line) {
                self::writeLine($entry, $n + 1, $line, $base);
            }

            return $entry;
        }));
    }

    /** Deletes a draft, its lines first through their models (decision 98), its files, then its head. */
    public function deleteDraft(JournalEntry $draft): void
    {
        $this->write(function () use ($draft): void {
            $entry = self::lockDraft($draft);
            $entry->lines()->get()->each(fn (JournalLine $line) => $line->delete());
            $this->attachments->purge($entry);
            $entry->delete();
        });
    }

    /**
     * Posts a manual draft (the contract's order): the draft read again under its lock, the year and
     * period of its date, LineRules at posting, at least two lines, the base amounts and the rounding
     * line, the JV number, the head posted with one audit row 'posted'.
     */
    public function post(JournalEntry $draft): JournalEntry
    {
        return $this->write(function () use ($draft): JournalEntry {
            $this->lockCompany();
            $entry = self::lockDraft($draft);
            [$year, $period] = self::yearAndPeriod($entry->entry_date, lockPeriod: true);
            $lines = $entry->lines()->get();
            $rows = $lines->map->only(['account_id', 'partner_id', 'cost_center_id', 'currency_id', 'exchange_rate', 'debit', 'credit'])->all();
            $base = self::baseCurrency();
            $head = ['entry_date' => $entry->entry_date->format('Y-m-d'), 'branch_id' => $entry->branch_id,
                'description' => $entry->description, 'reference' => $entry->reference];
            $totals = $this->balance($head, $rows, $entry->type, $base);

            // R-06: the base amounts are written here, once.
            foreach ($lines->values() as $n => $line) {
                $line->forceFill($totals->lines[$n])->save();
            }

            return $this->book($entry, $year, $period, $totals, $base);
        });
    }

    /** Posts a document's or the import's entry at once, never a manual, closing or reversing one; the same checks as post. */
    public function postNew(EntryData $data): JournalEntry
    {
        if (in_array($data->type, [JournalEntryType::Manual, JournalEntryType::Closing, JournalEntryType::Reversal], true)) {
            throw new LogicException("postNew posts a document's or the import's entry, never a {$data->type->value} one.");
        }

        return $this->write(function () use ($data): JournalEntry {
            $this->lockCompany();

            return $this->postLines($data->type, ['entry_date' => $data->entryDate, 'branch_id' => $data->branchId,
                'description' => $data->description, 'reference' => $data->reference], $data->source, $data->lines, closing: false);
        });
    }

    /**
     * The closing entry of $year (rules section 4.17), called by YearCloseService only, which already holds the company's
     * row and the year (decision 94): dated the year's last day, no branch, the year its source, posted into the locked
     * last period, the one exception of R-03. A closed year still refuses it.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function postClosing(FiscalYear $year, array $lines): JournalEntry
    {
        return $this->write(fn (): JournalEntry => $this->postLines(JournalEntryType::Closing, [
            'entry_date' => $year->end_date->format('Y-m-d'), 'branch_id' => null,
            'description' => __('journal.closing_description', ['year' => $year->name], 'ar'), 'reference' => null,
        ], $year, $lines, closing: true));
    }

    /**
     * Reverses a posted manual or opening entry from the journal (V-16): a new entry of type reversal whose
     * lines are the original's with every side swapped, and the original reversed. A draft or a reversing
     * entry is validation_failed, an entry of a document or of a year close reverse_through_document.
     */
    public function reverse(JournalEntry $entry, string $date, string $description): JournalEntry
    {
        return $this->write(fn (): JournalEntry => $this->reverseEntry($entry, $date, $description, null));
    }

    /**
     * The same for a document's entry, called only by the documents' services (PK-08): $source, the document
     * that undoes it, becomes the reversing entry's source. An entry with no source or the closing entry is a
     * caller's mistake.
     */
    public function reverseForDocument(JournalEntry $entry, string $date, string $description, Model $source): JournalEntry
    {
        return $this->write(fn (): JournalEntry => $this->reverseEntry($entry, $date, $description, $source));
    }

    /**
     * The base amounts, totals and rounding line the lines would post with as a manual entry; writes nothing.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function preview(array $lines): EntryTotals
    {
        return $this->calculate($lines, self::baseCurrency(), JournalEntryType::Manual);
    }

    /**
     * EntryCalculator on lines LineRules (or the preview) has read. An amount within decimal(18,4) can still give a base
     * amount or a total past it (USD 99,999,999,999,999 at 3.70): refused with invalid_amount on lines, never a 500.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function calculate(array $lines, Currency $base, JournalEntryType $type): EntryTotals
    {
        try {
            return $this->calculator->calculate(array_values($lines), $base, self::roundingAccountId(), $type);
        } catch (InvalidAmount) {
            throw new ApiException('invalid_amount', 422, ['lines' => [__('errors.invalid_amount', [], 'ar')]]);
        }
    }

    /**
     * One transaction, run again (up to ATTEMPTS times) when MySQL rolls it back for a deadlock: the cash-box
     * check reads the box's lines with a locking read while it holds the period, and a post of another draft on
     * the box holds that draft and waits for the period (decision 144 (6)). Inside a caller's transaction a
     * deadlock is the caller's to retry. Each attempt reads the control accounts again (V-15): another request
     * may have named one since this request, or the attempt rolled back, read them (inside a caller's transaction the
     * read is of the caller's snapshot).
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function write(callable $write): mixed
    {
        return DB::transaction(function () use ($write): mixed {
            $this->control->forget($this->context->id());

            return JournalWriteGuard::run($write);
        }, self::ATTEMPTS);
    }

    /**
     * The draft's row read again under its lock (decision 94): another request may have posted it since
     * (entry_not_draft) or deleted it (not found, as a draft of another company is).
     */
    private static function lockDraft(JournalEntry $draft): JournalEntry
    {
        $entry = JournalEntry::query()->whereKey($draft->getKey())->lockForUpdate()->firstOrFail();
        if ($entry->status !== JournalEntryStatus::Draft) {
            throw new ApiException('entry_not_draft', 409);
        }

        return $entry;
    }

    /**
     * V-12 and R-03: a year of the company holds the date and is open, and so is the date's period, unless
     * $lockedPasses (the closing entry). Both are read after the draft (decision 94): the year FOR SHARE, the
     * period FOR SHARE for a draft save and FOR UPDATE for a post, so a lock or a close waits for the write
     * and the write sees one committed before it.
     *
     * @return array{FiscalYear, Period}
     */
    private static function yearAndPeriod(mixed $date, bool $lockPeriod, bool $lockedPasses = false): array
    {
        $date = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date;
        $year = is_string($date) ? FiscalYear::query()->where('start_date', '<=', $date)->where('end_date', '>=', $date)->sharedLock()->first() : null;
        $period = $year === null ? null : Period::query()->where('fiscal_year_id', $year->id)
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)
            ->when($lockPeriod, fn ($q) => $q->lockForUpdate(), fn ($q) => $q->sharedLock())->first();
        if ($year === null || $period === null) {
            throw new ApiException('date_outside_fiscal_year', 422, ['entry_date' => [__('errors.date_outside_fiscal_year', [], 'ar')]]);
        }
        if ($year->status !== FiscalYearStatus::Open) {
            throw new ApiException('year_closed', 409, ['entry_date' => [__('errors.year_closed', [], 'ar')]]);
        }
        if ($period->status !== PeriodStatus::Open && ! $lockedPasses) {
            throw new ApiException('period_locked', 409, ['entry_date' => [__('errors.period_locked', [], 'ar')]]);
        }

        return [$year, $period];
    }

    /**
     * The checks of posting after the date (R-01, R-05): LineRules (V-15's partner among them) with the checks of
     * config/posting_checks.php, at least two lines, then the base amounts; balanced after the rounding line or refused,
     * and above zero (0.01 at a rate of 0.30 is 0.00 in the base currency);
     * then no cash box below zero (V-29, 409), the last check before the entry is written and numbered.
     *
     * @param  array<string, mixed>  $head
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function balance(array $head, array $lines, JournalEntryType $type, Currency $base): EntryTotals
    {
        $this->lineRules->check($head, $lines, $type, atPosting: true);
        if (count($lines) < 2) {
            throw new ApiException('entry_too_few_lines', 422, ['lines' => [__('errors.entry_too_few_lines', [], 'ar')]]);
        }
        $totals = $this->calculate($lines, $base, $type);
        if (! $totals->balanced) {
            throw new ApiException('entry_unbalanced', 422, ['lines' => [__('errors.entry_unbalanced', [], 'ar')]]);
        }
        if (Money::isZero($totals->totalDebit) && Money::isZero($totals->totalCredit)) {
            throw new ApiException('validation_failed', 422, ['lines' => [__('errors.entry_zero_total', [], 'ar')]]);
        }
        $this->cashBox->check($head['entry_date'], $lines);

        return $totals;
    }

    /**
     * postNew and postClosing: the date, the checks, then the head as a draft, its lines with their base
     * amounts, and the post (decision 98).
     *
     * @param  array<string, mixed>  $head  entry_date, branch_id, description, reference
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function postLines(JournalEntryType $type, array $head, ?Model $source, array $lines, bool $closing): JournalEntry
    {
        [$year, $period] = self::yearAndPeriod($head['entry_date'], lockPeriod: true, lockedPasses: $closing);
        $lines = array_values($lines);
        $base = self::baseCurrency();
        $totals = $this->balance($head, $lines, $type, $base);

        $entry = new JournalEntry;
        // shortcut: source_type is the source's table, the name database.md gives; the morph map (decision 146 (1)) names invoices and journal_entries
        // the same, not enforced, so getTable() stays until every source is mapped and getMorphClass() can take over.
        $entry->forceFill([...$head, 'type' => $type, 'source_type' => $source?->getTable(), 'source_id' => $source?->getKey(),
            'created_by' => self::userId()])->save();
        foreach ($lines as $n => $line) {
            self::writeLine($entry, $n + 1, $line, $base, $totals->lines[$n]);
        }

        return $this->book($entry, $year, $period, $totals, $base);
    }

    /**
     * The reversal (V-16, R-02) under decision 94's locks: the company, the original FOR UPDATE, then the year and
     * period of $date. The refusals run in the contract's order; the line checks do not run (owner point 14): the
     * lines are the original's, an account, cost center, currency or partner switched off since stays on the reversal,
     * and a PK-05 line on a control account with no partner is reversed as it is (V-15, PK-06 section 7 point 11).
     */
    private function reverseEntry(JournalEntry $entry, string $date, string $description, ?Model $source): JournalEntry
    {
        $this->lockCompany();
        $original = JournalEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
        if ($original->status === JournalEntryStatus::Draft || $original->type === JournalEntryType::Reversal) {
            throw new ApiException('validation_failed', 422, ['entry' => [__('errors.reverse_not_booked', [], 'ar')]]);
        }
        // Only manual and opening entries are the journal's (section 7, point 4); the rest are their documents', the closing entry its year's.
        $journals = in_array($original->type, [JournalEntryType::Manual, JournalEntryType::Opening], true) && $original->source_type === null;
        if ($source === null && ! $journals) {
            throw new ApiException('reverse_through_document', 409);
        }
        if ($source !== null && ($journals || $original->type === JournalEntryType::Closing || ! $source->exists)) {
            throw new LogicException('reverseForDocument reverses a document\'s entry, never a manual, opening or closing one, by a saved document.');
        }
        if ($original->status === JournalEntryStatus::Reversed) {
            throw new ApiException('already_reversed', 409);
        }
        // Only a real Y-m-d date is compared, so '2026-03-9' is refused, never read as text after '2026-03-10'.
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new ApiException('validation_failed', 422, ['entry_date' => [__('errors.reverse_date_invalid', [], 'ar')]]);
        }
        if ($date < $original->entry_date->format('Y-m-d')) {
            throw new ApiException('validation_failed', 422, ['entry_date' => [__('errors.reverse_before_entry', [], 'ar')]]);
        }
        [$year, $period] = self::yearAndPeriod($date, lockPeriod: true);
        $lines = $original->lines()->get();
        // V-29 on the swapped lines, before the reversal's lines are written, so they are counted once.
        $this->cashBox->check($date, $lines->map(fn (JournalLine $line) => ['account_id' => $line->account_id,
            'debit' => $line->credit, 'credit' => $line->debit])->all());

        $reversal = new JournalEntry;
        $reversal->forceFill(['entry_date' => $date, 'branch_id' => $original->branch_id, 'description' => $description,
            'type' => JournalEntryType::Reversal, 'reversal_of_id' => $original->id, 'source_type' => $source?->getTable(),
            'source_id' => $source?->getKey(), 'created_by' => self::userId()])->save();
        foreach ($lines as $line) {
            (new JournalLine)->forceFill([...$line->only(['line_no', 'account_id', 'partner_id', 'cost_center_id', 'description', 'currency_id', 'exchange_rate']),
                'journal_entry_id' => $reversal->id, 'debit' => $line->credit, 'credit' => $line->debit,
                'base_debit' => $line->base_credit, 'base_credit' => $line->base_debit])->save();
        }
        $this->stamp($reversal, $year, $period, $original->total_credit, $original->total_debit);

        // R-02, database point 7: the original changes only its state, audited as reversed.
        $original->forceFill(['status' => JournalEntryStatus::Reversed, 'reversed_by_id' => $reversal->id])->save();

        return $reversal;
    }

    /**
     * The end of every post: the rounding line in the base currency at rate 1 (R-01), the number (R-07),
     * the totals, who and when, and status posted, saved once so the audit row is 'posted'.
     */
    private function book(JournalEntry $entry, FiscalYear $year, Period $period, EntryTotals $totals, Currency $base): JournalEntry
    {
        [$debit, $credit] = [$totals->totalDebit, $totals->totalCredit];
        if (($rounding = $totals->roundingLine) !== null) {
            $amounts = ['base_debit' => $rounding['base_debit'], 'base_credit' => $rounding['base_credit']];
            $lineCount = count($totals->lines);
            self::writeLine($entry, $lineCount + 1, ['account_id' => $rounding['account_id'], 'currency_id' => $base->id,
                'debit' => $rounding['base_debit'], 'credit' => $rounding['base_credit']], $base, $amounts);
            [$debit, $credit] = [Money::add($debit, $rounding['base_debit']), Money::add($credit, $rounding['base_credit'])];
        }

        return $this->stamp($entry, $year, $period, $debit, $credit);
    }

    /** The number (R-07), the totals, who and when, and status posted, saved once so the audit row is 'posted'. */
    private function stamp(JournalEntry $entry, FiscalYear $year, Period $period, string $debit, string $credit): JournalEntry
    {
        $entry->forceFill(['fiscal_year_id' => $year->id, 'period_id' => $period->id, 'number' => $this->sequence->next('journal_entry', $year->name),
            'total_debit' => $debit, 'total_credit' => $credit, 'posted_by' => self::userId(), 'posted_at' => now(),
            'status' => JournalEntryStatus::Posted])->save();

        return $entry;
    }

    /**
     * One new line of $entry, a base-currency line at rate 1 whatever was sent (V-08); its base amounts 0 on a draft.
     *
     * @param  array<string, mixed>  $line
     * @param  array{base_debit: string, base_credit: string}|array{}  $baseAmounts
     */
    private static function writeLine(JournalEntry $entry, int $no, array $line, Currency $base, array $baseAmounts = []): void
    {
        $currencyId = (int) $line['currency_id'];
        (new JournalLine)->forceFill([
            'journal_entry_id' => $entry->id, 'line_no' => $no, 'account_id' => (int) $line['account_id'],
            'partner_id' => empty($line['partner_id']) ? null : (int) $line['partner_id'], // LineRules has checked it (V-15)
            'cost_center_id' => $line['cost_center_id'] ?? null, 'description' => $line['description'] ?? null,
            'currency_id' => $currencyId, 'exchange_rate' => $currencyId === $base->id ? Currency::BASE_RATE : $line['exchange_rate'],
            'debit' => self::side($line['debit'] ?? null), 'credit' => self::side($line['credit'] ?? null), ...$baseAmounts,
        ])->save();
    }

    /** Decision 94 (1): a post or a draft save waits for a settings save, which may change the base currency (V-09), and the other way round. */
    private function lockCompany(): void
    {
        Tenant::query()->sharedLock()->findOrFail($this->context->id(), ['id']);
    }

    private static function baseCurrency(): Currency
    {
        return Currency::query()->where('is_base', true)->firstOrFail();
    }

    /** The company's rounding account (decision 101), seeded with the chart. */
    private static function roundingAccountId(): int
    {
        return Account::query()->where('system_key', 'rounding')->value('id') ?? throw new LogicException('The company has no rounding account.');
    }

    private static function userId(): int
    {
        $user = Auth::user();

        return $user instanceof User ? $user->id : throw new LogicException('An entry is written by a signed-in user.');
    }

    /** An empty side is zero; LineRules has already checked the rest. */
    private static function side(mixed $amount): mixed
    {
        return $amount === null || $amount === '' ? '0' : $amount;
    }
}
