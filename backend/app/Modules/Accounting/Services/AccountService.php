<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Queries\AccountPostings;
use App\Modules\Core\Models\Tenant;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Support\Exceptions\ApiException;
use App\Support\ReferenceGuard;
use App\Support\TenantContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The writes of the chart of accounts (S2-01, S2-02). Each runs in one transaction under a lock of the
 * company's tenants row, so the writes of one chart run one after the other and two moves at once
 * cannot make a loop (decision 83). Inside it the parent is read again: a group of the same type
 * (V-02), never the account itself or one of its descendants. level comes from the tree; a move sets
 * the level of the whole subtree through a query, and only the moved account writes its audit row.
 * A system account (conventions C7) keeps its type, normal balance and group flag and is never
 * switched off or deleted (screens S2, point 4). A field left out of an update keeps its value, and a
 * currency kept by a new type other than asset or liability is refused (V-03).
 * An account with a booked line keeps its type, normal balance, group flag and currency (V-03, 409
 * account_has_postings); a post holds the same company row, so no line is booked between the check and the save.
 * Then a cash account's ledger keeps its currency, type and final flag (V-19) and an account a partner
 * names keeps its type and final flag (V-17), validation_failed on each changed field (PK-06-P3-01).
 */
final class AccountService
{
    /** The deepest level accounts.level (unsigned tinyint) holds; a deeper tree is invalid_parent, not a 500. */
    private const MAX_LEVEL = 255;

    public function __construct(private readonly ReferenceGuard $references, private readonly TenantContext $context,
        private readonly AccountPostings $postings) {}

    /** @param  array<string, mixed>  $data  parent_id, code, name_ar, name_en, type, normal_balance, is_group, currency_id */
    public function create(array $data): Account
    {
        return $this->write(function () use ($data): Account {
            $account = new Account($data);
            $account->level = $this->levelUnder($account);
            $account->save();

            return $account;
        });
    }

    /** @param  array<string, mixed>  $data  as create; a field left out is kept */
    public function update(Account $account, array $data): Account
    {
        return $this->write(function () use ($account, $data): Account {
            Account::query()->whereKey($account->id)->lockForUpdate()->firstOrFail(['id']); // V-17, V-19: see assertLedgerKept
            $account->refresh()->fill($data);
            $this->assertNatureKept($account);
            if ($account->isDirty(['type', 'normal_balance', 'is_group', 'currency_id']) && $this->postings->has($account)) {
                throw new ApiException('account_has_postings', 409);
            }
            $this->assertLedgerKept($account);
            // V-03: a currency left in place by a new type is refused as the form refuses a new one.
            if ($account->currency_id !== null && ! in_array($account->type, [AccountType::Asset, AccountType::Liability], true)) {
                throw new ApiException('account_currency_not_allowed', 422, ['currency_id' => [__('errors.account_currency_not_allowed', [], 'ar')]]);
            }
            $level = $account->level;
            if ($account->isDirty(['parent_id', 'type'])) {
                $account->level = $this->levelUnder($account);
            }
            $account->save();
            if ($account->level !== $level) {
                $this->relevel($account);
            }

            return $account;
        });
    }

    /** Refused for a system account; an account already switched off writes nothing (decision 72). */
    public function deactivate(Account $account): Account
    {
        return $this->write(function () use ($account): Account {
            $this->assertNotSystem($account->refresh());
            $account->is_active = false;
            $account->save();

            return $account;
        });
    }

    public function activate(Account $account): Account
    {
        return $this->write(function () use ($account): Account {
            $account->refresh()->is_active = true;
            $account->save();

            return $account;
        });
    }

    /** Refused for a system account, then for an account anything points at, a child included (R-12). */
    public function delete(Account $account): void
    {
        $this->write(function () use ($account): Account {
            // The row is locked before the guard (ReferenceGuard), so no reference arrives before the delete.
            $account = Account::query()->lockForUpdate()->findOrFail($account->id);
            $this->assertNotSystem($account);
            $this->references->assertUnused($account);
            $account->delete();

            return $account;
        });
    }

