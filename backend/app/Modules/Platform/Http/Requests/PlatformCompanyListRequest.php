<?php

namespace App\Modules\Platform\Http\Requests;

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Platform\Enums\SubscriptionStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The list parameters of S5-05 (conventions C4; screens S5-05 part 5), for the list and its export;
 * the export also takes format=xlsx and no page.
 */
final class PlatformCompanyListRequest extends FormRequest
{
    public const SORTS = ['created_at', 'name', 'ends_at', 'last_login_at'];

    public function authorize(): bool
    {
        return $this->user()?->can('platform') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $export = $this->is('api/v1/platform/companies/export');

        return [
            'format' => [Rule::requiredIf($export), Rule::prohibitedIf(! $export), Rule::in(['xlsx'])],
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => ['nullable', Rule::in([...self::SORTS, ...array_map(fn (string $s) => "-{$s}", self::SORTS)])],
            'search' => ['nullable', 'string', 'max:100'],
            'filter' => ['nullable', 'array:subscription_status,plan_id,status,ends_within,ids'],
            'filter.subscription_status' => ['nullable', Rule::enum(SubscriptionStatus::class)],
            'filter.plan_id' => ['nullable', 'integer', Rule::exists('plans', 'id')],
            'filter.status' => ['nullable', Rule::enum(TenantStatus::class)],
            'filter.ends_within' => ['nullable', 'integer', 'min:1', 'max:366'],
            'filter.ids' => ['array', 'max:10000'],
            'filter.ids.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * The validated parameters as CompanyList reads them.
     *
     * @return array{sort: string, page: int, per_page: int, search?: string, subscription_status?: string, plan_id?: int, status?: string, ends_within?: int, ids?: list<int>}
     */
    public function filters(): array
    {
        $filter = (array) $this->validated('filter');
        $filters = ['sort' => (string) ($this->validated('sort') ?? '-created_at'), 'page' => (int) $this->validated('page', 1),
            'per_page' => (int) $this->validated('per_page', 25)];
        if ((string) $this->validated('search') !== '') {
            $filters['search'] = (string) $this->validated('search');
        }
        foreach (['subscription_status', 'status'] as $key) {
            if (isset($filter[$key])) {
                $filters[$key] = (string) $filter[$key];
            }
        }
        foreach (['plan_id', 'ends_within'] as $key) {
            if (isset($filter[$key])) {
                $filters[$key] = (int) $filter[$key];
            }
        }
        if (isset($filter['ids'])) {
            $filters['ids'] = array_values(array_map(intval(...), (array) $filter['ids']));
        }

        return $filters;
    }
}
