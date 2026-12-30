<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\InvoiceItem;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of an invoice (screens S3-06 part 5): its amounts as four-decimal strings (R-09), and on a booked
 * sales or purchase invoice the quantity on its approved returns and the quantity left to return; null elsewhere.
 *
 * @mixin InvoiceItem
 */
final class InvoiceItemResource extends JsonResource
{
    /** @param  string|null  $returnable  the quantity on no approved return yet, null when the line cannot be returned from */
    public function __construct(InvoiceItem $resource, private readonly ?string $returnable = null)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'line_no' => $this->line_no,
            'description' => $this->description,
            'account' => ['id' => $this->account->id, 'code' => $this->account->code, 'name_ar' => $this->account->name_ar],
            'cost_center' => $this->costCenter ? ['id' => $this->costCenter->id, 'code' => $this->costCenter->code, 'name' => $this->costCenter->name] : null,
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'discount_amount' => $this->discount_amount,
            'tax' => $this->tax ? ['id' => $this->tax->id, 'code' => $this->tax->code, 'name' => $this->tax->name] : null,
            'tax_rate' => $this->tax_rate,
            'line_subtotal' => $this->line_subtotal,
            'tax_amount' => $this->tax_amount,
            'line_total' => $this->line_total,
            'original_item_id' => $this->original_item_id,
            'returned_quantity' => $this->returnable === null ? null : Money::sub($this->quantity, $this->returnable),
            'returnable_quantity' => $this->returnable,
        ];
    }
}
