<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Rules\RateDateFree;
use App\Modules\Accounting\Rules\RateNotBase;
use App\Modules\Accounting\Rules\RateValue;
use App\Modules\Core\Models\User;
use App\Support\Rules\TenantRules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The new-rate form of S2-03. Only these fields reach ExchangeRateService (SB-04): created_by is the
 * signed-in user. V-08: a currency of the company that is not the base currency (rate_invalid), one
 * rate per currency and date (rate_date_taken), a rate above zero with up to eight decimals
 * (rate_invalid). A switched-off currency keeps its rates and may get new ones.
 */
final class StoreExchangeRateRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('manage', ExchangeRate::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'currency_id' => ['required', 'integer', 'bail', TenantRules::exists('currencies'), new RateNotBase],
            ...self::fields($this->input('currency_id')),
        ];
    }

    /** The signed-in user, who enters the rate (created_by). */
    public function author(): User
    {
        return $this->user() ?? throw new AuthorizationException;
    }

    /**
     * The date and the rate of a rate of the currency $currencyId; $ignore is the rate being edited.
     *
     * @return array<string, mixed>
     */
    public static function fields(mixed $currencyId, ?int $ignore = null): array
    {
        return [
            'rate_date' => ['required', 'date_format:Y-m-d', 'bail', new RateDateFree($currencyId, $ignore)],
            'rate' => ['required', new RateValue],
        ];
    }
}
