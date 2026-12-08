<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Support\Rules\TenantRules;
use Illuminate\Foundation\Http\FormRequest;

/** The question of a document form (S2-03 API part): the latest rate of a currency of the company on or before a date. */
final class LatestRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('latest', ExchangeRate::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'currency_id' => ['required', 'integer', 'bail', TenantRules::exists('currencies')],
            'date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function currency(): Currency
    {
        return Currency::query()->findOrFail((int) $this->validated('currency_id'));
    }
}
