<?php

namespace App\Modules\Platform\Services;

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\SessionTerminator;
use App\Support\AuditLogger;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The platform owner blocks and unblocks a company (S5-06, S5 point 9), the company's name typed again.
 * A block sets tenants.status = 'suspended' and ends every session of the company's users, so their
 * next call answers company_blocked (SB-01); an unblock sets it back to active. One transaction each,
 * the tenants row taken first FOR UPDATE (decision 94's order); a platform audit row updated.
 */
final class CompanyBlockService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly SessionTerminator $sessions,
        private readonly AuditLogger $audit,
    ) {}

    public function block(Tenant $t, string $confirmName): Tenant
    {
        return $this->set($t, $confirmName, TenantStatus::Suspended);
    }

    public function unblock(Tenant $t, string $confirmName): Tenant
    {
        return $this->set($t, $confirmName, TenantStatus::Active);
    }

    private function set(Tenant $t, string $confirmName, TenantStatus $status): Tenant
    {
        return DB::transaction(function () use ($t, $confirmName, $status): Tenant {
            $locked = Tenant::query()->lockForUpdate()->findOrFail($t->id);
            if ($confirmName !== $locked->name) {
                throw self::invalid('confirm_name', 'confirm_name');
            }
            if ($locked->status === $status) {
                throw self::invalid('status', $status === TenantStatus::Suspended ? 'company_already_blocked' : 'company_not_blocked');
            }
            $old = $locked->status->value;
            $locked->status = $status;
            $locked->save();
            $this->audit->platformEvent('updated', $locked, ['status' => $old], ['status' => $status->value]);
            if ($status === TenantStatus::Suspended) {
                // Every user, active or not: a switched-off user's old session must not outlive the block.
                $this->context->run($locked->id, fn () => User::query()->get()->each(fn (User $u) => $this->sessions->endAll($u)));
            }

            return $locked;
        });
    }

    /** validation_failed on $field with the Arabic line $key of lang/ar/errors.php. */
    private static function invalid(string $field, string $key): ApiException
    {
        return new ApiException('validation_failed', 422, [$field => [__("errors.{$key}", [], 'ar')]]);
    }
}
