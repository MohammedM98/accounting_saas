<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Company isolation for a company-owned model (R-08, conventions C3): every query adds
 * `where tenant_id = current`, a new row takes the current company, a row of another company is
 * never saved, deleted or incremented (saveQuietly and deleteQuietly included, since the guards sit in save and
 * delete, not in model events), bulk writes go through TenantBuilder, and tenant_id is never
 * fillable. With no company set, all of it throws MissingTenant.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            $query->where($query->qualifyColumn('tenant_id'), app(TenantContext::class)->id());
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

    /** @param  array<string, mixed>  $options */
    public function save(array $options = []): bool
    {
        $current = app(TenantContext::class)->id();

        if (! $this->exists && $this->getAttribute('tenant_id') === null) {
            $this->setAttribute('tenant_id', $current);
        }

        $this->refuseOtherCompany($current);

        return parent::save($options);
    }

    public function delete(): ?bool
    {
        $current = app(TenantContext::class)->id();

        if ($this->exists) {
            $this->refuseOtherCompany($current);
        }

        return parent::delete();
    }

    /**
     * A loaded row's increment and decrement (quiet and Each forms too) write through a query
     * without the company scope and skip save(), so they are guarded here.
     *
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     * @param  string  $method
     */
    protected function incrementOrDecrement($column, $amount, $extra, $method): mixed
    {
        if ($this->exists) {
            $this->refuseOtherCompany(app(TenantContext::class)->id());
        }

        return parent::incrementOrDecrement($column, $amount, $extra, $method);
    }

    /**
     * @param  array<string, float|int>  $columns
     * @param  array<string, mixed>  $extra
     */
    protected function incrementOrDecrementEach(array $columns, array $extra, string $method): mixed
    {
        if ($this->exists) {
            $this->refuseOtherCompany(app(TenantContext::class)->id());
        }

        return parent::incrementOrDecrementEach($columns, $extra, $method);
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return TenantBuilder<$this>
     */
    public function newEloquentBuilder($query): TenantBuilder
    {
        return (new TenantBuilder($query))->setModel($this);
    }

    /** The stored company and the new one must both be the current company. */
    private function refuseOtherCompany(int $current): void
    {
        $stored = $this->exists ? [$this->getOriginal('tenant_id')] : [];

        foreach ([...$stored, $this->getAttribute('tenant_id')] as $tenantId) {
            // A saved row loaded without its tenant_id cannot be checked, so it is refused too.
            if ($tenantId === null || (int) $tenantId !== $current) {
                throw new LogicException(sprintf('%s of company %s cannot be written as company %d.', static::class, $tenantId ?? 'unknown', $current));
            }
        }
    }
}
