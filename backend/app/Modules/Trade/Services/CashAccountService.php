<?php

namespace App\Modules\Trade\Services;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Posting\Checks\CashBoxNotNegative;
use App\Modules\Accounting\Queries\AccountPostings;
use App\Modules\Accounting\Queries\AccountTree;
use App\Modules\Accounting\Services\PostingService;
use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Trade\Enums\CashAccountType;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Support\Exceptions\ApiException;
use App\Support\Money;
use App\Support\ReferenceGuard;
use App\Support\TenantContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The writes of the cash boxes and banks of S3-04 (docs/packages/PK-06.md section 1), one transaction
 * each. V-19: the ledger is a final, active asset account limited to the cash account's currency, no
 * cheque account and no control account (cash_ledger_invalid, section 7 point 5), the ledger of no
 * other cash account (cash_ledger_taken). A cash box is refused with 409 cash_box_negative when the
 * booked lines on its ledger already end a day below zero (section 7 point 12), checked on create and
 * on an update that moves it or makes it a box. A cash box's bank fields are stored empty. Once used (a
 * row points at it or a booked line sits on its ledger) its type, currency and ledger stay. The company
 * row FOR UPDATE, then the ledger account, then the cash account: AccountService's order. Every post holds
 * the company row FOR SHARE from its first query, so no post is under way between a check here and its save,
 * and the next one finds the box (decision 162).
 */
final class CashAccountService
{
    private const BANK_FIELDS = ['bank_name', 'bank_branch', 'account_number', 'iban'];

    /** The fields that stay once the cash account is used (screens S3-04). */
    private const KEPT_WHEN_USED = ['type', 'currency_id', 'account_id'];

    public function __construct(private readonly ReferenceGuard $references, private readonly TenantContext $context) {}

    /** @param  array<string, mixed>  $data  the fields of SaveCashAccountRequest */
    public function create(array $data): CashAccount
    {
        return $this->write(function () use ($data): CashAccount {
            self::assertBranch($data['branch_id'] ?? null);
            $data = self::withBankFields($data);
            $ledger = $this->assertLedger(Account::query()->whereKey($data['account_id'])->lockForUpdate()->first(), (int) $data['currency_id'], null);
            if ($data['type'] === CashAccountType::Cash->value) {
                self::assertNeverNegative($ledger);
            }

            return CashAccount::create($data);
        });
    }

    /** @param  array<string, mixed>  $data  as create; a missing type, currency or ledger keeps the stored one */
    public function update(CashAccount $box, array $data): CashAccount
    {
        // Moved by another save between the read and the locks: nothing is written, and the update runs again on
        // a fresh read, so the ledger is still locked before the cash account (decision 94).
        return $this->write(function () use ($box, $data): ?CashAccount {
            $ledger = Account::query()->whereKey($data['account_id'] ?? $box->account_id)->lockForUpdate()->firstOrFail();
            $box = CashAccount::query()->lockForUpdate()->findOrFail($box->id);
            if (! isset($data['account_id']) && $ledger->id !== $box->account_id) {
                return null;
            }
            $data = self::withBankFields($data + ['type' => $box->type->value, 'currency_id' => $box->currency_id, 'account_id' => $box->account_id,
                'branch_id' => null]);
            self::assertBranch($data['branch_id']);
            $changed = array_values(array_filter(self::KEPT_WHEN_USED,
                fn (string $field) => (string) $data[$field] !== (string) ($field === 'type' ? $box->type->value : $box->{$field})));
            if ($changed !== [] && $this->inUse($box)) {
                throw new ApiException('validation_failed', 422, array_fill_keys($changed, [__('errors.cash_account_in_use', [], 'ar')]));
            }
            $moved = in_array('account_id', $changed, true) || in_array('currency_id', $changed, true);
            if ($moved) {
                $this->assertLedger($ledger, (int) $data['currency_id'], $box->id);
            }
            if ($data['type'] === CashAccountType::Cash->value && ($moved || in_array('type', $changed, true))) {
                self::assertNeverNegative($ledger);
            }
            $box->update($data);

            return $box;
        }) ?? $this->update(CashAccount::query()->findOrFail($box->id), $data);
    }

    public function deactivate(CashAccount $box): CashAccount
    {
        return $this->setActive($box, false);
    }

    public function activate(CashAccount $box): CashAccount
    {
        return $this->setActive($box, true);
    }

