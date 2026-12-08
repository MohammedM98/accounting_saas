<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\ExchangeRate;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The edit-rate form of S2-03: the date and the rate, under V-08 as on creation; the currency never
 * changes. Lines already posted keep their own copy of the rate (R-06).
 */
final class UpdateExchangeRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', ExchangeRate::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rate = $this->route('exchangeRate');

        return $rate instanceof ExchangeRate ? StoreExchangeRateRequest::fields($rate->currency_id, $rate->id) : StoreExchangeRateRequest::fields(null);
    }
}
