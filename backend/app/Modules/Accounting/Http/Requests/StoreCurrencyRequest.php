<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\Currency;
use App\Support\Rules\TenantRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The form of S2-03 for a new currency. Only these fields reach CurrencyService (SB-04): is_base
 * follows the company's settings and is_active has its own routes. The code is three capital letters
 * (ISO 4217) unique in the company, answering validation_failed when taken (screens S2, point 4); the
 * places are 0 to 4 (conventions C2); the limits are the columns'.
 */
final class StoreCurrencyRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Currency::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'bail', 'regex:/^[A-Z]{3}\z/', TenantRules::unique('currencies')],
            'decimal_places' => ['required', 'numeric', 'integer', 'between:0,4'], // numeric first: integer alone takes true as 1
            ...UpdateCurrencyRequest::names(),
        ];
    }
}
