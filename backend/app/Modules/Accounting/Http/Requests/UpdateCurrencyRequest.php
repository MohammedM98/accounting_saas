<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\Currency;
use Illuminate\Foundation\Http\FormRequest;

/** The form of S2-03 for an existing currency: its names only; the code and the places never change (screens S2, point 5). */
final class UpdateCurrencyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Currency::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::names();
    }

    /**
     * The names of a currency, on both forms.
     *
     * @return array<string, list<string>>
     */
    public static function names(): array
    {
        return [
            'name_ar' => ['required', 'string', 'max:50'],
            'name_en' => ['required', 'string', 'max:50'],
            'symbol' => ['required', 'string', 'max:10'],
        ];
    }
}
