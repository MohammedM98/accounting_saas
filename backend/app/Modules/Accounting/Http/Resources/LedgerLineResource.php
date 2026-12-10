<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Queries\LedgerPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of S2-09 as GeneralLedgerQuery reads it, its running balance from the server; the meta of
 * the page comes beside the collection (GeneralLedgerController).
 *
 * @phpstan-import-type LedgerLine from LedgerPage
 *
 * @property LedgerLine $resource
 */
final class LedgerLineResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'journal_entry_id' => $this->resource['journal_entry_id'],
            'line_no' => $this->resource['line_no'],
            'entry_date' => $this->resource['entry_date'],
            'number' => $this->resource['number'],
            'description' => $this->resource['description'],
            'partner' => $this->resource['partner'],
            'cost_center' => $this->resource['cost_center'],
            'base_debit' => $this->resource['base_debit'],
            'base_credit' => $this->resource['base_credit'],
            'balance' => $this->resource['balance'],
            'balance_side' => $this->resource['balance_side'],
        ];
    }
}
