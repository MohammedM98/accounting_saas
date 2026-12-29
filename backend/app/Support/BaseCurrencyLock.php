<?php

namespace App\Support;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Trade\Models\Invoice;
use App\Support\Exceptions\ApiException;

/**
 * V-09: the base currency is fixed once the company has a booked entry, and while it has a draft
 * entry or invoice, whose base-currency lines would post at rate 1 under a new base (owner point 21 of
 * docs/ar/packages-PK-05.md, decision 156 (3)). Read under the company row that SettingsService locks FOR
 * UPDATE and that posting and saving a draft lock FOR SHARE, so neither arrives between the check and the change.
 */
final class BaseCurrencyLock
{
    /** Whether the company has any journal entry (a draft, a posted or a reversed one) or any invoice. */
    public function locked(): bool
    {
        return JournalEntry::query()->exists() || Invoice::query()->exists();
    }

    public function assertOpen(): void
    {
        if ($this->locked()) {
            throw new ApiException('base_currency_locked', 409);
        }
    }
}
