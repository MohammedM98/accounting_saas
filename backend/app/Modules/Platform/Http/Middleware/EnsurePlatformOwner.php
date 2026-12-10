<?php

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Core\Models\User;
use App\Support\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SB-01: every /api/v1/platform route answers the platform owner only (users.is_platform_owner = 1);
 * any other signed-in user gets 403 forbidden. It never sets TenantContext: SetTenantContext already
 * runs the platform owner's request as no company (conventions C3).
 */
final class EnsurePlatformOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->is_platform_owner) {
            throw new ApiException('forbidden', 403);
        }

        return $next($request);
    }
}
