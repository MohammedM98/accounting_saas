<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Queries\JournalEntryList;
use App\Support\Rules\TenantRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The list parameters of S2-05 (GET /api/v1/journal-entries): newest date first by default, 25 a
 * page. The account and branch filters are the company's rows by id, so another company's id is
 * validation_failed on its field (gate G3); an empty filter is no filter. filter[partner_id] keeps the
 * entries with a line naming the party (PK-06). ExportJournalEntriesRequest extends it with the format.
 */
class ListJournalEntriesRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', JournalEntry::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $sorts = array_merge(...array_map(fn (string $sort) => [$sort, "-{$sort}"], JournalEntryList::SORTS));

        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in($sorts)],
            'search' => ['nullable', 'string', 'max:100'],
            'filter' => ['array:status,type,branch_id,account_id,partner_id,date_from,date_to'],
            'filter.status' => ['nullable', Rule::enum(JournalEntryStatus::class)],
            'filter.type' => ['nullable', Rule::enum(JournalEntryType::class)],
            'filter.branch_id' => ['nullable', 'integer', 'bail', TenantRules::exists('branches')],
            'filter.account_id' => ['nullable', 'integer', 'bail', TenantRules::exists('accounts')],
            'filter.partner_id' => ['nullable', 'integer', 'bail', TenantRules::exists('partners')],
            'filter.date_from' => ['nullable', 'date_format:Y-m-d'],
            // Compared with date_from only when that is a date itself, so a bad date_from answers on its own field alone.
            'filter.date_to' => ['nullable', 'date_format:Y-m-d', Rule::when(Validator::make($this->only('filter.date_from'),
                ['filter.date_from' => ['nullable', 'required', 'date_format:Y-m-d']])->passes(), 'after_or_equal:filter.date_from')],
        ];
    }

    /** @return array{sort: string, page: int, per_page: int, search: ?string, status: ?string, type: ?string, branch_id: ?int, account_id: ?int, partner_id: ?int, date_from: ?string, date_to: ?string} */
    public function filters(): array
    {
        $text = fn (string $key): ?string => filled($value = $this->validated($key)) ? (string) $value : null;
        $id = fn (string $key): ?int => filled($value = $this->validated($key)) ? (int) $value : null;

        return ['sort' => $text('sort') ?? '-entry_date', 'page' => $id('page') ?? 1, 'per_page' => $id('per_page') ?? 25,
            'search' => $text('search'), 'status' => $text('filter.status'), 'type' => $text('filter.type'),
            'branch_id' => $id('filter.branch_id'), 'account_id' => $id('filter.account_id'), 'partner_id' => $id('filter.partner_id'),
            'date_from' => $text('filter.date_from'), 'date_to' => $text('filter.date_to')];
    }
}
