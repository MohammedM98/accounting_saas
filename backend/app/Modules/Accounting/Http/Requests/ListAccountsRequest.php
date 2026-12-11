<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The list parameters of S2-01 and the account pickers (docs/packages/PK-04.md section 1, conventions
 * C4): 100 a page by default; filter[parent_id] an id or null (the top level); filter[type] one type
 * or a comma list (screens S3, point 19); is_group and is_active 0 or 1; postable and the four
 * exclusions 1 only; usable_currency_id an id (the invoice pickers, decision 104); include=balance with balance_date (Y-m-d) for the balances of PK-05.
 */
final class ListAccountsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Account::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $type = implode('|', array_column(AccountType::cases(), 'value'));
        $flag = [Rule::in(['0', '1'])];
        $only = [Rule::in(['1'])]; // a narrowing filter: 1 or absent, so 0 never reads as its opposite

        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in(['code', '-code', 'name_ar', '-name_ar'])],
            'search' => ['nullable', 'string', 'max:150'],
            'filter' => ['array:parent_id,type,is_group,is_active,currency_id,postable,exclude_reserved,exclude_control,exclude_cash,exclude_system,usable_currency_id'],
            'filter.parent_id' => ['string', 'regex:/^(null|[1-9][0-9]{0,17})\z/'],
            'filter.type' => ['string', "regex:/^({$type})(,({$type}))*\\z/"],
            'filter.is_group' => $flag,
            'filter.is_active' => $flag,
            'filter.currency_id' => ['integer', 'min:1'],
            'filter.postable' => $only,
            'filter.exclude_reserved' => $only,
            'filter.exclude_control' => $only,
            'filter.exclude_cash' => $only,
            'filter.exclude_system' => $only,
            'filter.usable_currency_id' => ['integer', 'min:1'],
            'include' => [Rule::in(['balance'])],
            'balance_date' => ['date_format:Y-m-d'],
        ];
    }

    /**
     * The date of the balances (PK-05): with include=balance and accounts.view only, balance_date or
     * today in the company's time zone; null otherwise, so the list has no balance and no error.
     */
    public function balanceDate(): ?string
    {
        $user = $this->user();
        if ($user === null || $this->validated('include') !== 'balance' || ! $user->can('viewBalances', Account::class)) {
            return null;
        }

        return $this->validated('balance_date') ?? CarbonImmutable::now((string) $user->tenant?->timezone)->format('Y-m-d');
    }

    /** The company's base currency, the list's meta.currency_code. */
    public function currencyCode(): string
    {
        return (string) $this->user()?->tenant?->base_currency_code;
    }
}
