<?php

namespace App\Modules\Platform\Http\Requests;

use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Queries\PlanList;
use App\Support\Rules\Amount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * S5-07: the list parameters of GET /api/v1/platform/plans (conventions C4), and the plan dialog's body
 * of POST and PUT. The shape only: the code and currency fixed once used and the registration plan are
 * PlanService's.
 */
final class PlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('platform') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        if ($this->isMethod('GET')) {
            return [
                'page' => ['integer', 'min:1'],
                'per_page' => ['integer', 'min:1', 'max:100'],
                'sort' => ['nullable', Rule::in([...PlanList::SORTS, ...array_map(fn (string $s) => "-{$s}", PlanList::SORTS)])],
                'filter' => ['nullable', 'array:is_active'],
                'filter.is_active' => ['nullable', 'boolean'],
            ];
        }
        $plan = $this->route('plan');
        /** @var list<string> $currencies */
        $currencies = config('platform.billing_currencies');
        if ($plan instanceof Plan) {
            $currencies[] = $plan->currency_code; // a used plan keeps its currency after the list changes
        }
        // R-09: zero or more, at most 4 decimals, sent as a string.
        $price = ['required', new Amount, 'not_regex:/^-/'];

        return [
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+\z/',
                Rule::unique('plans', 'code')->ignore($plan instanceof Plan ? $plan->id : null)],
            'name_ar' => ['required', 'string', 'max:100'],
            'price_monthly' => $price,
            'price_yearly' => $price,
            'currency_code' => ['required', 'string', Rule::in($currencies)],
            'max_users' => ['present', 'nullable', 'integer', 'min:1', 'max:65535'],
            'max_branches' => ['present', 'nullable', 'integer', 'min:1', 'max:65535'],
            'trial_days' => ['required', 'integer', 'min:0', 'max:90'],
        ];
    }

    /**
     * The validated list parameters as PlanList reads them.
     *
     * @return array{sort: string, page: int, per_page: int, is_active?: bool}
     */
    public function filters(): array
    {
        $filters = ['sort' => (string) ($this->validated('sort') ?? 'price_monthly'), 'page' => (int) $this->validated('page', 1),
            'per_page' => (int) $this->validated('per_page', 25)];
        $active = $this->validated('filter.is_active');
        if ($active !== null) {
            $filters['is_active'] = (bool) $active;
        }

        return $filters;
    }

    /**
     * The validated body as PlanService takes it.
     *
     * @return array{code: string, name_ar: string, price_monthly: string, price_yearly: string, currency_code: string, max_users: int|null, max_branches: int|null, trial_days: int}
     */
    public function plan(): array
    {
        $v = $this->validated();
        $limit = fn (mixed $value): ?int => $value === null ? null : (int) $value;

        return ['code' => (string) $v['code'], 'name_ar' => (string) $v['name_ar'], 'price_monthly' => (string) $v['price_monthly'],
            'price_yearly' => (string) $v['price_yearly'], 'currency_code' => (string) $v['currency_code'],
            'max_users' => $limit($v['max_users']), 'max_branches' => $limit($v['max_branches']), 'trial_days' => (int) $v['trial_days']];
    }
}
