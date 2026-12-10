<?php

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Platform\Services\CurrentSubscription;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * V-33: a write of a read-only company (CurrentSubscription::isReadOnly) answers 423 company_read_only,
 * after the company middleware and before the controller, so before any ability check and for every
 * role; but the routes of config/read_only_exempt.php. A route with no company context (the public
 * list, the platform owner) passes.
 */
final class EnsureCompanyWritable
{
    public function __construct(private readonly TenantContext $context, private readonly CurrentSubscription $subscriptions) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) && $this->context->has()
            && ! in_array($request->method().' /'.$request->route()?->uri(), (array) config('read_only_exempt'), true)
            && $this->subscriptions->isReadOnly($this->context->id())) {
            throw new ApiException('company_read_only', 423);
        }

        return $next($request);
    }
}
