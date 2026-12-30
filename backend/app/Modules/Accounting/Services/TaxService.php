<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Rules\TaxAccount;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Settings\SettingKeys;
use App\Support\Exceptions\ApiException;
use App\Support\ForeignKeyRace;
use App\Support\ReferenceGuard;
use App\Support\TenantContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The writes of the taxes of S3-03 (docs/packages/PK-06.md section 1). V-18 is the Form Request's.
 * deactivate and delete refuse a default tax of S1-12 with validation_failed on is_default before
 * ReferenceGuard, which cannot see a value inside tenant_settings (decision 103).
 * update changes no rate an approved invoice line copied. A switch on or off is audited as updated
 * with is_active; one that changes nothing writes nothing.
 */
final class TaxService
{
    public function __construct(private readonly ReferenceGuard $references, private readonly TenantContext $context) {}

    /** @param  array<string, mixed>  $data  code, name, rate, sales_account_id, purchase_account_id */
    public function create(array $data): Tax
    {
        return $this->write(function () use ($data): Tax {
            $this->assertAccounts($data);

            return Tax::create($data);
        });
    }

    /** @param  array<string, mixed>  $data  as create */
    public function update(Tax $tax, array $data): Tax
    {
        return $this->write(function () use ($tax, $data): Tax {
            $tax = Tax::query()->lockForUpdate()->findOrFail($tax->id);
            $this->assertAccounts($data);
            $tax->update($data);

            return $tax;
        });
    }

    public function deactivate(Tax $tax): Tax
    {
        return $this->write(function () use ($tax): Tax {
            $tax = $this->lockNotDefault($tax);
            $tax->is_active = false;
            $tax->save();

            return $tax;
        });
    }

    public function activate(Tax $tax): Tax
    {
        return $this->write(function () use ($tax): Tax {
            $tax = Tax::query()->lockForUpdate()->findOrFail($tax->id);
            $tax->is_active = true;
            $tax->save();

            return $tax;
        });
    }

    /** Refused for a default tax (validation_failed on is_default), then for a tax anything points at (R-12), a draft saved meanwhile too (ForeignKeyRace). */
    public function delete(Tax $tax): void
    {
        ForeignKeyRace::settle(fn () => $this->write(function () use ($tax): Tax {
            $tax = $this->lockNotDefault($tax);
            $this->references->assertUnused($tax);
            $tax->delete();

            return $tax;
        }));
    }

    /**
     * V-18 read again under a shared lock of each account: the form checked them before the
     * transaction, and AccountService::update, which holds the account FOR UPDATE, refuses to change
     * the type or final flag of an account a tax names (assertLedgerKept), so the two never cross.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertAccounts(array $data): void
    {
        foreach (['sales_account_id' => AccountType::Liability, 'purchase_account_id' => AccountType::Asset] as $field => $type) {
            if (! TaxAccount::accepts(Account::query()->whereKey($data[$field])->sharedLock()->first(), $type)) {
                throw new ApiException(TaxAccount::CODE, 422, [$field => [__('errors.'.TaxAccount::CODE, [], 'ar')]]);
            }
        }
    }

    /** The tax locked (under write()'s company row), refused while a setting of S1-12 names it. */
    private function lockNotDefault(Tax $tax): Tax
    {
        $tax = Tax::query()->lockForUpdate()->findOrFail($tax->id);
        $named = TenantSetting::query()->whereIn('key', SettingKeys::TAX_KEYS)->pluck('value')
            ->contains(fn (mixed $id): bool => $id === $tax->id);
        if ($named) {
            throw new ApiException('validation_failed', 422, ['is_default' => [__('errors.default_tax', [], 'ar')]]);
        }

        return $tax;
    }

    /**
     * Runs $write in one transaction, after the company's tenants row FOR SHARE (decision 94, as
     * PartnerService): AccountService takes it FOR UPDATE before an account, and every write here needs
     * it shared (the tax's and the audit row's foreign key), so a save that first read an account or
     * locked a tax could deadlock with an account edit. A settings save holds it FOR UPDATE too, so a
     * deactivate or delete and a change of the default taxes run one after the other. The form's unique
     * check has passed for two saves of one code at once; the unique key answers the second as the form would.
     *
     * @param  Closure(): Tax  $write
     */
    private function write(Closure $write): Tax
    {
        try {
            return DB::transaction(function () use ($write): Tax {
                Tenant::query()->sharedLock()->findOrFail($this->context->id(), ['id']);

                return $write();
            });
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'taxes_tenant_id_code_unique')) {
                throw $e;
            }
            throw new ApiException('validation_failed', 422, ['code' => [__('validation.unique', ['attribute' => 'code'])]]);
        }
    }
}
