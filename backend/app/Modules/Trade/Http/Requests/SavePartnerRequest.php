<?php

namespace App\Modules\Trade\Http\Requests;

use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Rules\PartnerCodeFree;
use App\Modules\Trade\Rules\PartnerKindRequired;
use App\Support\Money;
use App\Support\Rules\Amount;
use App\Support\Rules\TenantRules;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The form of S3-02, for a new party (POST) and an existing one (PUT, its own code kept). Only these
 * fields reach PartnerService (SB-04): is_active has its own routes. V-17: the code through
 * PartnerCodeFree, one kind through PartnerKindRequired. The fields of a kind that is off are dropped
 * before the rules and stored empty (decision 103); an empty optional text is null (the global
 * ConvertEmptyStringsToNull). The currency is an active one of the company, or the party's own; the
 * control accounts exist in the company here, and the rest of their checks run in PartnerService
 * under a lock of each account.
 */
final class SavePartnerRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Partner::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (! PartnerKindRequired::on($this->input('is_customer'))) {
            $this->merge(['receivable_account_id' => null, 'credit_limit' => null]);
        }
        if (! PartnerKindRequired::on($this->input('is_supplier'))) {
            $this->merge(['payable_account_id' => null]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $partner = $this->route('partner');
        $own = $partner instanceof Partner ? $partner : null;

        return [
            'code' => ['required', 'string', 'max:20', new PartnerCodeFree($own?->id)],
            'name' => ['required', 'string', 'max:150'],
            'is_customer' => ['required', 'boolean', 'bail', new PartnerKindRequired],
            'is_supplier' => ['required', 'boolean'],
            'tax_number' => ['nullable', 'string', 'max:30'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'string', 'email', 'max:191'],
            'address' => ['nullable', 'string', 'max:500'],
            'currency_id' => ['nullable', 'integer', 'bail', TenantRules::exists('currencies')
                ->where(fn ($q) => $q->where('is_active', true)->when($own?->currency_id, fn ($q, int $id) => $q->orWhere('id', $id)))],
            'receivable_account_id' => ['nullable', 'integer', TenantRules::exists('accounts')],
            'payable_account_id' => ['nullable', 'integer', TenantRules::exists('accounts')],
            'credit_limit' => ['nullable', 'bail', new Amount, function (string $attribute, mixed $value, Closure $fail): void {
                if (Money::compare((string) $value, '0') < 0) {
                    $fail('validation.min.numeric')->translate(['min' => '0']);
                }
            }],
            'payment_terms_days' => ['nullable', 'integer', 'between:0,365'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
