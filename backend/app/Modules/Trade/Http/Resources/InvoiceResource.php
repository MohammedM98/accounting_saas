<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Core\Models\User;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Services\ReturnLines;
use App\Support\AmountInWords;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One invoice or return as GET /api/v1/invoices/{id} answers it (screens S3-06 part 5): money as
 * four-decimal strings (R-09), open_balance and is_overdue calculated (screens S3 point 9), `can` from
 * InvoicePolicy, the items with their returned quantities, and the returns naming it; total_in_words for
 * the print, null on a draft (S3-09 part 5). allocations[] comes with PK-08.
 *
 * @mixin Invoice
 */
final class InvoiceResource extends JsonResource
{
    public function __construct(Invoice $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();
        // What is left of each line, on a sales or purchase invoice past draft only.
        $returnable = $this->type->isReturn() || $this->status === InvoiceStatus::Draft ? [] : app(ReturnLines::class)->returnable($this->resource);

        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'number' => $this->number,
            'status' => $this->status->value,
            'invoice_date' => $this->invoice_date->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'branch' => $this->branch ? ['id' => $this->branch->id, 'name' => $this->branch->name] : null,
            'partner' => ['id' => $this->partner->id, 'code' => $this->partner->code, 'name' => $this->partner->name,
                'tax_number' => $this->partner->tax_number, 'address' => $this->partner->address, 'phone' => $this->partner->phone],
            'currency' => ['id' => $this->currency->id, 'code' => $this->currency->code, 'decimal_places' => $this->currency->decimal_places],
            'exchange_rate' => $this->exchange_rate,
            'prices_include_tax' => $this->prices_include_tax,
            'reference' => $this->reference,
            'notes' => $this->notes,
            'subtotal' => $this->subtotal,
            'discount_total' => $this->discount_total,
            'tax_total' => $this->tax_total,
            'total' => $this->total,
            'total_in_words' => $this->status === InvoiceStatus::Draft ? null : AmountInWords::ar($this->total, $this->currency->code),
            'base_total' => $this->base_total,
            'paid_amount' => $this->paid_amount,
            'returned_total' => $this->returned_total,
            'open_balance' => $this->openBalance(),
            'is_overdue' => $this->isOverdue(CarbonImmutable::now((string) $user->tenant?->timezone)->toDateString()),
            'original_invoice' => $this->originalInvoice ? ['id' => $this->originalInvoice->id, 'number' => $this->originalInvoice->number,
                'invoice_date' => $this->originalInvoice->invoice_date->toDateString()] : null,
            'journal_entry' => $this->journalEntry ? ['id' => $this->journalEntry->id, 'number' => $this->journalEntry->number] : null,
            'created_by' => ['id' => $this->created_by, 'name' => $this->creator->name],
            'approved_by' => $this->approver ? ['id' => $this->approver->id, 'name' => $this->approver->name] : null,
            'approved_at' => $this->approved_at?->toJSON(),
            'can' => [
                'update' => $user->can('update', $this->resource),
                'approve' => $user->can('approve', $this->resource),
                'delete' => $user->can('delete', $this->resource),
                'return' => $user->can('return', [$this->resource, $returnable]),
                'settle' => $user->can('settle', $this->resource),
            ],
            'items' => $this->items->map(fn (InvoiceItem $item) => new InvoiceItemResource($item, $returnable[$item->id] ?? null))->all(),
            'returns' => $this->returns->map(fn (Invoice $return) => ['id' => $return->id, 'number' => $return->number,
                'invoice_date' => $return->invoice_date->toDateString(), 'total' => $return->total, 'status' => $return->status->value])->all(),
        ];
    }
}
