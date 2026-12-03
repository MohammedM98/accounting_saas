<?php

namespace App\Modules\Core\Http\Middleware;

use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs the request as the signed-in user's company (R-08, conventions C3), and as none for the
 * platform owner, who has no company: a company model touched on their request throws
 * MissingTenant. Nothing is kept from an earlier request of the same worker. Placed before route
 * model binding, so a company model in the path is looked up inside the company: another
 * company's id is not found (404), never a 500.
 */
final class SetTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $context = app(TenantContext::class);
        if ($user instanceof User && $user->tenant_id !== null) {
            $context->set($user->tenant_id);
        } else {
            $context->clear();
        }

        return $next($request);
    }
}
