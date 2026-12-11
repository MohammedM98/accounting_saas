<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Queries\AccountPostings;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Queries\PartnerBalances;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A party of S3-02 (docs/packages/PK-06.md section 1) with its currency, control accounts and base
 * balances as of today (PartnerBalances). has_postings: a booked line names the party, which disables
 * its two accounts in the form (V-17).
 *
 * @mixin Partner
 */
final class PartnerResource extends JsonResource
{
    public function __construct(Partner $resource)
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
            'is_customer' => $this->is_customer,
            'is_supplier' => $this->is_supplier,
            'tax_number' => $this->tax_number,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'currency' => $this->currency ? ['id' => $this->currency->id, 'code' => $this->currency->code] : null,
            'receivable_account' => self::account($this->receivableAccount),
            'payable_account' => self::account($this->payableAccount),
            'credit_limit' => $this->credit_limit,
            'payment_terms_days' => $this->payment_terms_days,
            'notes' => $this->notes,
            'is_active' => $this->is_active,
            ...app(PartnerBalances::class)->forPartner($this->resource),
            'has_postings' => AccountPostings::booked()->where('journal_lines.partner_id', $this->id)->exists(),
        ];
    }

    /** @return array{id: int, code: string, name_ar: string}|null */
    private static function account(?Account $account): ?array
    {
        return $account ? ['id' => $account->id, 'code' => $account->code, 'name_ar' => $account->name_ar] : null;
    }
}
