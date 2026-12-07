<?php

namespace App\Support;

use App\Modules\Core\Models\DocumentSequence;
use LogicException;

/** The seven numbering rows of one fiscal year (database `document_sequences`, R-07). */
final class DocumentSequences
{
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
}
