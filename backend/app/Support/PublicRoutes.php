<?php

namespace App\Support;

use App\Modules\Core\Http\Middleware\EnsureCompanyActive;
use App\Modules\Core\Http\Middleware\EnsureTwoFactor;
use App\Modules\Core\Http\Middleware\SetTenantContext;
use App\Modules\Platform\Http\Middleware\EnsureCompanyWritable;
use Illuminate\Support\Facades\Route;

/**
 * The sign-in boundary of the API (SB-01): the middleware of the /api/v1 group and the public list,
 * the only routes that answer without a signed-in user. The list is the one of docs/rules.md SB-01
 * (AuthenticationTest compares them); a route joins it there first.
 */
final class PublicRoutes
{
    /**
     * Every /api/v1 route runs, in this order: sign-in, the user's company, the company's status,
     * the company's two-factor requirement (SB-07), the read-only company (V-33), the api limiter. Route model binding comes after them (bootstrap/app.php sets the priority).
     */
    public const GROUP = [...self::SIGNED_IN, 'throttle:api'];

    /** The part of the group about the signed-in user, which a route of the list runs without. */
    private const SIGNED_IN = ['auth:sanctum', SetTenantContext::class, EnsureCompanyActive::class, EnsureTwoFactor::class, EnsureCompanyWritable::class];

    /** "METHOD /path", in the order of docs/rules.md SB-01. */
    public const LIST = [
        'GET /sanctum/csrf-cookie',
        'POST /api/v1/register',
        'POST /api/v1/login',
        'POST /api/v1/two-factor-challenge',
        'POST /api/v1/forgot-password',
        'POST /api/v1/reset-password',
        'GET /api/v1/email/verify/{id}/{hash}',
        'GET /up',
    ];

    /**
     * Drops sign-in and the user's company from the routes of the group that are on the list, so
     * they run as no company whatever session the browser holds; every other route keeps them.
     */
    public static function open(): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                if (in_array($method.' /'.ltrim($route->uri(), '/'), self::LIST, true)) {
                    $route->withoutMiddleware(self::SIGNED_IN);
                }
            }
        }
    }
}
