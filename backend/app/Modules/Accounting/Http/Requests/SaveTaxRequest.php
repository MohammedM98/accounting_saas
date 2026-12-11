<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Rules\TaxAccount;
use App\Support\Rules\Percent;
use App\Support\Rules\TenantRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The dialog of S3-03, for a new tax (POST) and an existing one (PUT, its own code kept). Only these
 * fields reach TaxService (SB-04): is_active has its own routes. V-18: the rate through Percent
 * (tax_rate_invalid), each account through TaxAccount (tax_account_invalid) once it exists in the
 * company; a code taken in the company is validation_failed (screens S3, point 3).
 */
final class SaveTaxRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Tax::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $tax = $this->route('tax');

        return [
            'code' => ['required', 'string', 'max:20', TenantRules::unique('taxes', $tax instanceof Tax ? $tax->id : null)],
            'name' => ['required', 'string', 'max:100'],
            'rate' => ['required', new Percent],
            'sales_account_id' => ['required', 'integer', 'bail', TenantRules::exists('accounts'), new TaxAccount(AccountType::Liability)],
            'purchase_account_id' => ['required', 'integer', 'bail', TenantRules::exists('accounts'), new TaxAccount(AccountType::Asset)],
        ];
    }
}
