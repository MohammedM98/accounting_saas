<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Support\Rules\TenantRules;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator as Validation;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The parameters of S2-09 (GET /api/v1/reports/general-ledger and its export): the account and the
 * range required, the range at most 366 days counting both ends (screens S2, point 9); the account,
 * branch and cost center the company's rows by id, so another company's id is validation_failed on its
 * field (gate G3), as is the partner of filter[partner_id] (PK-06). 100 lines a page at most. The export
 * takes format (xlsx, pdf) and no page.
 */
final class GeneralLedgerRequest extends FormRequest
{
    /** The longest range, both ends counted. */
    public const MAX_DAYS = 366;

    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('reports') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $export = $this->routeIs('reports.general-ledger.export');

        return [
            'format' => $export ? ['required', Rule::in(['xlsx', 'pdf'])] : ['prohibited'],
            'page' => $export ? ['prohibited'] : ['integer', 'min:1', 'max:100000'], // so the offset never overflows
            'per_page' => $export ? ['prohibited'] : ['integer', 'min:1', 'max:100'],
            'filter' => ['required', 'array:account_id,date_from,date_to,branch_id,cost_center_id,partner_id'],
            'filter.account_id' => ['required', 'integer', 'bail', TenantRules::exists('accounts')],
            'filter.date_from' => ['required', 'date_format:Y-m-d'],
            // Compared with date_from only when that is a date itself, so a bad date_from answers on its own field alone.
            'filter.date_to' => ['required', 'date_format:Y-m-d', Rule::when(Validation::make($this->only('filter.date_from'),
                ['filter.date_from' => ['required', 'date_format:Y-m-d']])->passes(), 'after_or_equal:filter.date_from')],
            'filter.branch_id' => ['nullable', 'integer', 'bail', TenantRules::exists('branches')],
            'filter.cost_center_id' => ['nullable', 'integer', 'bail', TenantRules::exists('cost_centers')],
            'filter.partner_id' => ['nullable', 'integer', 'bail', TenantRules::exists('partners')],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['filter', 'filter.date_from', 'filter.date_to'])) {
                return;
            }
            // Counted on the calendar, both ends included, as the audit log's range.
            $days = CarbonImmutable::parse((string) $this->input('filter.date_from'), 'UTC')
                ->diffInDays(CarbonImmutable::parse((string) $this->input('filter.date_to'), 'UTC')) + 1;
            if ($days > self::MAX_DAYS) {
                $validator->errors()->add('filter.date_to', __('errors.audit_range', ['days' => self::MAX_DAYS], 'ar'));
            }
        }];
    }

    /** @return array{account_id: int, date_from: string, date_to: string, branch_id: ?int, cost_center_id: ?int, partner_id: ?int, page: int, per_page: int} */
    public function filters(): array
    {
        $id = fn (string $key): ?int => filled($value = $this->validated($key)) ? (int) $value : null;

        return ['account_id' => (int) $this->validated('filter.account_id'), 'date_from' => (string) $this->validated('filter.date_from'),
            'date_to' => (string) $this->validated('filter.date_to'), 'branch_id' => $id('filter.branch_id'),
            'cost_center_id' => $id('filter.cost_center_id'), 'partner_id' => $id('filter.partner_id'), 'page' => $id('page') ?? 1, 'per_page' => $id('per_page') ?? 100];
    }

    /** The file's format, on the export. */
    public function fileFormat(): string
    {
        return (string) $this->validated('format');
    }
}
