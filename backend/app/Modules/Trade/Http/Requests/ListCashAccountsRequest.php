<?php

namespace App\Modules\Trade\Http\Requests;

use App\Modules\Trade\Enums\CashAccountType;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Queries\CashAccountList;
use App\Support\Rules\TenantRules;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The list parameters of S3-04 and the cash-account pickers (GET /api/v1/cash-accounts): boxes first,
 * then by name, 25 a page. The currency and branch filters are the company's rows by id, so another
 * company's id is validation_failed on its field (gate G3); an empty filter is no filter. include=balance
 * gives the balances and the strip to cash-accounts.manage only; the pickers' users get neither, nor the order by balance.
 */
final class ListCashAccountsRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', CashAccount::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $sorts = array_merge(...array_map(fn (string $sort) => [$sort, "-{$sort}"], CashAccountList::SORTS));

        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in($sorts)],
            'search' => ['nullable', 'string', 'max:100'],
            'include' => ['nullable', Rule::in(['balance'])],
            'filter' => ['array:type,currency_id,branch_id,is_active'],
            'filter.type' => ['nullable', Rule::enum(CashAccountType::class)],
            'filter.currency_id' => ['nullable', 'integer', 'bail', TenantRules::exists('currencies')],
            'filter.branch_id' => ['nullable', 'integer', 'bail', TenantRules::exists('branches')],
            'filter.is_active' => ['nullable', Rule::in(['0', '1'])],
        ];
    }

    /**
     * The filters, and the date of the balances: today in the company's time zone (as of today). The
     * balances only for a user who may see them, whatever include asks.
     *
     * @return array{date: string, sort: string, page: int, per_page: int, include_balance: bool, search: ?string, type: ?string, currency_id: ?int, branch_id: ?int, is_active: ?bool}
     */
    public function filters(): array
    {
        $text = fn (string $key): ?string => filled($value = $this->validated($key)) ? (string) $value : null;
        $id = fn (string $key): ?int => filled($value = $this->validated($key)) ? (int) $value : null;
        $active = $text('filter.is_active');
        $balances = $this->user()?->can('manage', CashAccount::class) ?? false;
        // A picker's user gets no balance, so no order by it either: the default order instead.
        $sort = $text('sort') ?? 'type';
        $sort = ! $balances && ltrim($sort, '-') === 'balance' ? 'type' : $sort;

        return ['date' => CarbonImmutable::now((string) $this->user()?->tenant?->timezone)->format('Y-m-d'), 'sort' => $sort,
            'page' => $id('page') ?? 1, 'per_page' => $id('per_page') ?? 25,
            'include_balance' => $text('include') === 'balance' && $balances,
            'search' => $text('search'), 'type' => $text('filter.type'), 'currency_id' => $id('filter.currency_id'),
            'branch_id' => $id('filter.branch_id'), 'is_active' => $active === null ? null : $active === '1'];
    }
}
