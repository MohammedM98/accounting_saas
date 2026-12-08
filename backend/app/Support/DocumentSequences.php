<?php

namespace App\Support;

use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Core\Models\Tenant;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

/** The seven numbering rows of one fiscal year (database `document_sequences`, R-07). */
final class DocumentSequences
{
    public function __construct(private readonly TenantContext $context) {}

    /** Document type => prefix. */
    public const PREFIXES = [
        'journal_entry' => 'JV',
        'sales_invoice' => 'SI',
        'purchase_invoice' => 'PI',
        'sales_return' => 'SR',
        'purchase_return' => 'PR',
        'receipt_voucher' => 'RV',
        'payment_voucher' => 'PV',
    ];

    /**
     * Creates the current company's seven rows of $series (the fiscal year's name), each starting at 1
     * with five digits, in the caller's transaction; PK-04 calls it when a fiscal year is created.
     */
    public function createForYear(string $series): void
    {
        if (DocumentSequence::query()->getConnection()->transactionLevel() === 0) {
            throw new LogicException('DocumentSequences::createForYear must run inside the transaction that creates the fiscal year.');
        }

        foreach (self::PREFIXES as $type => $prefix) {
            DocumentSequence::create(['document_type' => $type, 'series' => $series, 'prefix' => $prefix]);
        }
    }

    /**
     * The current company's rows of $series, in the order of PREFIXES (the database file's order),
     * none when the series has no rows.
     *
     * @return Collection<int, DocumentSequence>
     */
    public function ofSeries(string $series): Collection
    {
        $order = array_flip(array_keys(self::PREFIXES));

        return DocumentSequence::query()->where('series', $series)->get()
            ->sortBy(fn (DocumentSequence $row) => $order[$row->document_type])->values();
    }

    /**
     * The series of the fiscal year that contains today in the company's time zone: its name; null
     * when no year contains today, never a guess (decision 71).
     */
    public function currentSeries(): ?string
    {
        $today = now(Tenant::query()->findOrFail($this->context->id())->timezone)->toDateString();
        $name = FiscalYear::query()->where('start_date', '<=', $today)->where('end_date', '>=', $today)->value('name');

        return is_string($name) ? $name : null;
    }
}
