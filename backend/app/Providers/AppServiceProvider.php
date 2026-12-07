<?php

namespace App\Providers;

use App\Modules\Core\Auth\TenantUserProvider;
use App\Support\Console\SequenceProbe;
use App\Support\TenantContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One company per request or job: a scoped instance is forgotten between queued jobs (R-08).
        $this->app->scoped(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // R07Test's probe runs real parallel transactions; it never exists outside the tests.
        if ($this->app->environment('testing')) {
            $this->commands([SequenceProbe::class]);
        }

        // The 'tenant' users provider of config/auth.php.
        Auth::provider('tenant', fn (Application $app, array $config) => new TenantUserProvider($app->make(Hasher::class), $config['model']));
        // Sign-in is the cookie session only (SB-06, conventions C4): Sanctum never reads a bearer
        // token, so one answers 401 like no session (there is no personal_access_tokens table).
        Sanctum::getAccessTokenFromRequestUsing(fn () => null);

        // A model's policy sits in its module: App\Modules\Core\Models\Role → App\Modules\Core\Policies\RolePolicy.
        Gate::guessPolicyNamesUsing(fn (string $model): string => str_replace('\\Models\\', '\\Policies\\', $model).'Policy');

        // GET /up answers 200 only when MySQL and Redis both answer; a throw here makes it 500.
        Event::listen(DiagnosingHealth::class, function (): void {
            DB::select('select 1');
            Redis::connection()->ping();
        });
    }
}
