<?php

namespace App\Support;

use App\Modules\Core\Models\DocumentSequence;
use LogicException;

/**
 * Gives a company's next document number of a type and series (R-07, database `document_sequences`).
 * Runs inside the transaction that posts or approves the document: the row is read FOR UPDATE, so a
 * second transaction waits for the first to commit, and a rolled-back transaction gives its number back.
 */
final class Sequence
{
    /** @return string the number, `prefix-series-` and `next_number` padded to `padding` (`SI-2026-00001`) */
    public function next(string $documentType, string $series): string
    {
        $query = DocumentSequence::query();
        if ($query->getConnection()->transactionLevel() === 0) {
            throw new LogicException('Sequence::next must run inside the transaction that posts the document (R-07).');
        }

        $row = $query->where('document_type', $documentType)->where('series', $series)->lockForUpdate()->first()
            ?? throw new LogicException("No sequence for {$documentType} in series '{$series}': the fiscal year creates its rows.");

        $number = $row->next_number;
        $row->next_number = $number + 1;
        $row->save();

        return sprintf('%s-%s-%s', $row->prefix, $row->series, str_pad((string) $number, $row->padding, '0', STR_PAD_LEFT));
    }
}
