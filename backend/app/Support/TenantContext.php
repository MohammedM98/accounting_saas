<?php

namespace App\Support;

/**
 * The one current company of a request or a queued job (R-08). Bound as a scoped instance, so a
 * queue worker starts every job without the last job's company.
 */
final class TenantContext
{
    private ?int $tenantId = null;

    public function set(int $tenantId): void
    {
        $this->tenantId = $tenantId;
    }

    /** @throws MissingTenant so a query never runs unfiltered by mistake */
    public function id(): int
    {
        return $this->tenantId ?? throw MissingTenant::make();
    }

    public function has(): bool
    {
        return $this->tenantId !== null;
    }

    public function clear(): void
    {
        $this->tenantId = null;
    }

    /**
     * Runs $fn as company $tenantId, then puts back the company that was there before (or none),
     * even when $fn throws.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function run(int $tenantId, callable $fn): mixed
    {
        $before = $this->tenantId;
        $this->tenantId = $tenantId;

        try {
            return $fn();
        } finally {
            $this->tenantId = $before;
        }
    }
}
