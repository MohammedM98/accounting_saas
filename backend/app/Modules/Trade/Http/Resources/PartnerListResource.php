<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\Partner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A row of S3-01 and of the partner pickers (docs/packages/PK-06.md section 1), from PartnerList's
 * joined columns, so a page reads no relation; the balances when the list asked for them.
 *
 * @mixin Partner
 */
final class PartnerListResource extends JsonResource
{
    public function __construct(Partner $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $joined = fn (string $key, string $prefix) => $this->{$key} === null ? null
            : ['id' => $this->{$key}, 'code' => $this->getAttribute("{$prefix}_code"), 'name_ar' => $this->getAttribute("{$prefix}_name")];
        $balances = array_key_exists('over_limit', $this->resource->getAttributes())
            ? $this->resource->only(['receivable_balance', 'receivable_side', 'payable_balance', 'payable_side', 'over_limit']) : [];

        return [...[
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'is_customer' => $this->is_customer,
            'is_supplier' => $this->is_supplier,
            'tax_number' => $this->tax_number,
            'phone' => $this->phone,
            'email' => $this->email,
            'currency' => $this->currency_id === null ? null : ['id' => $this->currency_id, 'code' => $this->getAttribute('currency_code')],
            'receivable_account' => $joined('receivable_account_id', 'receivable_account'),
            'payable_account' => $joined('payable_account_id', 'payable_account'),
            'credit_limit' => $this->credit_limit,
            'payment_terms_days' => $this->payment_terms_days,
            'is_active' => $this->is_active,
        ], ...$balances];
    }
}
