<?php

namespace Tests\Support;

use App\Support\PublicRoutes;
use Closure;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;

/**
 * The routes the isolation test (R-08) and the role test (SB-02) walk: every route of route:list
 * under /api/v1, but the public list of SB-01 and /api/v1/platform, one entry per method but HEAD.
 * One list, so the two maps always cover the same routes.
 */
final class ApiRoutes
{
    /** @return array<string, array{0: string, 1: RouteDefinition}> method and route, keyed "METHOD /uri" as route:list prints it */
    public static function walked(): array
    {
        $walked = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/') || preg_match('#^api/v1/platform(/|$)#', $route->uri())) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $name = "{$method} /{$route->uri()}";
                if (! in_array($name, PublicRoutes::LIST, true)) {
                    $walked[$name] = [$method, $route];
                }
            }
        }

        return $walked;
    }

    /** Routes in the /api/v1 group that live only for a test, built by $routes. */
    public static function addForTest(Closure $routes): void
    {
        Route::middleware('api')->prefix('api/v1')->group(fn () => Route::middleware(PublicRoutes::GROUP)->group($routes));
    }
}
