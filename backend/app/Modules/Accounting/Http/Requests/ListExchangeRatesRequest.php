<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\ExchangeRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The list parameters of the rates pane of S2-03 (conventions C4): one currency, required; a date
 * range; newest first by default; 25 a page. A currency of another company lists nothing (R-08).
 */
final class ListExchangeRatesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', ExchangeRate::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in(['rate_date', '-rate_date'])],
            'filter' => ['required', 'array:currency_id,date_from,date_to'],
            'filter.currency_id' => ['required', 'integer', 'min:1'],
            'filter.date_from' => ['date_format:Y-m-d'],
            // Compared with date_from only when that is a date itself, so a bad date_from answers on its own field alone.
            'filter.date_to' => ['date_format:Y-m-d', Rule::when(Validator::make($this->only('filter.date_from'),
                ['filter.date_from' => ['required', 'date_format:Y-m-d']])->passes(), 'after_or_equal:filter.date_from')],
        ];
    }
}
