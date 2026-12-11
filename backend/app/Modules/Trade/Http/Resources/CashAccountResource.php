<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\CashAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A cash box or bank of S3-04 and of the cash-account pickers (docs/packages/PK-06.md section 1), as
 * CashAccountList::decorate left it: in_use always, balance (in its currency) only when it was asked for
 * and allowed.
 *
 * @mixin CashAccount
 */
final class CashAccountResource extends JsonResource
{
    public function __construct(CashAccount $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $balance = array_key_exists('balance', $this->resource->getAttributes()) ? ['balance' => $this->resource->getAttribute('balance')] : [];

        return [...[
            'id' => $this->id,
            'type' => $this->type->value,
            'name' => $this->name,
            'branch' => $this->branch ? ['id' => $this->branch->id, 'name' => $this->branch->name] : null,
            'account' => ['id' => $this->account->id, 'code' => $this->account->code, 'name_ar' => $this->account->name_ar],
            'currency' => ['id' => $this->currency->id, 'code' => $this->currency->code, 'decimal_places' => $this->currency->decimal_places],
            'bank_name' => $this->bank_name,
            'bank_branch' => $this->bank_branch,
            'account_number' => $this->account_number,
            'iban' => $this->iban,
            'is_active' => $this->is_active,
            'in_use' => (bool) $this->resource->getAttribute('in_use'),
        ], ...$balance];
    }
}
