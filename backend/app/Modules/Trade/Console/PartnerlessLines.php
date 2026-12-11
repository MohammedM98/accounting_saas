<?php

namespace App\Modules\Trade\Console;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Core\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * trade:partnerless-lines (PK-06 section 7, point 11; decision 11): lists, per company, the booked
 * lines on the receivables and payables system accounts that name no partner, as
 * "tenant <id> entry <number> <date> line <n> on <code>: debit <base> credit <base>". Those lines were
 * posted before PK-06 and stay as they are (R-02); the owner reverses each entry and posts it again
 * with its partner. An entry already reversed, and a reversal, are left out: they are settled.
 * It only reads, each company in its own context.
 */
final class PartnerlessLines extends Command
{
    protected $signature = 'trade:partnerless-lines {--tenant= : list one company only}';

    protected $description = 'Lists the booked lines on receivables or payables that name no partner (PK-06 point 11)';

    public function handle(TenantContext $context): int
    {
        $tenant = $this->option('tenant');
        // A typo must never list nothing and answer clean.
        if ($tenant !== null && ! ctype_digit((string) $tenant)) {
            $this->error('--tenant takes a company id.');

            return self::INVALID;
        }
        $ids = Tenant::query()->when($tenant !== null, fn ($q) => $q->whereKey((int) $tenant))->orderBy('id')->pluck('id');
        if ($tenant !== null && $ids->isEmpty()) {
            $this->error("No company with id {$tenant}.");

            return self::INVALID;
        }
        $found = 0;
        foreach ($ids as $id) {
            $context->run((int) $id, function () use ($id, &$found) {
                foreach ($this->lines() as $line) {
                    $this->line("tenant {$id} entry {$line->journalEntry->number} {$line->journalEntry->entry_date->toDateString()} line {$line->line_no}"
                        ." on {$line->account->code}: debit {$line->base_debit} credit {$line->base_credit}");
                    $found++;
                }
            });
        }
        if ($found === 0) {
            $this->line('No booked line on receivables or payables without a partner.');
        }

        return self::SUCCESS;
    }

    /** @return iterable<JournalLine> */
    private function lines(): iterable
    {
        return JournalLine::query()->whereNull('partner_id')
            ->whereHas('account', fn (Builder $q) => $q->whereIn('system_key', ['receivables', 'payables']))
            ->whereHas('journalEntry', fn (Builder $q) => $q->where('status', JournalEntryStatus::Posted)->whereNull('reversal_of_id'))
            ->with(['journalEntry:id,number,entry_date', 'account:id,code'])
            ->orderBy('journal_entry_id')->orderBy('line_no')->lazy();
    }
}
