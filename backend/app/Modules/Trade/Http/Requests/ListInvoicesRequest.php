<?php

namespace App\Modules\Trade\Http\Requests;

use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Queries\InvoiceList;
use App\Support\Rules\TenantRules;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The list parameters of S3-05, S3-07 and S3-10 (GET /api/v1/invoices): filter[type] is required, newest date first by
 * default (oldest due date first with filter[open]), 25 a page. The party, branch, currency and original filters are the
 * company's rows by id, so another company's id is validation_failed on its field (gate G3); an empty filter is no
 * filter. filter[status] is one state or a comma list, filter[ids] the bulk bar's ticked rows, at most a page.
 * ExportInvoicesRequest extends it with the format.
 */
class ListInvoicesRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Invoice::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $sorts = array_merge(...array_map(fn (string $sort) => [$sort, "-{$sort}"], InvoiceList::SORTS));
        $status = implode('|', array_column(InvoiceStatus::cases(), 'value'));
        $id = fn (string $table) => ['nullable', 'integer', 'bail', TenantRules::exists($table)];

        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => ['nullable', Rule::in($sorts)],
            'search' => ['nullable', 'string', 'max:100'],
            'filter' => ['array:type,status,partner_id,branch_id,currency_id,date_from,date_to,overdue,open,original_invoice_id,ids'],
            'filter.type' => ['required', Rule::enum(InvoiceType::class)],
            'filter.status' => ['nullable', 'string', "regex:/^({$status})(,({$status}))*\\z/"],
            'filter.partner_id' => $id('partners'),
            'filter.branch_id' => $id('branches'),
            'filter.currency_id' => $id('currencies'),
            'filter.original_invoice_id' => $id('invoices'),
            'filter.date_from' => ['nullable', 'date_format:Y-m-d'],
            // Compared with date_from only when that is a date itself, so a bad date_from answers on its own field alone.
            'filter.date_to' => ['nullable', 'date_format:Y-m-d', Rule::when(Validator::make($this->only('filter.date_from'),
                ['filter.date_from' => ['nullable', 'required', 'date_format:Y-m-d']])->passes(), 'after_or_equal:filter.date_from')],
            'filter.overdue' => ['nullable', Rule::in(['1'])],
            'filter.open' => ['nullable', Rule::in(['1'])],
            'filter.ids' => ['nullable', 'array', 'max:100'],
            'filter.ids.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * The filters, and the company's today in its time zone, which overdue and the strip's figures as of today read.
     *
     * @return array{date: string, sort: ?string, page: int, per_page: int, search: ?string, type: string, status: ?list<string>, partner_id: ?int, branch_id: ?int, currency_id: ?int, original_invoice_id: ?int, date_from: ?string, date_to: ?string, overdue: bool, open: bool, ids: ?list<int>}
     */
    public function filters(): array
    {
        $text = fn (string $key): ?string => filled($value = $this->validated($key)) ? (string) $value : null;
        $id = fn (string $key): ?int => filled($value = $this->validated($key)) ? (int) $value : null;
        $ids = $this->validated('filter.ids');
        $status = $text('filter.status');

        return ['date' => CarbonImmutable::now((string) $this->user()?->tenant?->timezone)->toDateString(), 'sort' => $text('sort'),
            'page' => $id('page') ?? 1, 'per_page' => $id('per_page') ?? 25, 'search' => $text('search'), 'type' => (string) $text('filter.type'),
            'status' => $status === null ? null : explode(',', $status), 'partner_id' => $id('filter.partner_id'), 'branch_id' => $id('filter.branch_id'),
            'currency_id' => $id('filter.currency_id'), 'original_invoice_id' => $id('filter.original_invoice_id'),
            'date_from' => $text('filter.date_from'), 'date_to' => $text('filter.date_to'),
            'overdue' => $text('filter.overdue') === '1', 'open' => $text('filter.open') === '1',
            'ids' => filled($ids) ? array_values(array_map(intval(...), (array) $ids)) : null];
    }
}
