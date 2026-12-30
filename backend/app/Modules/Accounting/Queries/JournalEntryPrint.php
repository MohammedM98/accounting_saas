<?php

namespace App\Modules\Accounting\Queries;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Core\Models\Tenant;
use App\Support\Export\PrintText;
use App\Support\TenantContext;
use Carbon\CarbonInterface;

/**
 * One journal entry as S2-07's print layout shows it (print/journal-entry): the company's legal name
 * and tax number, the number and status, the information, the lines in line_no order, the head's
 * totals. Amounts are the stored four-decimal strings; a draft has no number and no base amounts,
 * which are fixed only at posting (R-06), so they read «—». The foot of every page holds the number
 * (decision 164). Moments are in the company's time zone.
 */
final class JournalEntryPrint
{
    public function __construct(private readonly TenantContext $context) {}

    /** @return array<string, mixed> the view's data, without its title */
    public function data(JournalEntry $entry): array
    {
        $company = Tenant::query()->findOrFail($this->context->id(), ['id', 'timezone', 'legal_name', 'tax_number']);
        $entry->load(['branch', 'period', 'fiscalYear', 'creator', 'poster', 'lines.account', 'lines.partner', 'lines.costCenter', 'lines.currency']);
        $draft = $entry->status === JournalEntryStatus::Draft;
        $moment = fn (?CarbonInterface $at) => $at?->copy()->setTimezone($company->timezone)->format('d/m/Y H:i') ?? '';

        return [
            'legalName' => $company->legal_name,
            'taxNumber' => $company->tax_number,
            'draft' => $draft,
            'number' => $entry->number,
            'foot' => PrintText::foot($entry->number),
            'status' => (string) __("export.journal_entries.statuses.{$entry->status->value}"),
            'info' => [
                'date' => $entry->entry_date->format('d/m/Y'),
                'period' => $entry->period->name ?? '',
                'fiscal_year' => $entry->fiscalYear->name ?? '',
                'type' => (string) __("export.journal_entries.types.{$entry->type->value}"),
                'branch' => $entry->branch->name ?? '',
                'reference' => (string) $entry->reference,
            ],
            'description' => $entry->description,
            'authors' => [
                'created' => $entry->creator->name ?? '',
                'created_at' => $moment($entry->created_at),
                'posted' => $entry->poster->name ?? '',
                'posted_at' => $moment($entry->posted_at),
            ],
            // The partner column is printed only for an entry that names a party (decision 157).
            'partners' => $entry->lines->contains(fn (JournalLine $line) => $line->partner_id !== null),
            'lines' => $entry->lines->map(fn (JournalLine $line) => [
                'no' => $line->line_no,
                'code' => $line->account->code,
                'account' => $line->account->name_ar,
                'partner' => $line->partner->name ?? '',
                'cost_center' => $line->costCenter->name ?? '',
                'description' => $line->description ?? $entry->description,
                'currency' => $line->currency->code,
                'rate' => $line->exchange_rate,
                'debit' => $line->debit,
                'credit' => $line->credit,
                'base_debit' => $draft ? '—' : $line->base_debit,
                'base_credit' => $draft ? '—' : $line->base_credit,
            ])->all(),
            'totalDebit' => $draft ? '—' : $entry->total_debit,
            'totalCredit' => $draft ? '—' : $entry->total_credit,
        ];
    }
}
