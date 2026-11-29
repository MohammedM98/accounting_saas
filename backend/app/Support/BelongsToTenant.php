<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Company isolation for a company-owned model (R-08, conventions C3): every query adds
 * `where tenant_id = current`, a new row takes the current company, a row of another company is
 * never saved or deleted, and tenant_id is never fillable. With no company set, all of it throws
 * MissingTenant.
 *
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            $query->where($query->qualifyColumn('tenant_id'), app(TenantContext::class)->id());
        });

        static::saving(function (Model $model): void {
            $current = app(TenantContext::class)->id();

            if (! $model->exists && $model->getAttribute('tenant_id') === null) {
                $model->setAttribute('tenant_id', $current);
            }

            self::refuseOtherCompany($model, $current);
        });

        static::deleting(function (Model $model): void {
            self::refuseOtherCompany($model, app(TenantContext::class)->id());
        });
    }

    /** tenant_id comes from TenantContext only, never from input, whatever $fillable lists. */
    public function initializeBelongsToTenant(): void
    {
        $this->fillable = array_values(array_diff($this->fillable, ['tenant_id']));

        if ($this->guarded !== ['*']) {
            $this->guarded = array_values(array_unique([...$this->guarded, 'tenant_id']));
        }
    }

    private static function refuseOtherCompany(Model $model, int $current): void
    {
        // The stored company and the new one must both be the current company.
        foreach ([$model->getOriginal('tenant_id'), $model->getAttribute('tenant_id')] as $tenantId) {
            if ($tenantId !== null && (int) $tenantId !== $current) {
                throw new LogicException(sprintf('%s belongs to company %s, not to the current company %d.', $model::class, $tenantId, $current));
            }
        }
    }
}
