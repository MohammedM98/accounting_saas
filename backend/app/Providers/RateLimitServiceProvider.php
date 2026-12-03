<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Every named limiter of SB-05, in one place. Over a limit the answer is 429 too_many_attempts
 * with Retry-After (bootstrap/app.php). PK-01-P3-02 adds register, PK-01-P3-03 login and
 * verification, PK-02 forgot-password and two-factor, PK-11 export.
 */
final class RateLimitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Every /api/v1 call: 120 a minute per signed-in user; a guest (the public list) per IP.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // Registering a company: 5 an hour per IP.
        RateLimiter::for('register', fn (Request $request) => Limit::perHour(5)->by((string) $request->ip()));
    }
}
