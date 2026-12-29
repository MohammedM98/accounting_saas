<?php

namespace App\Modules\Accounting\Support;

use App\Modules\Accounting\Models\Account;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;

/**
 * The control accounts of the rules' "Words used" (docs/packages/PK-06.md section 1): receivables,
 * payables, and every account a partner of the company names as its receivable_account_id or
 * payable_account_id. Read with one query per company and kept for the request or job (a scoped
 * instance); a saved or deleted partner forgets its company's ids, so a later read in the same
 * request sees it, and each attempt of a PostingService write reads them again. A kind that is off stores its account empty (PartnerService), so only a kind
 * that is on makes an account a control account.
 */
final class ControlAccounts
{
    /** The two system accounts that are control accounts in every company. */
    public const SYSTEM_KEYS = ['receivables', 'payables'];

    /** @var array<int, array<int, true>> company id => the ids of its control accounts */
    private array $ids = [];

    public function __construct(private readonly TenantContext $context) {}

    /** @return list<int> the current company's control accounts */
    public function ids(): array
    {
        return array_keys($this->read());
    }

    public function isControl(int $accountId): bool
    {
        return isset($this->read()[$accountId]);
    }

    public function forget(int $tenantId): void
    {
        unset($this->ids[$tenantId]);
    }

    /** @return array<int, true> */
    private function read(): array
    {
        return $this->ids[$this->context->id()] ??= array_fill_keys(Account::query()
            ->where(fn ($control) => $control->whereIn('system_key', self::SYSTEM_KEYS)
                ->orWhereIn('id', Partner::query()->whereNotNull('receivable_account_id')->select('receivable_account_id'))
                ->orWhereIn('id', Partner::query()->whereNotNull('payable_account_id')->select('payable_account_id')))
            ->pluck('id')->map(fn ($id) => (int) $id)->all(), true);
    }
}
