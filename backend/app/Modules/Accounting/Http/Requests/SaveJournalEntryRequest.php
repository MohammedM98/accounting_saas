<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Models\JournalEntry;
use App\Support\Exceptions\ApiException;
use App\Support\Rules\Amount;
use App\Support\Rules\TenantRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The journal entry form of S2-06, for POST and PUT /api/v1/journal-entries. Only these fields reach
 * PostingService::saveDraft (SB-04): type, status, numbers and totals are the service's. The shape is
 * checked here (a Y-m-d date, a description, the Amount rule on each side, the company's rows by
 * id, so another company's id does not exist, R-08); the line rules of LineRules (V-04, V-10, V-13,
 * V-14, V-15's partner, decision 95) and the date's year and period (V-12, R-03) answer from the
 * service, on lines.n.field and entry_date.
 */
final class SaveJournalEntryRequest extends FormRequest
{
    /**
     * Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. A posted
     * entry answers 409 entry_not_draft before its body is read (R-02).
     */
    public function authorize(): bool
    {
        $user = $this->user();
        $entry = $this->route('journalEntry');
        if (! ($user?->can('create', JournalEntry::class) ?? false)) {
            return false;
        }
        if ($entry instanceof JournalEntry && $entry->status !== JournalEntryStatus::Draft) {
            throw new ApiException('entry_not_draft', 409);
        }

        return ! $entry instanceof JournalEntry || $user->can('update', $entry);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', 'bail', TenantRules::exists('branches')],
            'description' => ['required', 'string', 'max:500'],
            'reference' => ['nullable', 'string', 'max:50'],
            // At most 500 lines (LineRules::MAX_LINES), refused before each line is read.
            'lines' => ['required', 'array', 'list', 'max:500'],
            'lines.*' => ['array'],
            'lines.*.account_id' => ['required', 'integer', 'bail', TenantRules::exists('accounts')],
            // A switched-off partner, a partner on the wrong account or none on a control account answer from LineRules (V-15).
            'lines.*.partner_id' => ['nullable', 'integer', 'bail', TenantRules::exists('partners')],
            'lines.*.cost_center_id' => ['nullable', 'integer', 'bail', TenantRules::exists('cost_centers')],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.currency_id' => ['required', 'integer', 'bail', TenantRules::exists('currencies')],
            // The rate's own checks (rate_required, rate_invalid, eight decimals) are LineRules', which knows the base currency.
            'lines.*.exchange_rate' => ['nullable', 'string'],
            'lines.*.debit' => ['nullable', new Amount],
            'lines.*.credit' => ['nullable', new Amount],
        ];
    }

    /** @return array<string, mixed> entry_date, branch_id, description, reference */
    public function head(): array
    {
        return $this->safe()->only(['entry_date', 'branch_id', 'description', 'reference']);
    }

    /** @return list<array<string, mixed>> */
    public function lines(): array
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = $this->validated('lines');

        return $lines;
    }
}