    /**
     * Runs $write in one transaction under the company's lock. Two saves of one new code in two
     * companies' requests never meet; in one company the lock orders them and the form's check has
     * already passed for both, so the unique key answers the second with V-01's code.
     *
     * @param  Closure(): Account  $write
     */
    private function write(Closure $write): Account
    {
        try {
            return DB::transaction(function () use ($write): Account {
                Tenant::query()->lockForUpdate()->findOrFail($this->context->id());

                return $write();
            });
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'accounts_tenant_id_code_unique')) {
                throw $e;
            }
            throw new ApiException('account_code_taken', 422, ['code' => [__('errors.account_code_taken', [], 'ar')]]);
        }
    }

    /** The level of $account under its parent, read again under the lock: a group of its type, not itself or below it (V-02). */
    private function levelUnder(Account $account): int
    {
        if ($account->parent_id === null) {
            return 1;
        }
        $parent = Account::query()->find($account->parent_id);
        $seen = [];
        for ($above = $parent; $above instanceof Account; $above = $above->parent_id ? Account::query()->find($above->parent_id) : null) {
            if ($above->id === $account->id || isset($seen[$above->id])) {
                $parent = null; // a loop: the account itself or one of its descendants
                break;
            }
            $seen[$above->id] = true;
        }
        if (! $parent instanceof Account || ! $parent->is_group || $parent->type !== $account->type || $parent->level >= self::MAX_LEVEL) {
            self::invalidParent();
        }

        return $parent->level + 1;
    }

    private static function invalidParent(): never
    {
        throw new ApiException('invalid_parent', 422, ['parent_id' => [__('errors.invalid_parent', [], 'ar')]]);
    }

    /** Sets the level of every descendant of $account from its own, one query per depth of the subtree, without audit rows (decision 83). */
    private function relevel(Account $account): void
    {
        $seen = [$account->id => true];
        $ids = [$account->id];
        $level = $account->level;
        while (($ids = array_values(array_diff(Account::query()->whereIn('parent_id', $ids)->pluck('id')->all(), array_keys($seen)))) !== []) {
            if (++$level > self::MAX_LEVEL) {
                self::invalidParent(); // the whole move rolls back
            }
            Account::query()->whereKey($ids)->update(['level' => $level]);
            $seen += array_fill_keys($ids, true);
        }
    }

    /** A system account keeps its type, normal balance and group flag; a group with children stays a group of its type. */
    private function assertNatureKept(Account $account): void
    {
        $locked = match (true) {
            $account->system_key !== null => ['type', 'normal_balance', 'is_group'],
            $account->children()->exists() => ['type', 'is_group'],
            default => [],
        };
        $changed = array_values(array_filter($locked, fn (string $field) => $account->isDirty($field)));
        if ($changed !== []) {
            $message = __($account->system_key !== null ? 'errors.system_account' : 'errors.account_has_children', [], 'ar');
            throw new ApiException('validation_failed', 422, array_fill_keys($changed, [$message]));
        }
    }

    /**
     * V-19, V-17 and V-18 stay true after the choice: a cash account's ledger keeps its currency, type
     * and final flag, and an account a partner or a tax names keeps its type and final flag. update holds the
     * account row FOR UPDATE, which a cash account, partner or tax insert naming it waits on (its foreign
     * key takes a shared lock on the row), and these reads lock too, so they see such a row committed
     * before the lock.
     */
    private function assertLedgerKept(Account $account): void
    {
        $fields = fn (array $kept) => array_values(array_filter($kept, fn (string $field) => $account->isDirty($field)));
        $refuse = fn (array $changed, string $message) => throw new ApiException('validation_failed', 422,
            array_fill_keys($changed, [__($message, [], 'ar')]));

        if (($changed = $fields(['currency_id', 'type', 'is_group'])) !== []
            && CashAccount::query()->where('account_id', $account->id)->sharedLock()->exists()) {
            $refuse($changed, 'errors.cash_ledger_kept');
        }
        if (($changed = $fields(['type', 'is_group'])) !== [] && Partner::query()->sharedLock()
            ->where(fn ($named) => $named->where('receivable_account_id', $account->id)->orWhere('payable_account_id', $account->id))->exists()) {
            $refuse($changed, 'errors.control_account_kept');
        }
        if (($changed = $fields(['type', 'is_group'])) !== [] && Tax::query()->sharedLock()
            ->where(fn ($named) => $named->where('sales_account_id', $account->id)->orWhere('purchase_account_id', $account->id))->exists()) {
            $refuse($changed, 'errors.tax_account_kept');
        }
    }

    private function assertNotSystem(Account $account): void
    {
        if ($account->system_key !== null) {
            throw new ApiException('validation_failed', 422, ['system_key' => [__('errors.system_account', [], 'ar')]]);
        }
    }
}
