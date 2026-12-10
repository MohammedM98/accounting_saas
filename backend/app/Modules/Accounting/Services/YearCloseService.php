<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Enums\PeriodStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Posting\LineRules;
use App\Modules\Accounting\Queries\AccountPostings;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\Exceptions\ApiException;
use App\Support\Money;
use App\Support\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Closes a fiscal year (V-07, rules section 4.17, docs/packages/PK-05.md section 1): when every period
 * is locked, the year's trial balance difference is zero and no earlier year of the company is open,
 * one transaction posts the closing entry through PostingService::postClosing and closes the year
 * (R-04). The entry moves each revenue and expense account's base balance for the year (its booked
 * lines with this fiscal_year_id, its closing entry left out) to retained_earnings; a year whose revenue and expense all net to
 * zero gets no entry. A closed year does not reopen.
 */
final class YearCloseService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly LineRules $lineRules,
        private readonly TenantContext $context,
    ) {}

    /**
     * V-07's checks and the closing entry's size, read without a lock; writes nothing.
     *
     * @return array{all_periods_locked: bool, open_periods: list<string>, earlier_open_year: array{id: int, name: string}|null,
     *     trial_balance_difference: string, net_result: string, lines_count: int, can_close: bool}
     */
    public function preview(FiscalYear $year): array
    {
        $state = $this->state($year, Period::query()->where('fiscal_year_id', $year->id)->orderBy('number')->get());
        unset($state['lines'], $state['ready']);

        return $state;
    }

    /**
     * Under decision 94's locks (the company's row, the year, its periods, all FOR UPDATE, so no year is
     * created, closed or posted into meanwhile): refuses year_close_blocked unless V-07's checks pass,
     * else posts the closing entry and sets status, closed_at, closed_by and closing_entry_id (audit closed).
     */
    public function close(FiscalYear $year): FiscalYear
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            throw new LogicException('A year is closed by a signed-in user.');
        }

        return DB::transaction(function () use ($year, $user): FiscalYear {
            Tenant::query()->lockForUpdate()->findOrFail($this->context->id(), ['id']);
            $year = FiscalYear::query()->lockForUpdate()->findOrFail($year->id);
            $state = $this->state($year, Period::query()->where('fiscal_year_id', $year->id)->orderBy('number')->lockForUpdate()->get());
            // V-07's own checks; a line posting refuses (an account switched off) answers posting's code below, nothing written.
            if (! $state['ready']) {
                throw new ApiException('year_close_blocked', 409);
            }

            $entry = $state['lines'] === [] ? null : $this->posting->postClosing($year, $state['lines']);
            $year->forceFill(['status' => FiscalYearStatus::Closed, 'closed_at' => now(), 'closed_by' => $user->id,
                'closing_entry_id' => $entry?->id])->save();

            return $year->load(['closer:id,name', 'closingEntry:id,number']);
        });
    }

    /**
     * @param  Collection<int, Period>  $periods
     * @return array{all_periods_locked: bool, open_periods: list<string>, earlier_open_year: array{id: int, name: string}|null,
     *     trial_balance_difference: string, net_result: string, lines_count: int, can_close: bool, lines: list<array<string, mixed>>, ready: bool}
     */
    private function state(FiscalYear $year, Collection $periods): array
    {
        $open = array_values($periods->filter(fn (Period $p) => $p->status !== PeriodStatus::Locked)->map(fn (Period $p): string => $p->name)->all());
        $earlier = FiscalYear::query()->where('start_date', '<', $year->start_date)->where('status', FiscalYearStatus::Open->value)
            ->orderBy('start_date')->first(['id', 'name']);
        $difference = Money::add(AccountPostings::booked()->where('journal_entries.fiscal_year_id', $year->id)
            ->selectRaw('coalesce(sum(journal_lines.base_debit) - sum(journal_lines.base_credit), 0) as net')->value('net'));
        [$lines, $profit] = self::closingLines($year);
        $locked = $open === [] && $periods->isNotEmpty();
        // The closing lines' own checks (an account switched off, more than 500 lines), so the preview never offers
        // a close that posting would refuse; the close itself answers posting's code.
        try {
            $this->lineRules->check(['branch_id' => null], $lines, JournalEntryType::Closing);
            $linesPass = true;
        } catch (ApiException) {
            $linesPass = false;
        }

        $ready = $year->status === FiscalYearStatus::Open && $locked && $earlier === null && Money::isZero($difference);

        return [
            'all_periods_locked' => $locked,
            'open_periods' => $open,
            'earlier_open_year' => $earlier === null ? null : ['id' => $earlier->id, 'name' => $earlier->name],
            'trial_balance_difference' => $difference,
            'net_result' => $profit,
            'lines_count' => count($lines),
            'can_close' => $ready && $linesPass,
            'lines' => $lines,
            'ready' => $ready,
        ];
    }

    /**
     * Rules section 4.17: each revenue and expense account with a base balance for the year, on the side
     * that brings it to zero (revenue first, each by code), then retained_earnings for the difference;
     * every line in the base currency at rate 1, with no cost center. None when every balance is zero.
     * With the year's result: its profit, a loss below zero.
     *
     * @return array{list<array<string, mixed>>, string}
     */
    private static function closingLines(FiscalYear $year): array
    {
        $base = Currency::query()->where('is_base', true)->firstOrFail()->id;
        $line = fn (int $account, string $net) => ['account_id' => $account, 'cost_center_id' => null, 'description' => null,
            'currency_id' => $base, 'exchange_rate' => null,
            'debit' => Money::compare($net, '0') < 0 ? Money::negate($net) : '0', 'credit' => Money::compare($net, '0') > 0 ? $net : '0'];

        $nets = AccountPostings::booked()->join('accounts', fn ($join) => $join->on('accounts.id', '=', 'journal_lines.account_id')
            ->on('accounts.tenant_id', '=', 'journal_lines.tenant_id'))
            ->where('journal_entries.fiscal_year_id', $year->id)->where('journal_entries.type', '!=', JournalEntryType::Closing->value)
            ->whereIn('accounts.type', ['revenue', 'expense'])
            ->groupBy('accounts.id', 'accounts.type', 'accounts.code')
            ->orderByRaw("accounts.type = 'expense'")->orderBy('accounts.code')
            ->selectRaw('accounts.id as id, sum(journal_lines.base_debit) - sum(journal_lines.base_credit) as net')
            ->pluck('net', 'id');

        $lines = [];
        $total = '0';
        foreach ($nets as $account => $net) {
            $net = Money::add($net);
            if (! Money::isZero($net)) {
                $lines[] = $line((int) $account, $net);
                $total = Money::add($total, $net);
            }
        }
        // Lines that close to zero between them (a revenue and an expense of the same amount) need no retained line.
        if ($lines !== [] && ! Money::isZero($total)) {
            $retained = Account::query()->where('system_key', 'retained_earnings')->value('id') ?? throw new LogicException('The company has no retained earnings account.');
            $lines[] = $line((int) $retained, Money::negate($total));
        }

        return [$lines, Money::negate($total)];
    }
}
