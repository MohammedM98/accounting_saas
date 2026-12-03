<?php

namespace App\Support;

use App\Modules\Core\Http\Middleware\EnsureCompanyActive;
use App\Modules\Core\Http\Middleware\SetTenantContext;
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
     * the api limiter. Route model binding comes after them (bootstrap/app.php sets the priority).
     */
    public const GROUP = ['auth:sanctum', SetTenantContext::class, EnsureCompanyActive::class, 'throttle:api'];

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

    /** Drops sign-in from the routes of the group that are on the list; every other route keeps it. */
    public static function open(): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                if (in_array($method.' /'.ltrim($route->uri(), '/'), self::LIST, true)) {
                    $route->withoutMiddleware('auth:sanctum');
                }
            }
        }
    }
}
