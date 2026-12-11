<?php

namespace App\Modules\Accounting\Queries;

use IteratorAggregate;
use Traversable;

/**
 * What GeneralLedgerQuery answers (S2-09): the meta of the contract (the account, the base currency,
 * the opening, period and closing figures, the page's opening balance) and the lines, each with its
 * running balance. A page holds at most 100 lines; an export holds every line of the range, read one by
 * one as it is iterated. Every amount is a four-decimal string with its side, debit or credit, null at zero.
 *
 * @phpstan-type LedgerLine array{journal_entry_id: int, line_no: int, entry_date: string, number: string, description: string, partner: ?array{id: int, name: string}, cost_center: ?array{id: int, code: string, name: string}, base_debit: string, base_credit: string, balance: string, balance_side: ?string}
 *
 * @implements IteratorAggregate<int, LedgerLine>
 */
final readonly class LedgerPage implements IteratorAggregate
{
    /**
     * @param  array<string, mixed>  $meta
     * @param  iterable<int, LedgerLine>  $lines
     */
    public function __construct(public array $meta, private iterable $lines) {}

    /** @return Traversable<int, LedgerLine> */
    public function getIterator(): Traversable
    {
        yield from $this->lines;
    }
}
