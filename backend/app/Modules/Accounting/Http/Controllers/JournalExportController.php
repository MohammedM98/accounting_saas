<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Http\Requests\ExportJournalEntriesRequest;
use App\Modules\Accounting\Http\Requests\ExportJournalEntryRequest;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Queries\JournalEntryList;
use App\Modules\Core\Models\Tenant;
use App\Support\Export\Exporter;
use App\Support\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The files of the journal on journal.view, through Exporter (PK-05-P3-07): S2-05's filtered list as
 * Excel (at most 10,000 rows, JournalEntryList's own query) and one entry as S2-07's print layout in
 * a PDF. Amounts are the stored four-decimal strings, as the API gives them; a draft has no number
 * and no base amounts, which are fixed only at posting (R-06), and prints with the watermark «مسودة».
 */
final class JournalExportController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function entries(ExportJournalEntriesRequest $request, JournalEntryList $list, Exporter $exporter): StreamedResponse
    {
        $this->authorize('viewAny', JournalEntry::class);

        $timezone = $this->company()->timezone;
        $rows = $list->export($request->filters())->map(fn (JournalEntry $entry) => self::listRow($entry, $timezone));
        /** @var list<string> $headers */
        $headers = __('export.journal_entries.headers');

        return $exporter->xlsx((string) __('export.journal_entries.title'), $headers, $rows);
    }

    public function entry(ExportJournalEntryRequest $request, JournalEntry $journalEntry, Exporter $exporter): Response
    {
        $this->authorize('view', $journalEntry);

        $company = $this->company();
        $entry = $journalEntry->load(['branch', 'period', 'fiscalYear', 'creator', 'poster', 'lines.account', 'lines.costCenter', 'lines.currency']);
        $draft = $entry->status === JournalEntryStatus::Draft;
        $title = (string) __('export.journal_entry.title');
        $moment = fn (?CarbonInterface $at) => $at?->copy()->setTimezone($company->timezone)->format('d/m/Y H:i') ?? '';

        return $exporter->pdf('print.journal-entry', [
            'title' => $title,
            'legalName' => $company->legal_name,
            'taxNumber' => $company->tax_number,
            'draft' => $draft,
            'number' => $entry->number,
            'status' => (string) __("export.journal_entries.statuses.{$entry->status->value}"),
            'info' => [
                'date' => $entry->entry_date->format('d/m/Y'),
                'period' => $entry->period->name ?? '',
                'fiscal_year' => $entry->fiscalYear->name ?? '',
                'type' => (string) __("export.journal_entries.types.{$entry->type->value}"),
                'branch' => $entry->branch->name ?? '',
                'reference' => (string) $entry->reference,
                'created' => $entry->creator->name ?? '',
                'created_at' => $moment($entry->created_at),
                'posted' => $entry->poster->name ?? '',
                'posted_at' => $moment($entry->posted_at),
            ],
            'description' => $entry->description,
            'lines' => $entry->lines->map(fn (JournalLine $line) => [
                'no' => $line->line_no,
                'code' => $line->account->code,
                'account' => $line->account->name_ar,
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
        ], $draft ? $title : "{$title} {$entry->number}");
    }

    /**
     * A row of S2-05 as the screen shows it: a draft reads «مسودة» for its number and «—» for its amount.
     *
     * @return list<string>
     */
    private static function listRow(JournalEntry $entry, string $timezone): array
    {
        $draft = $entry->status === JournalEntryStatus::Draft;
        $text = fn (string $key) => (string) __("export.journal_entries.{$key}");

        return [
            $draft ? $text('statuses.draft') : (string) $entry->number,
            $entry->entry_date->toDateString(),
            $entry->description,
            (string) $entry->reference,
            $text("types.{$entry->type->value}"),
            $text("statuses.{$entry->status->value}"),
            $draft ? '—' : $entry->total_debit,
            (string) (int) $entry->getAttribute('lines_count'),
            (string) $entry->getAttribute('branch_name'),
            (string) $entry->getAttribute('creator_name'),
            (string) $entry->posted_at?->copy()->setTimezone($timezone)->format('Y-m-d H:i'),
        ];
    }

    /** The company of the file: its time zone dates the moments; its legal name and tax number head the print. */
    private function company(): Tenant
    {
        return Tenant::query()->findOrFail($this->context->id(), ['id', 'timezone', 'legal_name', 'tax_number']);
    }
}