    /** Refused with has_history while it is used (R-12, decision 103); its ledger account stays in the chart. */
    public function delete(CashAccount $box): void
    {
        $this->write(function () use ($box): CashAccount {
            $box = CashAccount::query()->lockForUpdate()->findOrFail($box->id);
            if ($this->inUse($box)) {
                throw new ApiException('has_history', 409);
            }
            $box->delete();

            return $box;
        });
    }

    private function setActive(CashAccount $box, bool $active): CashAccount
    {
        return $this->write(function () use ($box, $active): CashAccount {
            $box = CashAccount::query()->lockForUpdate()->findOrFail($box->id);
            $box->is_active = $active;
            $box->save();

            return $box;
        });
    }

    /** A row points at $box, or a booked line sits on its ledger. */
    private function inUse(CashAccount $box): bool
    {
        return $this->references->usedKeys([$box]) !== []
            || AccountPostings::booked()->where('journal_lines.account_id', $box->account_id)->exists();
    }

    /** The branch was not deleted since the form read it: BranchService waits for the company row this save holds (decision 163). */
    private static function assertBranch(mixed $branch): void
    {
        if ($branch !== null && ! Branch::query()->whereKey($branch)->exists()) {
            throw new ApiException('validation_failed', 422, ['branch_id' => [__('errors.validation_failed', [], 'ar')]]);
        }
    }

    /**
     * V-19 and section 7 point 5, on the locked $ledger: cash_ledger_invalid, then cash_ledger_taken by
     * a cash account other than $own. The partners and cash accounts are read with locking reads, as
     * PartnerService reads the cash ledgers.
     */
    private function assertLedger(?Account $ledger, int $currencyId, ?int $own): Account
    {
        $refuse = fn (string $code) => throw new ApiException($code, 422, ['account_id' => [__("errors.{$code}", [], 'ar')]]);
        if (! $ledger instanceof Account || $ledger->is_group || ! $ledger->is_active || $ledger->type !== AccountType::Asset
            || (int) $ledger->currency_id !== $currencyId || in_array($ledger->system_key, [...AccountTree::RESERVED, ...ControlAccounts::SYSTEM_KEYS], true)
            || Partner::query()->sharedLock()->where(fn ($named) => $named->where('receivable_account_id', $ledger->id)
                ->orWhere('payable_account_id', $ledger->id))->exists()) {
            $refuse('cash_ledger_invalid');
        }
        if (CashAccount::query()->sharedLock()->where('account_id', $ledger->id)->when($own, fn ($q, int $id) => $q->whereKeyNot($id))->exists()) {
            $refuse('cash_ledger_taken');
        }

        return $ledger;
    }

    /**
     * Section 7 point 12: 409 cash_box_negative when the booked lines on $ledger, in its currency, end any day
     * below zero; posting's own query (decision 144), summed day by day in SQL with a locking read of the lines.
     */
    private static function assertNeverNegative(Account $ledger): void
    {
        if (Money::compare(CashBoxNotNegative::lowestDay($ledger->id), '0') < 0) {
            throw new ApiException('cash_box_negative', 409);
        }
    }

    /**
     * $data with a cash box's bank fields emptied.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function withBankFields(array $data): array
    {
        foreach (self::BANK_FIELDS as $field) {
            $data[$field] = $data['type'] === CashAccountType::Cash->value ? null : ($data[$field] ?? null);
        }

        return $data;
    }

    /**
     * Runs $write in one transaction under the company's tenants row FOR UPDATE (see the class). Saves on one ledger so run
     * one after the other; the unique key would answer a second one as the check does. MySQL can still roll it back for a
     * deadlock (a period lock beside a post, the delete of a draft, a file of an entry on the ledger); it then runs again.
     *
     * @template T of CashAccount|null
     *
     * @param  Closure(): T  $write
     * @return T
     */
    private function write(Closure $write): ?CashAccount
    {
        try {
            return DB::transaction(function () use ($write): ?CashAccount {
                Tenant::query()->lockForUpdate()->findOrFail($this->context->id(), ['id']);

                return $write();
            }, PostingService::ATTEMPTS);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'cash_accounts_tenant_id_account_id_unique')) {
                throw $e;
            }
            throw new ApiException('cash_ledger_taken', 422, ['account_id' => [__('errors.cash_ledger_taken', [], 'ar')]]);
        }
    }
}
