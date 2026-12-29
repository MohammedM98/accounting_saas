<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Models\Invoice;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A row of S3-05, S3-07 and S3-10 (docs/packages/PK-07.md section 1), from InvoiceList's joined columns, so a page reads
 * no relation. open_balance is null on a draft and a return; base_total too on a draft, whose rate is fixed only at
 * approval; base_open_balance is the open balance at the invoice's own rate; days_overdue counts whole days since the
 * due date, else the invoice date.
 *
 * @mixin Invoice
 */
final class InvoiceListResource extends JsonResource
{
    public function __construct(Invoice $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $open = $this->openBalance();
        $today = (string) $this->getAttribute('today');
        $overdue = $this->isOverdue($today);

        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'number' => $this->number,
            'status' => $this->status->value,
            'invoice_date' => $this->invoice_date->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'partner' => ['id' => $this->partner_id, 'code' => $this->getAttribute('partner_code'), 'name' => $this->getAttribute('partner_name')],
            'currency' => ['id' => $this->currency_id, 'code' => $this->getAttribute('currency_code'), 'decimal_places' => (int) $this->getAttribute('currency_places')],
            'exchange_rate' => $this->exchange_rate,
            'total' => $this->total,
            'paid_amount' => $this->paid_amount,
            'returned_total' => $this->returned_total,
            'open_balance' => $open,
            'base_total' => $this->status === InvoiceStatus::Draft ? null : $this->base_total,
            'base_open_balance' => $open === null ? null : Money::mul($open, $this->exchange_rate, (int) $this->getAttribute('base_places')),
            'is_overdue' => $overdue,
            'days_overdue' => $overdue ? (int) CarbonImmutable::parse(($this->due_date ?? $this->invoice_date)->toDateString())->diffInDays($today) : 0,
            'reference' => $this->reference,
            'original_invoice' => $this->original_invoice_id === null ? null : ['id' => $this->original_invoice_id, 'number' => $this->getAttribute('original_number')],
            'branch' => $this->branch_id === null ? null : ['id' => $this->branch_id, 'name' => $this->getAttribute('branch_name')],
            'created_by' => ['id' => $this->created_by, 'name' => $this->getAttribute('creator_name')],
            'approved_at' => $this->approved_at?->toJSON(),
        ];
    }
}
