<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\AuditLog;
use App\Support\Rules\TenantRules;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The list parameters of S1-13 (conventions C4, decision 73): a required range of whole days in the
 * company's time zone, at most 92 counting both ends; the record's id only with its table.
 */
final class ListAuditLogsRequest extends FormRequest
{
    public const MAX_DAYS = 92;

    /** The values of audit_logs.event (database section 3). */
    public const EVENTS = ['created', 'updated', 'deleted', 'posted', 'reversed', 'approved', 'locked', 'unlocked',
        'closed', 'login', 'login_failed', 'logout', 'exported', 'imported'];

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', AuditLog::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in(['-created_at', 'created_at'])],
            'filter' => ['required', 'array:date_from,date_to,user_id,event,auditable_type,auditable_id'],
            'filter.date_from' => ['required', 'date_format:Y-m-d'],
            'filter.date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:filter.date_from'],
            'filter.user_id' => ['integer', TenantRules::exists('users')],
            'filter.event' => [Rule::in(self::EVENTS)],
            'filter.auditable_type' => ['string', 'max:100', 'regex:/^[a-z_]+\z/'],
            'filter.auditable_id' => ['integer', 'min:1'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->filled('filter.auditable_id') && ! $this->filled('filter.auditable_type')) {
                $validator->errors()->add('filter.auditable_id', __('errors.audit_record_type', [], 'ar'));
            }
            if ($validator->errors()->hasAny(['filter', 'filter.date_from', 'filter.date_to'])) {
                return;
            }
            // Counted on the calendar, both ends included, so a daylight-saving change moves nothing.
            $days = CarbonImmutable::parse((string) $this->input('filter.date_from'), 'UTC')
                ->diffInDays(CarbonImmutable::parse((string) $this->input('filter.date_to'), 'UTC')) + 1;
            if ($days > self::MAX_DAYS) {
                $validator->errors()->add('filter.date_to', __('errors.audit_range', ['days' => self::MAX_DAYS], 'ar'));
            }
        }];
    }

    /**
     * The validated parameters as AuditLogQuery reads them: the range from 00:00 of date_from to 00:00
     * after date_to in the company's time zone, in UTC.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable, sort: string, page: int, per_page: int, user_id?: int, event?: string, auditable_type?: string, auditable_id?: int}
     */
    public function filters(): array
    {
        [$from, $to] = $this->days();
        $filter = (array) $this->validated('filter');

        return array_filter([
            'from' => $from->utc(),
            'to' => $to->addDay()->utc(),
            'sort' => (string) $this->validated('sort', '-created_at'),
            'page' => (int) $this->validated('page', 1),
            'per_page' => (int) $this->validated('per_page', 25),
            'user_id' => isset($filter['user_id']) ? (int) $filter['user_id'] : null,
            'event' => $filter['event'] ?? null,
            'auditable_type' => $filter['auditable_type'] ?? null,
            'auditable_id' => isset($filter['auditable_id']) ? (int) $filter['auditable_id'] : null,
        ], fn ($value) => $value !== null);
    }

    /** @return array{CarbonImmutable, CarbonImmutable} the first and the last day, at 00:00 in the company's time zone */
    private function days(): array
    {
        $timezone = (string) ($this->user()?->tenant->timezone ?? config('app.timezone'));

        return [CarbonImmutable::parse((string) $this->input('filter.date_from'), $timezone)->startOfDay(),
            CarbonImmutable::parse((string) $this->input('filter.date_to'), $timezone)->startOfDay()];
    }
}
