<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Tax;
use App\Support\Exceptions\ApiException;
use App\Support\ReferenceGuard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A tax of S3-03 (docs/packages/PK-06.md section 1) with its two accounts. is_default_sales and
 * is_default_purchase say whether S1-12's settings name it (set by TaxList::markDefaults); in_use whether any row points at it
 * (ReferenceGuard: an invoice line from PK-07 on), which hides "حذف".
 *
 * @mixin Tax
 */
final class TaxResource extends JsonResource
{
    public function __construct(Tax $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'rate' => $this->rate,
            'sales_account' => self::account($this->salesAccount),
            'purchase_account' => self::account($this->purchaseAccount),
            'is_active' => $this->is_active,
            'is_default_sales' => $this->getAttribute('is_default_sales') === true,
            'is_default_purchase' => $this->getAttribute('is_default_purchase') === true,
            'in_use' => $this->inUse(),
        ];
    }

    /** @return array{id: int, code: string, name_ar: string}|null */
    private static function account(?Account $account): ?array
    {
        return $account ? ['id' => $account->id, 'code' => $account->code, 'name_ar' => $account->name_ar] : null;
    }

    private function inUse(): bool
    {
        try {
            app(ReferenceGuard::class)->assertUnused($this->resource);

            return false;
        } catch (ApiException) {
            return true;
        }
    }
}
