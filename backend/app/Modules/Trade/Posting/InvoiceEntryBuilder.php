<?php

namespace App\Modules\Trade\Posting;

use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Models\Partner;
use App\Support\Money;
use LogicException;

/**
 * The entry of an approved invoice (rules sections 4.2 and 4.3): one line per item on its account with its cost
 * center and description, one line per tax account, and the party on its control account; debits first, zero amounts
 * left out, every line in the invoice's currency at its rate (decision 155 (6)). Pure (V-23, decision 150 (5)): it
 * reads the invoice with `items.tax` and `partner` already loaded and runs no query. The base amounts and the
 * rounding line are PostingService's. Returns (rules 4.4 and 4.5) come with PK-07-P3-06.
 */
final class InvoiceEntryBuilder
{
    /** @param  Invoice  $invoice  numbered, its total above zero, its items' amounts set, `items.tax` and `partner` loaded */
    public function build(Invoice $invoice): EntryData
    {
        $type = match ($invoice->type) {
            InvoiceType::Sales => JournalEntryType::SalesInvoice,
            InvoiceType::Purchase => JournalEntryType::PurchaseInvoice,
            default => throw new LogicException('The entry of a return is built from PK-07-P3-06 on.'),
        };
        $sales = $type === JournalEntryType::SalesInvoice;
        /** @var Partner $partner */
        $partner = $invoice['partner'];
        /** @var iterable<InvoiceItem> $items */
        $items = $invoice['items'];

        $lines = $taxes = [];
        foreach ($items as $item) {
            if (Money::compare($item->line_subtotal, '0') !== 0) {
                $lines[] = self::line($invoice, $item->account_id, $item->line_subtotal, debit: ! $sales,
                    with: ['cost_center_id' => $item->cost_center_id, 'description' => $item->description]);
            }
            /** @var Tax|null $tax */
            $tax = $item['tax'];
            if ($tax !== null) {
                $account = $sales ? $tax->sales_account_id : $tax->purchase_account_id;
                $taxes[$account] = Money::add($taxes[$account] ?? '0', $item->tax_amount);
            }
        }
        foreach ($taxes as $account => $amount) {
            if (Money::compare($amount, '0') !== 0) {
                $lines[] = self::line($invoice, $account, $amount, debit: ! $sales);
            }
        }
        $party = self::line($invoice, (int) ($sales ? $partner->receivable_account_id : $partner->payable_account_id), $invoice->total, debit: $sales,
            with: ['partner_id' => $partner->id]);

        return new EntryData($type, date_format($invoice->invoice_date, 'Y-m-d'), __("entries.{$type->value}", ['number' => $invoice->number], 'ar'),
            $sales ? [$party, ...$lines] : [...$lines, $party], branchId: $invoice->branch_id, source: $invoice);
    }

    /**
     * $amount on one side of $account, in the invoice's currency at its rate.
     *
     * @param  array<string, int|string|null>  $with
     * @return array<string, int|string|null>
     */
    private static function line(Invoice $invoice, int $account, string $amount, bool $debit, array $with = []): array
    {
        return ['account_id' => $account, 'partner_id' => null, 'cost_center_id' => null, 'description' => null, 'currency_id' => $invoice->currency_id,
            'exchange_rate' => $invoice->exchange_rate, 'debit' => $debit ? $amount : '0.0000', 'credit' => $debit ? '0.0000' : $amount, ...$with];
    }
}
