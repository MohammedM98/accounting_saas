<?php

namespace App\Modules\Core\Queries;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Core\Models\Permission;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use BackedEnum;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The audit log of S1-13 for the current company (R-08): one page of rows with the acting user's name,
 * then the label of each record with one query per table on the page (and one per related table a label reads), never one per row; a count, the
 * page and one query per table in all.
 */
final class AuditLogQuery
{
    /**
     * Table => the model that reads it and the columns of its label, joined by '-' (decision 73); a
     * date column is written Y-m-d (decision 81). Each later package adds its tables (a document: its
     * number).
     *
     * @var array<string, array{class-string<Model>, list<string>}>
     */
    public const LABELS = [
        'tenants' => [Tenant::class, ['name']],
        'currencies' => [Currency::class, ['code']],
        'branches' => [Branch::class, ['name']],
        'roles' => [Role::class, ['name_ar']],
        'permissions' => [Permission::class, ['ability']],
        'users' => [User::class, ['name']],
        'tenant_settings' => [TenantSetting::class, ['key']],
        'document_sequences' => [DocumentSequence::class, ['prefix', 'series']],
        'exchange_rates' => [ExchangeRate::class, ['rate_date']],
        'fiscal_years' => [FiscalYear::class, ['name']],
        'periods' => [Period::class, ['name']],
        'accounts' => [Account::class, ['code']],
        'cost_centers' => [CostCenter::class, ['code', 'name']],
        'taxes' => [Tax::class, ['code', 'name']],
        'partners' => [Partner::class, ['code', 'name']],
        'cash_accounts' => [CashAccount::class, ['name']],
        // A posted entry by its number; a draft has none, so its label is empty and falls back to its id below.
        'journal_entries' => [JournalEntry::class, ['number']],
        // An invoice or return by its number, a draft by its id as above; a line by its invoice's number and line_no (PK-07-P3-03).
        'invoices' => [Invoice::class, ['number']],
        'invoice_items' => [InvoiceItem::class, ['invoice.number', 'line_no']],
        // A file by the name it was sent with (PK-07-P3-07).
        'attachments' => [Attachment::class, ['original_name']],
        // A subscription row by its plan's code and its status, with no link (PK-10, lookahead Q-X-03).
        'subscriptions' => [Subscription::class, ['plan.code', 'status']],
    ];

    public function __construct(private readonly TenantContext $context) {}

    /**
     * $filters['from'] is inclusive and $filters['to'] exclusive, both in UTC.
     *
     * @param  array{from: CarbonInterface, to: CarbonInterface, sort?: string, page?: int, per_page?: int, user_id?: int, event?: string, auditable_type?: string, auditable_id?: int}  $filters
     * @return LengthAwarePaginator<int, AuditLog> each row with `user_name` and `label`
     */
    public function list(array $filters): LengthAwarePaginator
    {
        $direction = ($filters['sort'] ?? '-created_at') === 'created_at' ? 'asc' : 'desc';

        $page = AuditLog::query()
            ->leftJoin('users', fn (JoinClause $join) => $join->on('users.id', '=', 'audit_logs.user_id')
                ->on('users.tenant_id', '=', 'audit_logs.tenant_id'))
            ->select('audit_logs.*', 'users.name as user_name')
            ->where('audit_logs.created_at', '>=', $filters['from'])
            ->where('audit_logs.created_at', '<', $filters['to'])
            ->when($filters['user_id'] ?? null, fn ($q, int $id) => $q->where('audit_logs.user_id', $id))
            ->when($filters['event'] ?? null, fn ($q, string $event) => $q->where('audit_logs.event', $event))
            ->when($filters['auditable_type'] ?? null, fn ($q, string $type) => $q->where('audit_logs.auditable_type', $type))
            ->when($filters['auditable_id'] ?? null, fn ($q, int $id) => $q->where('audit_logs.auditable_id', $id))
            ->orderBy('audit_logs.created_at', $direction)
            ->orderBy('audit_logs.id', $direction)
            ->paginate($filters['per_page'] ?? 25, ['*'], 'page', $filters['page'] ?? 1);

        $this->label(array_values($page->items()));

        return $page;
    }

    /**
     * Sets `label` on each row: the record's label now, its id when its table has no label or the
     * record no longer exists, null when the row names no record.
     *
     * @param  list<AuditLog>  $rows
     */
    private function label(array $rows): void
    {
        $labels = [];
        foreach (collect($rows)->whereNotNull('auditable_type')->groupBy('auditable_type') as $table => $ofTable) {
            if (! isset(self::LABELS[$table])) {
                continue;
            }
            [$class, $columns] = self::LABELS[$table];
            $ids = $ofTable->pluck('auditable_id')->unique()->values()->all();
            // A column of a related row ('plan.code') is read with that relation, one more query per table.
            $own = $relations = [];
            foreach ($columns as $column) {
                str_contains($column, '.') ? $relations[] = explode('.', $column, 2)[0] : $own[] = $column;
            }
            $query = $class::query()->whereKey($ids)->with($relations);
            if ($class === Tenant::class) {
                $query->whereKey($this->context->id()); // tenants has no company scope: only the company's own row
            }
            // A label's relation is a belongsTo named after its key (plan => plan_id), as every model here names them.
            $keys = array_map(fn (string $relation) => $relation.'_id', $relations);
            foreach ($query->get(['id', ...$own, ...$keys]) as $record) {
                $label = implode('-', array_filter(array_map(fn (string $column) => self::part(data_get($record, $column)), $columns), fn (string $part) => $part !== ''));
                if ($label !== '') {
                    $labels[$table][$record->getKey()] = $label; // an empty label (a draft's number) is missing, as a deleted record is
                }
            }
        }

        foreach ($rows as $row) {
            $row->setAttribute('label', $row->auditable_type === null || $row->auditable_id === null
                ? null
                : ($labels[$row->auditable_type][$row->auditable_id] ?? (string) $row->auditable_id));
        }
    }

    /** A label column's value as text: a date as Y-m-d, not as its moment; an enum as its value. */
    private static function part(mixed $value): string
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            $value instanceof BackedEnum => (string) $value->value,
            default => (string) $value,
        };
    }
}
