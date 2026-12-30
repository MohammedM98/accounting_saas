<?php

namespace App\Providers;

use App\Modules\Core\Services\SignInService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

/**
 * Every named limiter of SB-05, in one place. Over a limit the answer is 429 too_many_attempts
 * with Retry-After (bootstrap/app.php). PK-02 adds forgot-password and two-factor, PK-11 export; AUDIT-FX-02 the PDF export; SEC-FX-09 the Excel export; PK-07 upload; PK-10 renewal.
 */
final class RateLimitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Every /api/v1 call: 120 a minute per signed-in user; a guest (the public list) per IP.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // Registering a company: 5 an hour per IP.
        RateLimiter::for('register', fn (Request $request) => Limit::perHour(5)->by((string) $request->ip()));
        // Signing in: 5 tries a minute per email and IP, right or wrong, before the lockout of SB-07 counts.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(Str::lower(is_string($email = $request->input('email')) ? $email : '').'|'.$request->ip()));
        // Resending the verification email: 3 per 15 minutes per user.
        RateLimiter::for('verification', fn (Request $request) => Limit::perMinutes(15, 3)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // The reset link: 3 per 15 minutes per email. The reset tries count under their own key (route,
        // email and IP), so they do not share the link's count and a stranger cannot use up the owner's.
        RateLimiter::for('forgot-password', function (Request $request) {
            $email = Str::lower(is_string($email = $request->input('email')) ? $email : '');

            // Both keys carry a prefix, so an "email" typed into one route can never make the other's key.
            return Limit::perMinutes(15, 3)->by($request->is('api/v1/reset-password') ? 'reset|'.$email.'|'.$request->ip() : 'link|'.$email);
        });
        // A two-factor code: 5 a minute per user, whatever the session (decision 49): the user waiting
        // in the session at the challenge, the signed-in user on confirm, the IP when there is neither.
        RateLimiter::for('two-factor', function (Request $request) {
            $user = ($request->hasSession() ? $request->session()->get(SignInService::PENDING.'.id') : null) ?? $request->user()?->getAuthIdentifier();

            return Limit::perMinute(5)->by(is_scalar($user) ? 'user|'.$user : 'ip|'.$request->ip());
        });
        // A PDF export starts a whole Chromium: 5 a minute per user (owner point 24 (a) of PK-04-P3-04).
        // An Excel export of the same route counts under excel-export below; the bulk print is always a PDF and has no format.
        RateLimiter::for('pdf-export', fn (Request $request) => $request->is('api/v1/invoices/print') || $request->input('format') === 'pdf' // where validation reads it, a JSON body included
            ? Limit::perMinute(5)->by('user|'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
            : Limit::none());
        // An Excel export holds a PHP worker for seconds: 20 a minute per user, one count for all of them (decision 160).
        // Every /export route carries both limiters, so what pdf-export does not count is counted here.
        RateLimiter::for('excel-export', fn (Request $request) => $request->input('format') === 'pdf'
            ? Limit::none()
            : Limit::perMinute(20)->by('user|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // A file of up to 5 MB read, checked and written: 30 a minute per user, a refused one too (decision 161 (6)).
        RateLimiter::for('upload', fn (Request $request) => Limit::perMinute(30)->by('user|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // A renewal request (S5-01): 3 in 24 hours per company, the window starting at the first request.
        // Only a user who may send it counts, so another role's 403 never uses up the owner's three.
        RateLimiter::for('renewal', fn (Request $request) => $request->user()?->hasAbility('subscription.manage')
            ? Limit::perDay(3)->by('company|'.$request->user()->tenant_id)
            : Limit::none());
    }
}
