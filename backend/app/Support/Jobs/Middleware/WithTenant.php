<?php

namespace App\Support\Jobs\Middleware;

use App\Support\MissingTenant;
use App\Support\TenantContext;
use Closure;

/**
 * Job middleware: a queued job carries the public int property `tenantId` and runs inside
 * TenantContext::run, so it reads and writes only its own company and leaves no company behind
 * (conventions C3). A job carries ids, not company models: SerializesModels restores a model's
 * relations before any middleware runs, so their scoped queries would throw MissingTenant.
 */
final class WithTenant
{
    public function handle(object $job, Closure $next): mixed
    {
        // Public properties only, so a protected tenantId is refused with MissingTenant, not an Error.
        $tenantId = get_object_vars($job)['tenantId'] ?? null;

        if (! is_int($tenantId)) {
            throw MissingTenant::make();
        }

        return app(TenantContext::class)->run($tenantId, fn () => $next($job));
    }
}
