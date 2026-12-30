<?php

namespace App\Modules\Trade\Services;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Queries\AccountPostings;
use App\Modules\Accounting\Queries\AccountTree;
use App\Modules\Accounting\Services\PostingService;
use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\Core\Models\Tenant;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Rules\PartnerCodeFree;
use App\Support\Exceptions\ApiException;
use App\Support\ForeignKeyRace;
use App\Support\ReferenceGuard;
use App\Support\TenantContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The writes of the parties of S3-01 and S3-02 (docs/packages/PK-06.md section 1), one transaction
 * each. The code, the kinds, the currency and the credit limit are SavePartnerRequest's. Here: the
 * fields of a kind that is off are stored empty, and an empty control account of a kind that is on becomes the receivables or payables system account; a
 * picked one is a final active account of the kind's type, not a cheque account (AccountTree::RESERVED),
 * not the ledger of a cash account, and, unless it is a control account already, with no booked line
 * that names no partner (validation_failed, section 7 points 3 and 4). update refuses with 409
 * partner_has_postings a changed account, or a kind turned off, once booked lines name the party on
 * that kind's account (V-17). The company row, then the accounts, then the party are locked in the
 * order AccountService::update takes them, so the two never deadlock.
 */
final class PartnerService
{
    /** Each kind's switch, its control account, its type and its system account. */
    private const KINDS = [
        'is_customer' => ['receivable_account_id', AccountType::Asset, 'receivables'],
        'is_supplier' => ['payable_account_id', AccountType::Liability, 'payables'],
    ];

    public function __construct(private readonly ReferenceGuard $references, private readonly ControlAccounts $control,
        private readonly TenantContext $context) {}

    /** @param  array<string, mixed>  $data  the fields of SavePartnerRequest */
    public function create(array $data): Partner
    {
        return $this->write(function () use ($data): Partner {
            return Partner::create($this->withAccounts($data, null));
        });
    }

    /** @param  array<string, mixed>  $data  as create */
    public function update(Partner $partner, array $data): Partner
    {
        return $this->write(function () use ($partner, $data): Partner {
            $data = $this->withAccounts($data, $partner);
            $partner = Partner::query()->lockForUpdate()->findOrFail($partner->id);
            foreach (self::KINDS as $kind => [$field]) {
                $old = $partner->{$field};
                $kept = $data[$kind] && $data[$field] === $old;
                if ($old !== null && ! $kept && AccountPostings::bookedLocked()
                    ->where('journal_lines.partner_id', $partner->id)->where('journal_lines.account_id', $old)->exists()) {
                    throw new ApiException('partner_has_postings', 409);
                }
            }
            $partner->update($data);

            return $partner;
        });
    }

    public function deactivate(Partner $partner): Partner
    {
        return $this->setActive($partner, false);
    }

    public function activate(Partner $partner): Partner
    {
        return $this->setActive($partner, true);
    }

    /** Refused with has_history while anything points at the party (R-12), a draft saved meanwhile too (ForeignKeyRace). */
    public function delete(Partner $partner): void
    {
        ForeignKeyRace::settle(fn () => $this->write(function () use ($partner): Partner {
            $partner = Partner::query()->lockForUpdate()->findOrFail($partner->id);
            $this->references->assertUnused($partner);
            $partner->delete();

            return $partner;
        }));
    }

    private function setActive(Partner $partner, bool $active): Partner
    {
        return $this->write(function () use ($partner, $active): Partner {
            $partner = Partner::query()->lockForUpdate()->findOrFail($partner->id);
            $partner->is_active = $active;
            $partner->save();

            return $partner;
        });
    }

    /**
     * $data with each kind's account filled and checked under a lock of the account (the form's
     * exists rule ran before the transaction), and the fields of a kind that is off emptied. The
     * account $partner already names is kept unjudged (V-17 fixes it; it may have been switched off
     * since); update refuses a change once booked lines name the party there.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withAccounts(array $data, ?Partner $partner): array
    {
        foreach (self::KINDS as $kind => [$field, $type, $systemKey]) {
            $data[$kind] = (bool) $data[$kind];
            if (! $data[$kind]) {
                $data[$field] = null;
                if ($field === 'receivable_account_id') {
                    $data['credit_limit'] = null;
                }

                continue;
            }
            $account = ($data[$field] ?? null) === null
                ? Account::query()->where('system_key', $systemKey)->lockForUpdate()->first()
                : Account::query()->whereKey($data[$field])->lockForUpdate()->first();
            $kept = $account instanceof Account && $partner !== null && $account->id === $partner->{$field};
            if (! $account instanceof Account || (! $kept && ! $this->accepts($account, $type))) {
                throw new ApiException('validation_failed', 422, [$field => [__('errors.control_account_invalid', [], 'ar')]]);
            }
            $data[$field] = $account->id;
        }

        return $data;
    }

    /** Section 7 points 3 and 4: a final active account of $type, no cheque account or cash ledger, its booked lines naming a party. */
    private function accepts(Account $account, AccountType $type): bool
    {
        return ! $account->is_group && $account->is_active && $account->type === $type
            && ! in_array($account->system_key, AccountTree::RESERVED, true)
            // Locking reads, as AccountService::assertLedgerKept's: a plain read would see the snapshot of the first one.
            && ! CashAccount::query()->where('account_id', $account->id)->sharedLock()->exists()
            && ($this->control->isControl($account->id)
                || ! AccountPostings::bookedLocked()->where('journal_lines.account_id', $account->id)->whereNull('journal_lines.partner_id')->exists());
    }

    /**
     * Runs $write in one transaction, after the company's tenants row FOR SHARE: AccountService takes
     * it FOR UPDATE before an account, and every insert here (the party, its audit row) needs it shared,
     * so taking it first keeps the order of decision 94 and no write here deadlocks with an account
     * edit (FOR SHARE, as decision 100 found, never blocks the audit inserts). A post may still hold its draft while this holds the draft's lines
     * (AccountPostings::bookedLocked): MySQL rolls one back, and it runs again. The form's code check
     * has passed for two saves of one code at once; the unique key answers the second as the form would.
     *
     * @param  Closure(): Partner  $write
     */
    private function write(Closure $write): Partner
    {
        try {
            return DB::transaction(function () use ($write): Partner {
                $this->control->forget($this->context->id()); // another request may have moved a control account since this one read them
                Tenant::query()->sharedLock()->findOrFail($this->context->id());

                return $write();
            }, PostingService::ATTEMPTS);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'partners_tenant_id_code_unique')) {
                throw $e;
            }
            throw new ApiException(PartnerCodeFree::CODE, 422, ['code' => [__('errors.'.PartnerCodeFree::CODE, [], 'ar')]]);
        }
    }
}
