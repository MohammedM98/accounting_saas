<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\ExportJournalEntriesRequest;
use App\Modules\Accounting\Http\Requests\ExportJournalEntryRequest;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Queries\JournalEntryList;
use App\Modules\Accounting\Queries\JournalEntryPrint;
use App\Support\Export\Exporter;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The files of the journal on journal.view, through Exporter (PK-05-P3-07): S2-05's filtered list as
 * Excel (at most 10,000 rows, JournalEntryList's own query) and one entry as S2-07's print layout in
 * a PDF (JournalEntryPrint), a draft with the watermark «مسودة» and no number.
 */
final class JournalExportController extends Controller
{
    public function entries(ExportJournalEntriesRequest $request, JournalEntryList $list, Exporter $exporter): StreamedResponse
    {
        $this->authorize('viewAny', JournalEntry::class);

        /** @var list<string> $headers */
        $headers = __('export.journal_entries.headers');

        return $exporter->xlsx((string) __('export.journal_entries.title'), $headers, $list->export($request->filters()));
    }

    public function entry(ExportJournalEntryRequest $request, JournalEntry $journalEntry, JournalEntryPrint $print, Exporter $exporter): Response
    {
        $this->authorize('view', $journalEntry);

        $title = (string) __('export.journal_entry.title');

        return $exporter->pdf('print.journal-entry', [...$print->data($journalEntry), 'title' => $title],
            $journalEntry->number === null ? $title : "{$title} {$journalEntry->number}");
    }
}
