<?php

namespace App\Modules\Core\Http\Middleware;

use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SB-07, owner's decision 6: while the company setting require_two_factor is on, a signed-in user
 * without confirmed two-factor gets 403 two_factor_required on every route of the company, but the
 * routes of config/two_factor_exempt.php. A route with no company context (the public list, the
 * platform owner) passes: there is no company to require it.
 */
final class EnsureTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (app(TenantContext::class)->has() && $user instanceof User && $user->two_factor_confirmed_at === null
            && ! in_array(($request->isMethod('HEAD') ? 'GET' : $request->method()).' /'.$request->route()?->uri(), (array) config('two_factor_exempt'), true)
            && TenantSetting::valueOf('require_two_factor') === true) {
            throw new ApiException('two_factor_required', 403);
        }

        return $next($request);
    }
}
