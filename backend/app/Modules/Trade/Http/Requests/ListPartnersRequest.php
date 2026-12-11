<?php

namespace App\Modules\Trade\Http\Requests;

use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Queries\PartnerList;
use App\Support\Rules\TenantRules;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The list parameters of S3-01 and the partner pickers (GET /api/v1/partners): by name by default, 25 a
 * page. The currency and control-account filters are the company's rows by id, so another company's
 * id is validation_failed on its field (gate G3); an empty filter is no filter. filter[ids] is the bulk
 * bar's ticked rows, at most a page. ExportPartnersRequest extends it with the format.
 */
class ListPartnersRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Partner::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $sorts = array_merge(...array_map(fn (string $sort) => [$sort, "-{$sort}"], PartnerList::SORTS));

        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in($sorts)],
            'search' => ['nullable', 'string', 'max:100'],
            'include' => ['nullable', Rule::in(['balance'])],
            'filter' => ['array:kind,is_active,currency_id,over_limit,control_account_id,ids'],
            'filter.kind' => ['nullable', Rule::in(['customer', 'supplier'])],
            'filter.is_active' => ['nullable', Rule::in(['0', '1'])],
            'filter.currency_id' => ['nullable', 'integer', 'bail', TenantRules::exists('currencies')],
            'filter.over_limit' => ['nullable', Rule::in(['1'])],
            'filter.control_account_id' => ['nullable', 'integer', 'bail', TenantRules::exists('accounts')],
            'filter.ids' => ['nullable', 'array', 'max:100'],
            'filter.ids.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * The filters, and the date of the balances: today in the company's time zone (screens S3 1.1, as of today), read
     * here as ListAccountsRequest reads it, so the list's own queries hold no read of the company.
     *
     * @return array{date: string, sort: string, page: int, per_page: int, include_balance: bool, search: ?string, kind: ?string, is_active: ?bool, currency_id: ?int, over_limit: bool, control_account_id: ?int, ids: ?list<int>}
     */
    public function filters(): array
    {
        $text = fn (string $key): ?string => filled($value = $this->validated($key)) ? (string) $value : null;
        $id = fn (string $key): ?int => filled($value = $this->validated($key)) ? (int) $value : null;
        $ids = $this->validated('filter.ids');

        return ['date' => CarbonImmutable::now((string) $this->user()?->tenant?->timezone)->format('Y-m-d'), 'sort' => $text('sort') ?? 'name', 'page' => $id('page') ?? 1, 'per_page' => $id('per_page') ?? 25,
            'include_balance' => $text('include') === 'balance', 'search' => $text('search'), 'kind' => $text('filter.kind'),
            'is_active' => ($active = $text('filter.is_active')) === null ? null : $active === '1',
            'currency_id' => $id('filter.currency_id'), 'over_limit' => $text('filter.over_limit') === '1',
            'control_account_id' => $id('filter.control_account_id'),
            'ids' => filled($ids) ? array_values(array_map(intval(...), (array) $ids)) : null];
    }
}
