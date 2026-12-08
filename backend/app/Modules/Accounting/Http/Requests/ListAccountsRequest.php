<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The list parameters of S2-01 and the account pickers (docs/packages/PK-04.md section 1, conventions
 * C4): 100 a page by default; filter[parent_id] an id or null (the top level); filter[type] one type
 * or a comma list (screens S3, point 19); the flags 0 or 1.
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

        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in(['code', '-code', 'name_ar', '-name_ar'])],
            'search' => ['nullable', 'string', 'max:150'],
            'filter' => ['array:parent_id,type,is_group,is_active,currency_id,postable,exclude_reserved,exclude_control'],
            'filter.parent_id' => ['string', 'regex:/^(null|[1-9][0-9]{0,18})\z/'],
            'filter.type' => ['string', "regex:/^({$type})(,({$type}))*\\z/"],
            'filter.is_group' => $flag,
            'filter.is_active' => $flag,
            'filter.currency_id' => ['integer', 'min:1'],
            'filter.postable' => $flag,
            'filter.exclude_reserved' => $flag,
            'filter.exclude_control' => $flag,
        ];
    }

    /** The company's base currency, the list's meta.currency_code. */
    public function currencyCode(): string
    {
        return (string) $this->user()?->tenant?->base_currency_code;
    }
}
