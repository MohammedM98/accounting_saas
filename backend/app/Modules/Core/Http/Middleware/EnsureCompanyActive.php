<?php

namespace App\Modules\Core\Http\Middleware;

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Models\Tenant;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * SB-01: a company the platform owner suspended is blocked. Its user's session ends and every call
 * answers 403 company_blocked. The unpaid read-only state is PK-10's, not this (database, point 2).
 */
final class EnsureCompanyActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(TenantContext::class);
        if ($context->has() && Tenant::query()->find($context->id())?->status === TenantStatus::Suspended) {
            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            throw new ApiException('company_blocked', 403);
        }

        return $next($request);
    }
}
